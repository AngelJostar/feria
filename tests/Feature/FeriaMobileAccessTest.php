<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeriaMobileAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_mobile_login_returns_a_usable_token_without_a_web_session(): void
    {
        $account = FeriaAccount::factory()->create(['username' => 'luis']);
        $this->app['env'] = 'local';

        $response = $this->postJson('/api/mobile/login', [
            'username' => ' @LUIS ', 'password' => 'test-password-123', 'device_name' => 'Expo Web',
        ])->assertOk()->assertJsonPath('account.id', $account->id)->assertJsonPath('account.username', 'luis')
            ->assertJsonMissingPath('account.password')->assertJsonMissingPath('account.remember_token')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeaderMissing('Set-Cookie');

        $token = $response->json('token');
        $stored = PersonalAccessToken::findToken($token);
        $this->assertSame($account->id, $stored->tokenable_id);
        $this->assertNotSame($token, $stored->token);
        $this->assertNotNull($stored->expires_at);
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/mobile/me')->assertOk()->assertJsonPath('account.id', $account->id);
    }

    public function test_registration_saves_consent_and_does_not_accept_admin_role(): void
    {
        $response = $this->postJson('/api/mobile/register', $this->registration() + ['role' => 'ADMIN'])
            ->assertOk()->assertJsonPath('account.role', 'USER')->assertJsonPath('account.username', 'luis');

        $this->assertDatabaseHas('feria_customer_consents', [
            'account_id' => $response->json('account.id'), 'policy_version' => '2026-11-15.1',
        ]);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public static function invalidRegistration(): array
    {
        return [
            'confirmation' => ['confirm_password', 'wrong-password', 'confirm_password'],
            'consent' => ['policy_accepted', false, 'policyAccepted'],
            'policy version' => ['policy_version', 'old', 'policyVersion'],
            'device' => ['device_name', '', 'device_name'],
        ];
    }

    #[DataProvider('invalidRegistration')]
    public function test_invalid_registration_returns_422_without_accounts_or_tokens(string $field, mixed $value, string $error): void
    {
        $this->postJson('/api/mobile/register', array_replace($this->registration(), [$field => $value]))
            ->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertDatabaseCount('demo_accounts', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_incorrect_password_returns_422_without_a_token(): void
    {
        FeriaAccount::factory()->create(['username' => 'luis']);

        $this->postJson('/api/mobile/login', ['username' => 'luis', 'password' => 'wrong', 'device_name' => 'Expo'])
            ->assertUnprocessable()->assertJsonValidationErrors('username');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson('/api/mobile/login', ['username' => 'missing', 'password' => 'wrong', 'device_name' => 'Expo']);
        }

        $this->postJson('/api/mobile/login', ['username' => 'missing', 'password' => 'wrong', 'device_name' => 'Expo'])
            ->assertTooManyRequests();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_missing_token_returns_json_401_even_without_accept_header(): void
    {
        $this->get('/api/mobile/me')->assertUnauthorized()->assertHeader('Content-Type', 'application/json');
    }

    public function test_read_requests_do_not_consume_the_wallet_mutation_rate_limit(): void
    {
        $account = FeriaAccount::factory()->create();
        $this->withToken($account->createToken('mobile-device')->plainTextToken);

        for ($request = 0; $request < 10; $request++) {
            $this->getJson('/api/mobile/me')->assertOk();
        }

        $this->postJson('/api/mobile/wallet', [])->assertUnprocessable()->assertJsonValidationErrors(['action', 'network']);
        $this->assertDatabaseCount('circle_wallet_operations', 0);
    }

    public function test_web_authentication_does_not_bypass_mobile_bearer_authentication(): void
    {
        $this->actingAs(FeriaAccount::factory()->create())->getJson('/api/mobile/me')->assertUnauthorized();
    }

    public function test_expired_token_returns_401(): void
    {
        $account = FeriaAccount::factory()->create();
        $token = $account->createToken('expired', ['*'], now()->subMinute());

        $this->withToken($token->plainTextToken)->getJson('/api/mobile/me')->assertUnauthorized();
    }

    public function test_logout_revokes_only_the_current_device(): void
    {
        $account = FeriaAccount::factory()->create();
        $token = $account->createToken('current');
        $other = $account->createToken('other');

        $this->withToken($token->plainTextToken)->postJson('/api/mobile/logout')->assertOk();
        $this->assertModelMissing($token->accessToken);
        $this->assertModelExists($other->accessToken);
        $this->app['auth']->forgetGuards();
        $this->withToken($token->plainTextToken)->getJson('/api/mobile/me')->assertUnauthorized();
    }

    public function test_sessions_show_only_the_account_devices_without_token_secrets(): void
    {
        $account = FeriaAccount::factory()->create();
        $token = $account->createToken('current');
        FeriaAccount::factory()->create()->createToken('foreign');
        $account->createToken('expired', ['*'], now()->subMinute());

        $this->withToken($token->plainTextToken)->getJson('/api/mobile/sessions')->assertOk()
            ->assertJsonCount(1, 'sessions')->assertJsonPath('sessions.0.current', true)
            ->assertJsonPath('sessions.0.name', 'current')->assertJsonMissingPath('sessions.0.token');
    }

    public function test_another_accounts_device_cannot_be_revoked(): void
    {
        $account = FeriaAccount::factory()->create();
        $foreign = FeriaAccount::factory()->create()->createToken('foreign');

        $this->withToken($account->createToken('current')->plainTextToken)
            ->deleteJson('/api/mobile/sessions/'.$foreign->accessToken->id)->assertNotFound();
        $this->assertModelExists($foreign->accessToken);
    }

    public function test_a_device_can_be_revoked_without_revoking_the_current_session(): void
    {
        $account = FeriaAccount::factory()->create();
        $current = $account->createToken('current');
        $other = $account->createToken('other');

        $this->withToken($current->plainTextToken)->deleteJson('/api/mobile/sessions/'.$other->accessToken->id)
            ->assertOk()->assertJsonCount(1, 'sessions')->assertJsonPath('sessions.0.current', true);
        $this->assertModelMissing($other->accessToken);
    }

    public function test_mobile_password_change_revokes_all_tokens_and_web_sessions(): void
    {
        $account = FeriaAccount::factory()->create();
        $token = $account->createToken('current');
        $account->createToken('other');
        DB::table('feria_sessions')->insert(['id' => 'web-session', 'user_id' => $account->id, 'payload' => '', 'last_activity' => time()]);

        $this->withToken($token->plainTextToken)->postJson('/api/mobile/password', [
            'currentPassword' => 'test-password-123', 'newPassword' => 'new-password-456', 'confirmPassword' => 'new-password-456',
        ])->assertOk();
        $this->assertTrue(Hash::check('new-password-456', $account->fresh()->password));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseMissing('feria_sessions', ['id' => 'web-session']);
    }

    public function test_web_password_change_also_revokes_mobile_tokens(): void
    {
        $account = FeriaAccount::factory()->create();
        $account->createToken('mobile');

        $this->actingAs($account)->withSession(['account_version' => 1])->post('/seguridad', [
            'currentPassword' => 'test-password-123', 'newPassword' => 'new-password-456', 'confirmPassword' => 'new-password-456',
        ])->assertRedirect('/seguridad');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_business_token_is_issued_only_to_its_owner_admin(): void
    {
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $business = FeriaAccount::factory()->create();
        DB::table('merchant_profiles')->insert(['account_id' => $business->id, 'owner_admin_id' => $admin->id, 'name' => 'Local', 'created_at' => now()]);

        $this->withToken($admin->createToken('admin')->plainTextToken)->postJson('/api/mobile/admin/businesses/'.$business->id.'/enter')
            ->assertOk()->assertJsonPath('account.id', $business->id)->assertJsonPath('account.role', 'USER');
        $this->assertSame(1, $business->tokens()->count());
    }

    public function test_admin_cannot_enter_a_business_owned_by_another_admin(): void
    {
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $owner = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $business = FeriaAccount::factory()->create();
        DB::table('merchant_profiles')->insert(['account_id' => $business->id, 'owner_admin_id' => $owner->id, 'name' => 'Local', 'created_at' => now()]);

        $this->withToken($admin->createToken('admin')->plainTextToken)->postJson('/api/mobile/admin/businesses/'.$business->id.'/enter')->assertNotFound();
        $this->assertSame(0, $business->tokens()->count());
    }

    public function test_expo_origin_can_send_bearer_authorization_through_cors(): void
    {
        $this->options('/api/mobile/login', [], [
            'Origin' => 'http://localhost:8081', 'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type,authorization',
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', 'http://localhost:8081')
            ->assertHeader('Access-Control-Allow-Headers', 'content-type,authorization');
    }

    public function test_other_origins_are_not_allowed_by_cors(): void
    {
        $this->options('/api/mobile/login', [], [
            'Origin' => 'https://foreign.example', 'Access-Control-Request-Method' => 'POST',
        ])->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    private function registration(): array
    {
        return [
            'username' => '@LUIS', 'name' => 'Luis', 'password' => 'my-password-123',
            'confirm_password' => 'my-password-123', 'device_name' => 'Expo Web',
            'policy_accepted' => true, 'policy_version' => '2026-11-15.1',
        ];
    }
}
