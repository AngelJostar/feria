<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class FeriaMobileApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_expo_web_local_origin_is_allowed_by_cors(): void
    {
        $this->withHeaders([
            'Origin' => 'http://192.168.100.12:8081',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type,authorization',
        ])->optionsJson('/api/mobile/login')->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://192.168.100.12:8081');
    }

    public function test_mobile_login_returns_a_scoped_token_and_profile(): void
    {
        FeriaAccount::factory()->create([
            'username' => 'superadmin',
            'name' => 'Super Administrador',
            'password' => 'Feria-mobile-test-123',
            'role' => 'ADMIN',
        ]);

        $login = $this->postJson('/api/mobile/login', [
            'username' => 'superadmin',
            'password' => 'Feria-mobile-test-123',
            'device_name' => 'Prueba Android',
        ])->assertOk()->assertJsonPath('account.role', 'ADMIN');

        $token = $login->json('token');
        $this->withToken($token)->getJson('/api/mobile/me')->assertOk()
            ->assertJsonPath('account.username', 'superadmin');
        $this->withToken($token)->getJson('/api/mobile/overview')->assertOk()
            ->assertJsonCount(2, 'wallets');
        $this->withToken($token)->getJson('/api/mobile/alerts')->assertOk()
            ->assertJsonPath('count', 2)->assertJsonCount(2, 'alerts');
        $this->withToken($token)->getJson('/api/mobile/testnet')->assertOk()
            ->assertJsonPath('connected', false)->assertJsonPath('network', 'BASE-SEPOLIA');
        $this->withToken($token)->postJson('/api/mobile/testnet', ['action' => 'provision'])
            ->assertConflict();
        $this->withToken($token)->getJson('/api/mobile/transfers')->assertOk()
            ->assertJsonCount(0, 'quotes')->assertJsonCount(0, 'transfers');
        $this->withToken($token)->postJson('/api/mobile/wallet', [
            'action' => 'provision', 'network' => 'base-mainnet',
        ])->assertUnprocessable();
        $this->withToken($token)->postJson('/api/mobile/quotes', [
            'network' => 'ethereum-mainnet', 'destination' => 'destino-invalido', 'amount' => '1',
        ])->assertUnprocessable();
        $this->withToken($token)->getJson('/api/mobile/movements/'.Str::uuid())->assertNotFound();
        $this->withToken($token)->postJson('/api/mobile/logout')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/me')->assertUnauthorized();
    }

    public function test_customer_can_register_from_mobile_and_accepts_current_policy(): void
    {
        $policy = $this->getJson('/api/mobile/policy')->assertOk()
            ->assertJsonStructure(['title', 'version', 'date', 'sections']);

        $registered = $this->postJson('/api/mobile/register', [
            'name' => 'Cliente Móvil',
            'username' => 'cliente_mobile',
            'password' => 'Registro-mobile-123',
            'confirm_password' => 'Registro-mobile-123',
            'policy_accepted' => true,
            'policy_version' => $policy->json('version'),
            'device_name' => 'Prueba Android',
        ])->assertCreated()->assertJsonPath('account.username', 'cliente_mobile')
            ->assertJsonPath('account.role', 'USER');

        $this->assertDatabaseHas('feria_customer_consents', [
            'account_id' => $registered->json('account.id'),
            'policy_version' => $policy->json('version'),
        ]);
        $this->withToken($registered->json('token'))->getJson('/api/mobile/me')->assertOk();
    }

    public function test_mobile_api_rejects_invalid_credentials_and_missing_tokens(): void
    {
        FeriaAccount::factory()->create(['username' => 'cliente']);
        $this->postJson('/api/mobile/login', [
            'username' => 'cliente', 'password' => 'incorrecta', 'device_name' => 'Teléfono',
        ])->assertUnprocessable();
        $this->getJson('/api/mobile/overview')->assertUnauthorized();
        $this->getJson('/api/mobile/transfers')->assertUnauthorized();
        $this->postJson('/api/mobile/wallet', [])->assertUnauthorized();
        $this->postJson('/api/mobile/quotes', [])->assertUnauthorized();
        $this->postJson('/api/mobile/transfers', [])->assertUnauthorized();
    }

    public function test_mobile_password_change_revokes_every_token(): void
    {
        $account = FeriaAccount::factory()->create([
            'username' => 'mobile-security',
            'password' => 'Password-actual-123',
        ]);
        $token = $account->createToken('Feria Mobile · test', ['mobile'])->plainTextToken;

        $this->withToken($token)->postJson('/api/mobile/password', [
            'currentPassword' => 'Password-actual-123',
            'newPassword' => 'Password-nueva-456',
            'confirmPassword' => 'Password-nueva-456',
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertTrue(Hash::check('Password-nueva-456', $account->fresh()->password));
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/me')->assertUnauthorized();
    }

    public function test_mobile_account_can_list_and_revoke_another_device_session(): void
    {
        $account = FeriaAccount::factory()->create();
        $current = $account->createToken('Feria Mobile · current', ['mobile'])->plainTextToken;
        $other = $account->createToken('Feria Mobile · old', ['mobile']);

        $this->withToken($current)->getJson('/api/mobile/sessions')->assertOk()
            ->assertJsonCount(2, 'sessions');
        $this->withToken($current)->deleteJson('/api/mobile/sessions/'.$other->accessToken->id)
            ->assertOk()->assertJsonCount(1, 'sessions');
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }
}
