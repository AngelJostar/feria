<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeriaAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_access_and_terms_render_the_original_text(): void
    {
        $this->get('/acceso')->assertOk()->assertSee('Qué gusto verte')->assertSee('Crear una cuenta');
        $this->get('/terminos')->assertOk()->assertSee('Reserva mínima de operación')->assertSee('2026-11-15.1');
    }

    public function test_registration_persists_consent_and_cannot_grant_admin(): void
    {
        $this->freezeTime();
        $this->postJson('/api/auth', $this->registration() + ['role' => 'ADMIN'])
            ->assertOk()->assertJsonPath('destination', '/wallet')->assertJsonPath('role', 'USER')
            ->assertJsonMissingPath('password');

        $account = FeriaAccount::where('username', 'luis')->firstOrFail();
        $this->assertAuthenticatedAs($account);
        $this->assertTrue(Hash::check('my-password-123', $account->password));
        $this->assertDatabaseHas('feria_customer_consents', [
            'account_id' => $account->id, 'policy_version' => '2026-11-15.1',
            'accepted_at' => now()->toDateTimeString(),
        ]);
    }

    public function test_registration_requires_current_consent_without_creating_an_account(): void
    {
        $this->postJson('/api/auth', array_replace($this->registration(), ['policyAccepted' => false, 'policyVersion' => 'old']))
            ->assertUnprocessable()->assertJsonValidationErrors(['policyAccepted', 'policyVersion']);
        $this->assertDatabaseCount('demo_accounts', 0);
        $this->assertDatabaseCount('feria_customer_consents', 0);
    }

    public function test_duplicate_normalized_username_is_rejected(): void
    {
        FeriaAccount::factory()->create(['username' => 'luis']);
        $this->postJson('/api/auth', $this->registration())->assertUnprocessable()->assertJsonValidationErrors('username');
        $this->assertDatabaseCount('demo_accounts', 1);
        $this->assertDatabaseCount('feria_customer_consents', 0);
    }

    public static function invalidRegistration(): array
    {
        return [
            'short username' => ['username', 'ab'],
            'invalid username' => ['username', 'a/b'],
            'short password' => ['password', 'short'],
            'long password' => ['password', str_repeat('a', 129)],
            'short name' => ['name', 'a'],
            'array username' => ['username', ['luis']],
        ];
    }

    #[DataProvider('invalidRegistration')]
    public function test_invalid_registration_returns_422_without_writes(string $field, mixed $value): void
    {
        $this->postJson('/api/auth', array_replace($this->registration(), [$field => $value]))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('demo_accounts', 0);
    }

    public function test_login_normalizes_handle_and_ignores_external_return_url(): void
    {
        $account = FeriaAccount::factory()->create(['username' => 'luis']);
        $this->postJson('/api/auth', [
            'action' => 'login', 'username' => ' @LUIS ', 'password' => 'test-password-123',
            'returnTo' => 'https://example.org',
        ])->assertOk()->assertJsonPath('destination', '/wallet')->assertSessionHas('account_version', 1);
        $this->assertAuthenticatedAs($account);
    }

    public function test_bad_password_does_not_authenticate(): void
    {
        FeriaAccount::factory()->create(['username' => 'luis']);
        $this->postJson('/api/auth', ['action' => 'login', 'username' => 'luis', 'password' => 'incorrect'])
            ->assertUnprocessable()->assertJsonValidationErrors('username');
        $this->assertGuest();
    }

    public function test_guests_cannot_change_passwords(): void
    {
        $this->postJson('/seguridad', [])->assertUnauthorized();
    }

    public function test_password_change_revokes_sessions_and_keeps_current_access(): void
    {
        $account = FeriaAccount::factory()->create();
        DB::table('feria_sessions')->insert([
            'id' => 'old-session', 'user_id' => $account->id, 'payload' => '', 'last_activity' => time(),
        ]);
        $this->actingAs($account)->withSession(['account_version' => 1])
            ->post('/seguridad', [
                'currentPassword' => 'test-password-123', 'newPassword' => 'changed-password-123',
                'confirmPassword' => 'changed-password-123',
            ])->assertRedirect('/seguridad')->assertSessionHas('account_version', 2);
        $this->assertTrue(Hash::check('changed-password-123', $account->fresh()->password));
        $this->assertDatabaseMissing('feria_sessions', ['id' => 'old-session']);
        $this->assertAuthenticatedAs($account);
    }

    public function test_invalid_current_password_does_not_change_account_or_flash_secrets(): void
    {
        $account = FeriaAccount::factory()->create();
        $this->actingAs($account)->withSession(['account_version' => 1])
            ->from('/seguridad')->post('/seguridad', [
                'currentPassword' => 'incorrect', 'newPassword' => 'changed-password-123',
                'confirmPassword' => 'changed-password-123',
            ])->assertRedirect('/seguridad')->assertSessionHasErrors('currentPassword')
            ->assertSessionMissing('_old_input.currentPassword')->assertSessionMissing('_old_input.newPassword')
            ->assertSessionMissing('_old_input.confirmPassword');
        $this->assertSame(1, $account->fresh()->session_version);
        $this->assertTrue(Hash::check('test-password-123', $account->fresh()->password));
    }

    public function test_stale_session_is_revoked(): void
    {
        $account = FeriaAccount::factory()->create(['session_version' => 2]);
        $this->actingAs($account)->withSession(['account_version' => 1])->get('/seguridad')->assertRedirect('/acceso');
        $this->assertGuest();
    }

    public function test_security_escapes_account_name_and_denies_admin_access(): void
    {
        $account = FeriaAccount::factory()->create(['name' => '<script>alert(1)</script>']);
        $this->actingAs($account)->withSession(['account_version' => 1])->get('/seguridad')
            ->assertOk()->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->get('/administracion')->assertForbidden();
    }

    public function test_logout_closes_the_session(): void
    {
        $account = FeriaAccount::factory()->create();
        $this->actingAs($account)->withSession(['account_version' => 1])
            ->postJson('/api/auth', ['action' => 'logout'])->assertOk()->assertJsonPath('destination', '/acceso');
        $this->assertGuest();
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson('/api/auth', ['action' => 'login', 'username' => 'missing', 'password' => 'invalid']);
        }
        $this->postJson('/api/auth', ['action' => 'login', 'username' => 'missing', 'password' => 'invalid'])
            ->assertTooManyRequests();
    }

    public function test_mutations_require_csrf_outside_tests(): void
    {
        $this->app['env'] = 'local';
        $this->postJson('/api/auth', $this->registration())->assertStatus(419);
        $this->assertDatabaseCount('demo_accounts', 0);
    }

    public function test_passwords_are_not_truncated_after_72_bytes(): void
    {
        $password = str_repeat('a', 80).'one';
        $account = FeriaAccount::factory()->create(['password' => $password]);
        $this->assertTrue(Hash::check($password, $account->password));
        $this->assertFalse(Hash::check(str_repeat('a', 80).'two', $account->password));
    }

    public function test_password_confirmation_must_match(): void
    {
        $account = FeriaAccount::factory()->create();
        $this->actingAs($account)->withSession(['account_version' => 1])
            ->post('/seguridad', [
                'currentPassword' => 'test-password-123', 'newPassword' => 'changed-password-123',
                'confirmPassword' => 'different-password-123',
            ])->assertSessionHasErrors('confirmPassword');
        $this->assertTrue(Hash::check('test-password-123', $account->fresh()->password));
    }

    private function registration(): array
    {
        return [
            'action' => 'register', 'name' => 'Luis', 'username' => '@LUIS', 'password' => 'my-password-123',
            'policyAccepted' => true, 'policyVersion' => '2026-11-15.1',
        ];
    }
}
