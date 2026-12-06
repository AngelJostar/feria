<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Database\Seeders\FeriaCatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class FeriaBusinessTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function login(string $role = 'USER'): FeriaAccount
    {
        $user = FeriaAccount::factory()->create(['role' => $role]);
        $this->actingAs($user)->withSession(['account_version' => 1]);
        Http::preventStrayRequests();

        return $user;
    }

    private function prepared(array $walletOverride = []): array
    {
        $user = $this->login();
        $this->seed(FeriaCatalogSeeder::class);
        DB::table('feria_asset_networks')->where('id', 'usdc-base-mainnet')->update(['state' => 'enabled']);
        DB::table('merchant_profiles')->insert(['account_id' => $user->id, 'name' => 'Café de Ana', 'created_at' => now()]);
        $wallet = ['account_id' => $user->id, 'wallet_id' => (string) Str::uuid(), 'address' => '0x'.str_repeat('a', 40), 'wallet_set_id' => (string) Str::uuid(), 'ref_id' => (string) Str::uuid(), 'created_at' => now()];
        DB::table('customer_mainnet_accounts')->insert($wallet);
        DB::table('circle_mainnet_config')->insert(['id' => 'mainnet', 'encrypted' => Crypt::encryptString(json_encode(['apiKey' => 'LIVE_API_KEY:test', 'entitySecret' => str_repeat('a', 64)])), 'created_at' => now(), 'verified_at' => now()]);
        $response = ['id' => $wallet['wallet_id'], 'blockchain' => 'BASE', 'state' => 'LIVE', 'custodyType' => 'DEVELOPER', 'accountType' => 'EOA', 'walletSetId' => $wallet['wallet_set_id'], 'refId' => $wallet['ref_id'], 'address' => $wallet['address']];
        $response = array_replace($response, $walletOverride);
        Http::fake(['https://api.circle.com/v1/w3s/wallets/'.$wallet['wallet_id'] => Http::response(['data' => ['wallet' => $response]])]);

        return [$user, $wallet, $response];
    }

    private function order(array $patch = []): array
    {
        return array_replace(['action' => 'create', 'key' => (string) Str::uuid(), 'concept' => 'Café y pan', 'network' => 'base-mainnet', 'asset' => 'USDC', 'amount' => '25.20'], $patch);
    }

    public function test_guests_are_rejected_and_customers_cannot_manage_other_accounts(): void
    {
        $this->getJson('/api/merchant')->assertUnauthorized();
        $this->getJson('/api/customer/wallet')->assertUnauthorized();
        $this->login();
        $this->get('/administracion/negocios')->assertForbidden();
        $this->post('/administracion/negocios', ['name' => 'Tienda', 'username' => 'tienda'])->assertForbidden();
    }

    public function test_customer_pages_and_empty_wallet_render(): void
    {
        $this->login();
        $this->get('/wallet')->assertOk()->assertSee('Preparación automática');
        $this->get('/negocio')->assertOk()->assertSee('TU NEGOCIO, EN FERIA');
        $this->getJson('/api/customer/wallet')->assertOk()->assertJsonPath('linked', false)->assertJsonPath('balance', null);
        $this->postJson('/api/customer/wallet', ['action' => 'balance', 'network' => 'base-mainnet'])->assertConflict();
        Http::assertNothingSent();
    }

    public function test_profile_is_owned_and_cannot_be_replaced_on_retry(): void
    {
        $user = $this->login();
        $this->postJson('/api/merchant', ['action' => 'profile', 'name' => 'Café Ana', 'account_id' => 'another'])->assertOk()->assertJsonPath('profile.name', 'Café Ana');
        $this->postJson('/api/merchant', ['action' => 'profile', 'name' => 'Café Ana'])->assertOk();
        $this->postJson('/api/merchant', ['action' => 'profile', 'name' => 'Otro'])->assertConflict();
        $this->assertDatabaseCount('merchant_profiles', 1);
        $this->assertDatabaseHas('merchant_profiles', ['account_id' => $user->id, 'name' => 'Café Ana']);
    }

    public function test_managed_business_creation_and_entry_downgrades_session(): void
    {
        $admin = $this->login('ADMIN');
        $this->post('/administracion/negocios', ['name' => 'Cardigan', 'username' => 'cardigan_negocio'])->assertRedirect('/administracion/negocios');
        $business = FeriaAccount::where('username', 'cardigan_negocio')->firstOrFail();
        $this->assertSame('USER', $business->role);
        $this->assertDatabaseHas('merchant_profiles', ['account_id' => $business->id, 'owner_admin_id' => $admin->id]);
        $this->post('/administracion/negocios/'.$business->id.'/entrar')->assertRedirect('/negocio');
        $this->assertAuthenticatedAs($business);
        $this->get('/administracion')->assertForbidden();
    }

    public function test_another_admin_cannot_enter_a_managed_business(): void
    {
        $owner = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $user = FeriaAccount::factory()->create();
        DB::table('merchant_profiles')->insert(['account_id' => $user->id, 'owner_admin_id' => $owner->id, 'name' => 'Privado', 'created_at' => now()]);
        $other = $this->login('ADMIN');
        $this->post('/administracion/negocios/'.$user->id.'/entrar')->assertNotFound();
        $this->assertAuthenticatedAs($other);
        $this->get('/administracion/negocios')->assertOk()->assertDontSee('Privado');
    }

    public function test_order_is_verified_idempotent_and_never_marked_paid_on_creation(): void
    {
        [$user] = $this->prepared();
        $input = $this->order();
        $r = $this->postJson('/api/merchant', $input)->assertOk()->assertJsonPath('order.amount', '25.2')->assertJsonPath('order.state', 'OPEN');
        $id = $r->json('order.id');
        $this->postJson('/api/merchant', $input)->assertOk()->assertJsonPath('order.id', $id);
        $this->postJson('/api/merchant', array_replace($input, ['amount' => '26']))->assertConflict();
        $this->assertDatabaseCount('merchant_orders', 1);
        $this->assertDatabaseHas('merchant_orders', ['id' => $id, 'merchant_id' => $user->id, 'payer_id' => null, 'paid_at' => null]);
        Http::assertSentCount(1);
        $this->get('/pagar/'.$id)->assertOk()->assertSee('25.2')->assertSee('Café de Ana');
    }

    public function test_order_rejects_unsupported_pair_amounts_and_paused_network(): void
    {
        $this->prepared();
        foreach ([['amount' => '0'], ['amount' => '2000.000001'], ['amount' => '1e2'], ['amount' => 25], ['asset' => 'USDT'], ['network' => 'base-sepolia']] as $patch) {
            $this->postJson('/api/merchant', $this->order($patch))->assertUnprocessable();
        }
        DB::table('feria_asset_networks')->where('id', 'usdc-base-mainnet')->update(['state' => 'paused']);
        $this->postJson('/api/merchant', $this->order())->assertConflict();
        $this->assertDatabaseCount('merchant_orders', 0);
        Http::assertNothingSent();
    }

    public function test_provider_wallet_mismatch_prevents_order_creation(): void
    {
        $this->prepared(['blockchain' => 'ETH']);
        $this->postJson('/api/merchant', $this->order())->assertStatus(502);
        $this->assertDatabaseCount('merchant_orders', 0);
    }

    public function test_cancel_is_owned_and_does_not_cancel_an_inflight_payment(): void
    {
        [$owner] = $this->prepared();
        $id = $this->postJson('/api/merchant', $this->order())->json('order.id');
        $other = FeriaAccount::factory()->create();
        $this->actingAs($other)->withSession(['account_version' => 1]);
        $this->postJson('/api/merchant', ['action' => 'cancel', 'id' => $id])->assertNotFound();
        $this->actingAs($owner);
        DB::table('merchant_orders')->where('id', $id)->update(['state' => 'PENDING']);
        $this->postJson('/api/merchant', ['action' => 'cancel', 'id' => $id])->assertConflict();
        DB::table('merchant_orders')->where('id', $id)->update(['state' => 'OPEN']);
        $this->postJson('/api/merchant', ['action' => 'cancel', 'id' => $id])->assertOk();
        $this->assertDatabaseHas('merchant_orders', ['id' => $id, 'state' => 'CANCELLED']);
    }

    public function test_order_expires_after_one_day_and_stored_text_is_escaped(): void
    {
        $this->prepared();
        $id = $this->postJson('/api/merchant', $this->order(['concept' => '<script>alert(1)</script>']))->json('order.id');
        $this->travel(25)->hours();
        $this->get('/pagar/'.$id)->assertOk()->assertSee('Vencido')->assertDontSee('<script>alert(1)</script>', false);
        $this->postJson('/api/merchant', ['action' => 'cancel', 'id' => $id])->assertConflict();
    }

    public function test_balances_match_contract_not_symbol_and_missing_is_not_zero(): void
    {
        [, $wallet] = $this->prepared();
        Http::fake(['https://api.circle.com/v1/w3s/wallets/'.$wallet['wallet_id'].'/balances' => Http::response(['data' => ['tokenBalances' => [
            ['token' => ['blockchain' => 'BASE', 'symbol' => 'USDC', 'isNative' => false, 'decimals' => 6, 'standard' => 'ERC20', 'tokenAddress' => '0x'.str_repeat('b', 40)], 'amount' => '99999'],
            ['token' => ['blockchain' => 'BASE', 'isNative' => true, 'decimals' => 18], 'amount' => '0.000000000000000001'],
        ]]])]);
        $this->postJson('/api/customer/wallet', ['action' => 'balance', 'network' => 'base-mainnet'])->assertOk()->assertJsonPath('balance.amount', null)->assertJsonPath('balance.eth_amount', '0.000000000000000001');
        $this->getJson('/api/customer/wallet')->assertDontSee('LIVE_API_KEY:test')->assertDontSee('entitySecret');
    }

    public function test_customer_cannot_select_another_accounts_wallet(): void
    {
        [, $wallet] = $this->prepared();
        $this->login();
        $this->getJson('/api/customer/wallet?wallet_id='.$wallet['wallet_id'])->assertJsonPath('linked', false);
        $this->postJson('/api/customer/wallet', ['action' => 'balance', 'network' => 'base-mainnet', 'wallet_id' => $wallet['wallet_id']])->assertConflict();
        Http::assertNothingSent();
    }
}
