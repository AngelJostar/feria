<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeriaDemoPasswordsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_demo_registration_accepts_four_characters_and_stores_a_hash(): void
    {
        config(['auth.demo_passwords' => true]);
        Http::preventStrayRequests();

        $this->postJson('/api/mobile/register', $this->registration('Demo'))
            ->assertOk()->assertJsonPath('account.username', 'denisse');

        $account = FeriaAccount::query()->where('username', 'denisse')->firstOrFail();
        $this->assertTrue(Hash::check('Demo', $account->password));
        $this->assertNotSame('Demo', $account->password);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        Http::assertNothingSent();
    }

    public function test_demo_registration_returns_422_for_less_than_four_characters(): void
    {
        config(['auth.demo_passwords' => true]);

        $this->postJson('/api/mobile/register', $this->registration('abc'))
            ->assertUnprocessable()->assertJsonValidationErrors('password')
            ->assertJsonPath('errors.password.0', 'Usa una contraseña de al menos 4 caracteres.');

        $this->assertDatabaseCount('demo_accounts', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_demo_web_password_change_accepts_four_characters(): void
    {
        config(['auth.demo_passwords' => true]);
        $account = FeriaAccount::factory()->create();

        $this->actingAs($account)->withSession(['account_version' => 1])->post('/seguridad', [
            'currentPassword' => 'test-password-123', 'newPassword' => 'Demo', 'confirmPassword' => 'Demo',
        ])->assertRedirect('/seguridad')->assertSessionHas('account_version', 2);

        $this->assertTrue(Hash::check('Demo', $account->fresh()->password));
    }

    public function test_demo_can_keep_the_same_four_character_password(): void
    {
        config(['auth.demo_passwords' => true]);
        $account = FeriaAccount::factory()->create(['password' => 'Demo']);

        $this->withToken($account->createToken('phone')->plainTextToken)->postJson('/api/mobile/password', [
            'currentPassword' => 'Demo', 'newPassword' => 'Demo', 'confirmPassword' => 'Demo',
        ])->assertOk();

        $this->assertTrue(Hash::check('Demo', $account->fresh()->password));
        $this->assertSame(2, $account->fresh()->session_version);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public static function invalidDemoChanges(): array
    {
        return [
            'too short' => ['test-password-123', 'abc', 'abc', 'newPassword'],
            'too long' => ['test-password-123', str_repeat('a', 129), str_repeat('a', 129), 'newPassword'],
            'confirmation differs' => ['test-password-123', 'Demo', 'demo', 'confirmPassword'],
            'wrong current password' => ['wrong', 'Demo', 'Demo', 'currentPassword'],
        ];
    }

    #[DataProvider('invalidDemoChanges')]
    public function test_invalid_demo_password_change_returns_422_without_revoking_access(string $current, string $password, string $confirmation, string $error): void
    {
        config(['auth.demo_passwords' => true]);
        $account = FeriaAccount::factory()->create();
        $token = $account->createToken('phone');

        $this->withToken($token->plainTextToken)->postJson('/api/mobile/password', [
            'currentPassword' => $current, 'newPassword' => $password, 'confirmPassword' => $confirmation,
        ])->assertUnprocessable()->assertJsonValidationErrors($error);

        $this->assertTrue(Hash::check('test-password-123', $account->fresh()->password));
        $this->assertSame(1, $account->fresh()->session_version);
        $this->assertModelExists($token->accessToken);
    }

    public static function strictEnvironments(): array
    {
        return [
            'demo disabled' => ['testing', false],
            'production ignores demo flag' => ['production', true],
        ];
    }

    #[DataProvider('strictEnvironments')]
    public function test_standard_policy_rejects_short_registration_with_422(string $environment, bool $demo): void
    {
        $this->app['env'] = $environment;
        config(['auth.demo_passwords' => $demo]);

        $this->postJson('/api/mobile/register', $this->registration('Demo'))
            ->assertUnprocessable()->assertJsonValidationErrors('password')
            ->assertJsonPath('errors.password.0', 'Usa una contraseña de al menos 8 caracteres.');

        $this->assertDatabaseCount('demo_accounts', 0);
    }

    #[DataProvider('strictEnvironments')]
    public function test_standard_policy_requires_twelve_characters_for_password_changes(string $environment, bool $demo): void
    {
        $this->app['env'] = $environment;
        config(['auth.demo_passwords' => $demo]);
        $account = FeriaAccount::factory()->create();

        $this->withToken($account->createToken('phone')->plainTextToken)->postJson('/api/mobile/password', [
            'currentPassword' => 'test-password-123', 'newPassword' => 'abcdefgh', 'confirmPassword' => 'abcdefgh',
        ])->assertUnprocessable()->assertJsonValidationErrors('newPassword')
            ->assertJsonPath('errors.newPassword.0', 'Usa una contraseña de 12 a 128 caracteres.');

        $this->assertTrue(Hash::check('test-password-123', $account->fresh()->password));
    }

    public function test_standard_policy_rejects_reusing_the_current_password(): void
    {
        config(['auth.demo_passwords' => false]);
        $account = FeriaAccount::factory()->create();

        $this->withToken($account->createToken('phone')->plainTextToken)->postJson('/api/mobile/password', [
            'currentPassword' => 'test-password-123', 'newPassword' => 'test-password-123', 'confirmPassword' => 'test-password-123',
        ])->assertUnprocessable()->assertJsonValidationErrors('newPassword')
            ->assertJsonPath('errors.newPassword.0', 'Elige una contraseña diferente de la actual.');

        $this->assertSame(1, $account->fresh()->session_version);
    }

    public static function policies(): array
    {
        return [
            'local demo' => ['local', true, 4, 4, true],
            'testing demo' => ['testing', true, 4, 4, true],
            'normal local' => ['local', false, 8, 12, false],
            'production' => ['production', true, 8, 12, false],
        ];
    }

    #[DataProvider('policies')]
    public function test_mobile_policy_exposes_the_effective_password_requirements(string $environment, bool $demo, int $registration, int $change, bool $same): void
    {
        $this->app['env'] = $environment;
        config(['auth.demo_passwords' => $demo]);

        $this->getJson('/api/mobile/policy')->assertOk()->assertJsonPath('passwordPolicy', [
            'registrationMinLength' => $registration, 'changeMinLength' => $change,
            'maxLength' => 128, 'allowSamePassword' => $same,
        ])->assertJsonPath('version', '2026-11-15.1')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_demo_browser_forms_show_the_same_four_character_requirement(): void
    {
        config(['auth.demo_passwords' => true]);

        $this->get('/acceso')->assertOk()->assertSee('Al menos 4 caracteres.');
        $this->actingAs(FeriaAccount::factory()->create())->withSession(['account_version' => 1])->get('/seguridad')
            ->assertOk()->assertSee('minlength="4"', false)->assertSee('4 a 128 caracteres.');
    }

    public function test_reset_updates_every_demo_account_and_revokes_existing_credentials(): void
    {
        config(['auth.demo_passwords' => true]);
        Http::preventStrayRequests();
        $accounts = FeriaAccount::factory()->count(2)->sequence(
            ['name' => 'Super Administrador', 'username' => 'superadmin', 'role' => 'ADMIN'],
            ['name' => 'Denisse', 'username' => 'denisse', 'role' => 'USER'],
        )->create(['remember_token' => 'previous-token']);
        foreach ($accounts as $account) {
            $account->createToken('phone');
            DB::table('feria_sessions')->insert([
                'id' => 'session-'.$account->id, 'user_id' => $account->id, 'payload' => '', 'last_activity' => time(),
            ]);
        }

        $this->artisan('feria:demo-passwords', ['--password' => 'Demo'])->assertSuccessful();

        foreach ($accounts as $account) {
            $updated = $account->fresh();
            $this->assertTrue(Hash::check('Demo', $updated->password));
            $this->assertNotSame('Demo', $updated->password);
            $this->assertSame(2, $updated->session_version);
            $this->assertNotSame('previous-token', $updated->remember_token);
            $this->assertSame($account->only(['id', 'name', 'username', 'role']), $updated->only(['id', 'name', 'username', 'role']));
        }
        $this->assertDatabaseCount('feria_sessions', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('demo_accounts', 2);
        foreach ($accounts as $account) {
            $this->app['auth']->forgetGuards();
            $this->postJson('/api/mobile/login', ['username' => $account->username, 'password' => 'Demo', 'device_name' => 'demo'])
                ->assertOk()->assertJsonPath('account.id', $account->id);
        }
        Http::assertNothingSent();
    }

    #[DataProvider('strictEnvironments')]
    public function test_reset_refuses_to_change_accounts_when_demo_mode_is_unavailable(string $environment, bool $demo): void
    {
        $this->app['env'] = $environment;
        config(['auth.demo_passwords' => $demo]);
        $account = FeriaAccount::factory()->create();
        $token = $account->createToken('phone');

        $this->artisan('feria:demo-passwords', ['--password' => 'Demo'])->assertFailed();

        $this->assertTrue(Hash::check('test-password-123', $account->fresh()->password));
        $this->assertSame(1, $account->fresh()->session_version);
        $this->assertModelExists($token->accessToken);
    }

    public function test_reset_rejects_a_password_below_the_demo_minimum_without_changes(): void
    {
        config(['auth.demo_passwords' => true]);
        $account = FeriaAccount::factory()->create();

        $this->artisan('feria:demo-passwords', ['--password' => 'abc'])->assertFailed();

        $this->assertTrue(Hash::check('test-password-123', $account->fresh()->password));
        $this->assertSame(1, $account->fresh()->session_version);
    }

    private function registration(string $password): array
    {
        return [
            'name' => 'Denisse', 'username' => 'denisse', 'password' => $password, 'confirm_password' => $password,
            'device_name' => 'demo', 'policy_accepted' => true, 'policy_version' => '2026-11-15.1',
        ];
    }
}
