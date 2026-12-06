<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Database\Seeders\FeriaCatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class FeriaMobileAdminTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_routes_return_401_without_a_token_and_403_for_customer_tokens(): void
    {
        $this->getJson('/api/mobile/admin/overview')->assertUnauthorized();
        $this->postJson('/api/mobile/admin/treasury/transfers', ['action' => 'prepare'])->assertUnauthorized();

        $customer = FeriaAccount::factory()->create();
        $this->withToken($customer->createToken('customer-device')->plainTextToken);
        $this->getJson('/api/mobile/admin/accounts')->assertForbidden();
        $this->getJson('/api/mobile/admin/treasury')->assertForbidden();
        $this->postJson('/api/mobile/admin/gas', ['action' => 'policy'])->assertForbidden();
        $this->postJson('/api/mobile/admin/treasury/wallet', ['action' => 'setup'])->assertForbidden();
        $this->assertDatabaseCount('circle_wallet_operations', 0);
    }

    public function test_admin_overview_exposes_counts_without_credentials_or_provider_requests(): void
    {
        $admin = $this->admin();
        $this->seed(FeriaCatalogSeeder::class);
        DB::table('circle_mainnet_config')->insert([
            'id' => 'mainnet', 'encrypted' => 'private-provider-credentials', 'created_at' => now(), 'verified_at' => now(),
        ]);
        Http::preventStrayRequests();

        $this->getJson('/api/mobile/admin/overview')->assertOk()
            ->assertJsonPath('counts.accounts', 1)->assertJsonPath('counts.assets', 7)
            ->assertJsonPath('counts.networks', 10)->assertJsonPath('counts.pendingTransfers', 0)
            ->assertJsonPath('accounts.0.id', $admin->id)->assertJsonPath('treasury.wallet', null)
            ->assertJsonMissingPath('connection.encrypted')->assertJsonMissingPath('accounts.0.password');
        $this->getJson('/api/mobile/admin/multired')->assertOk()->assertJsonCount(2, 'networks');
        $this->getJson('/api/mobile/admin/gas')->assertOk()->assertJsonCount(2, 'treasuries');
        Http::assertNothingSent();
    }

    public function test_account_search_returns_pagination_business_status_and_only_active_session_counts(): void
    {
        $this->freezeTime();
        $admin = $this->admin();
        $business = FeriaAccount::factory()->create(['username' => 'cafeteria', 'name' => 'Cafetería Central']);
        DB::table('merchant_profiles')->insert(['account_id' => $business->id, 'owner_admin_id' => $admin->id, 'name' => $business->name, 'created_at' => now()]);
        $business->createToken('active-device', ['*'], now()->addDay());
        $business->createToken('expired-device', ['*'], now()->subDay());
        $business->createToken('old-device')->accessToken->forceFill(['created_at' => now()->subDays(31)])->save();

        $this->getJson('/api/mobile/admin/accounts?search=%40cafeteria')->assertOk()
            ->assertJsonCount(1, 'accounts')->assertJsonPath('accounts.0.id', $business->id)
            ->assertJsonPath('accounts.0.is_business', true)->assertJsonPath('accounts.0.mobile_sessions', 1)
            ->assertJsonPath('pagination', ['page' => 1, 'lastPage' => 1, 'total' => 1])
            ->assertJsonMissingPath('accounts.0.password');
        $this->getJson('/api/mobile/admin/accounts?page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
    }

    public function test_mobile_business_creation_returns_only_the_administrators_own_accounts(): void
    {
        $admin = $this->admin();
        $otherAdmin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $otherBusiness = FeriaAccount::factory()->create();
        DB::table('merchant_profiles')->insert(['account_id' => $otherBusiness->id, 'owner_admin_id' => $otherAdmin->id, 'name' => 'Otro negocio', 'created_at' => now()]);

        $this->postJson('/api/mobile/admin/businesses', ['name' => 'Café local', 'username' => 'cafe_local'])
            ->assertOk()->assertJsonCount(1, 'businesses')->assertJsonPath('businesses.0.username', 'cafe_local')
            ->assertJsonPath('businesses.0.address', null)->assertJsonMissingPath('businesses.0.password');
        $this->assertDatabaseHas('merchant_profiles', ['owner_admin_id' => $admin->id, 'name' => 'Café local']);
        $this->getJson('/api/mobile/admin/businesses')->assertOk()->assertJsonCount(1, 'businesses');
    }

    public function test_gas_policy_updates_return_the_mobile_snapshot_and_preserve_idempotency(): void
    {
        $admin = $this->admin();
        Http::preventStrayRequests();
        $payload = [
            'action' => 'policy', 'network' => 'BASE', 'requestId' => (string) Str::uuid(), 'version' => 0, 'paused' => true,
            'minReserveEth' => '0.0005', 'lowBalanceEth' => '0.001', 'maxAdvanceEth' => '0.0002', 'dailyBudgetEth' => '0.005',
            'evidence' => 'Política piloto aprobada para preparar cotizaciones.',
        ];

        $this->postJson('/api/mobile/admin/gas', $payload)->assertOk()->assertJsonPath('treasuries.1.network', 'BASE')
            ->assertJsonPath('treasuries.1.row.policy_version', 1)->assertJsonPath('treasuries.1.row.max_advance_eth', '0.0002');
        $this->postJson('/api/mobile/admin/gas', $payload)->assertOk();
        $this->assertDatabaseCount('feria_gas_treasury_audit', 1);
        $this->assertDatabaseHas('feria_gas_treasury_audit', ['actor_account_id' => $admin->id, 'action' => 'POLICY']);
        Http::assertNothingSent();
    }

    public function test_mobile_treasury_drafts_return_state_and_release_reservations_on_discard(): void
    {
        $this->freezeTime();
        $this->admin();
        $this->seed(FeriaCatalogSeeder::class);
        DB::table('feria_asset_networks')->where('id', 'usdc-base-mainnet')->update(['state' => 'enabled']);
        DB::table('circle_wallet_registry')->insert([
            'purpose' => 'treasury', 'wallet_id' => (string) Str::uuid(), 'address' => '0x'.str_repeat('1', 40),
            'network' => 'base-mainnet', 'wallet_json' => '{}', 'token_id' => (string) Str::uuid(),
            'amount' => '10', 'eth_amount' => '0.01', 'balance_at' => now(), 'verified_at' => now(), 'created_at' => now(),
        ]);
        Http::preventStrayRequests();
        $id = (string) Str::uuid();
        $payload = ['action' => 'prepare', 'id' => $id, 'destination' => '0x'.str_repeat('2', 40), 'amount' => '0.1'];

        $this->postJson('/api/mobile/admin/treasury/transfers', $payload)->assertOk()
            ->assertJsonPath('transfers.transfers.0.id', $id)->assertJsonPath('transfers.transfers.0.state', 'DRAFT')
            ->assertJsonPath('reservations.0.state', 'HELD');
        $this->postJson('/api/mobile/admin/treasury/transfers', $payload)->assertOk();
        $this->assertDatabaseCount('circle_mainnet_transfers', 1);
        $this->postJson('/api/mobile/admin/treasury/transfers', ['action' => 'discard', 'id' => $id])->assertOk()
            ->assertJsonPath('transfers.transfers.0.state', 'DISCARDED')->assertJsonPath('reservations.0.state', 'RELEASED');
        $this->assertDatabaseHas('feria_fee_reservations', ['transfer_id' => $id, 'state' => 'RELEASED']);
        Http::assertNothingSent();
    }

    public function test_mobile_treasury_requires_explicit_confirmation_before_creating_real_wallets(): void
    {
        $this->admin();
        Http::preventStrayRequests();

        $this->postJson('/api/mobile/admin/treasury/wallet', ['action' => 'setup', 'confirmNetwork' => 'BASE'])
            ->assertUnprocessable()->assertJsonValidationErrors('confirmRealWallet');
        $this->postJson('/api/mobile/admin/gas', ['action' => 'setup', 'network' => 'BASE'])
            ->assertUnprocessable()->assertJsonValidationErrors(['confirmedNetwork', 'confirmRealWallet']);
        $this->assertDatabaseCount('circle_wallet_operations', 0);
        Http::assertNothingSent();
    }

    private function admin(): FeriaAccount
    {
        $account = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $this->withToken($account->createToken('admin-device')->plainTextToken);

        return $account;
    }
}
