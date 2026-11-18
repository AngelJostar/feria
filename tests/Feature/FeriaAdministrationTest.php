<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Database\Seeders\FeriaCatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class FeriaAdministrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function administrator(): void
    {
        $this->seed(FeriaCatalogSeeder::class);
        $account = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $this->actingAs($account)->withSession(['account_version' => 1]);
        Http::preventStrayRequests();
    }

    private function operation(string $action, array $data = [], ?string $key = null): TestResponse
    {
        return $this->postJson('/api/lab', ['action' => $action, 'data' => $data, 'key' => $key ?? (string) Str::uuid()]);
    }

    public function test_guest_and_customer_cannot_read_administration_or_mutate_catalog(): void
    {
        $this->getJson('/api/catalog')->assertUnauthorized();
        $account = FeriaAccount::factory()->create();
        $this->actingAs($account)->withSession(['account_version' => 1]);
        $this->get('/administracion')->assertForbidden();
        $this->postJson('/api/catalog', [])->assertForbidden();
        $this->postJson('/api/lab', [])->assertForbidden();
        $this->post('/administracion/circle', [])->assertForbidden();
    }

    public function test_administrator_can_open_all_migrated_sections(): void
    {
        $this->administrator();
        foreach (['/administracion', '/administracion/usuarios', '/administracion/catalogo', '/administracion/laboratorio'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->getJson('/api/catalog')->assertOk()->assertJsonCount(7, 'assets')->assertJsonCount(10, 'networks')->assertJsonCount(15, 'pairs');
    }

    public function test_catalog_creates_an_audited_asset_and_replays_without_duplicate(): void
    {
        $this->administrator();
        $payload = ['action' => 'create-asset', 'key' => (string) Str::uuid(), 'version' => 0, 'data' => ['id' => 'example', 'name' => 'Example token', 'symbol' => 'EXA']];
        $this->postJson('/api/catalog', $payload)->assertOk()->assertJsonPath('version', 1)->assertJsonPath('replayed', false);
        $this->postJson('/api/catalog', $payload)->assertOk()->assertJsonPath('version', 1)->assertJsonPath('replayed', true);
        $this->assertDatabaseHas('feria_assets', ['id' => 'example', 'symbol' => 'EXA']);
        $this->assertDatabaseCount('feria_catalog_audit', 1);
        $this->postJson('/api/catalog', array_replace($payload, ['data' => ['id' => 'other', 'name' => 'Other token', 'symbol' => 'OTR']]))->assertConflict();
        $this->assertDatabaseMissing('feria_assets', ['id' => 'other']);
    }

    public function test_stale_catalog_revision_cannot_overwrite_changes(): void
    {
        $this->administrator();
        $this->postJson('/api/catalog', ['action' => 'create-asset', 'key' => (string) Str::uuid(), 'version' => 0, 'data' => ['id' => 'example', 'name' => 'Example', 'symbol' => 'EXA']])->assertOk();
        $this->postJson('/api/catalog', ['action' => 'update-pair', 'key' => (string) Str::uuid(), 'version' => 0, 'data' => ['id' => 'usdc-base-mainnet', 'state' => 'paused', 'notes' => 'stale']])->assertConflict();
        $this->assertDatabaseHas('feria_asset_networks', ['id' => 'usdc-base-mainnet', 'state' => 'enabled']);
    }

    public function test_catalog_network_and_pair_creation_validates_native_asset(): void
    {
        $this->administrator();
        $this->postJson('/api/catalog', ['action' => 'create-network', 'key' => (string) Str::uuid(), 'version' => 0, 'data' => [
            'id' => 'example-net', 'name' => 'Example network', 'family' => 'evm', 'environment' => 'testnet', 'chain_ref' => 'eip155:1234567',
            'provider' => 'unassigned', 'provider_code' => '', 'gas_asset' => 'eth',
        ]])->assertOk()->assertJsonPath('version', 1);
        $payload = ['action' => 'create-pair', 'key' => (string) Str::uuid(), 'version' => 1, 'data' => [
            'asset_id' => 'usdc', 'network_id' => 'example-net', 'identifier' => 'native', 'decimals' => 6, 'state' => 'draft', 'notes' => '',
        ]];
        $this->postJson('/api/catalog', $payload)->assertUnprocessable();
        $this->assertDatabaseMissing('feria_asset_networks', ['network_id' => 'example-net']);
        $payload['data']['asset_id'] = 'eth';
        $payload['data']['decimals'] = 18;
        $this->postJson('/api/catalog', $payload)->assertOk()->assertJsonPath('version', 2);
    }

    public function test_catalog_cannot_enable_an_unimplemented_connector(): void
    {
        $this->administrator();
        $this->postJson('/api/catalog', ['action' => 'update-pair', 'key' => (string) Str::uuid(), 'version' => 0,
            'data' => ['id' => 'usdc-base-mainnet', 'state' => 'enabled', 'notes' => '']])->assertUnprocessable();
        $this->assertDatabaseCount('feria_catalog_audit', 0);
    }

    public function test_seed_preserves_administrator_changes_and_lab_history(): void
    {
        $this->administrator();
        $this->postJson('/api/catalog', ['action' => 'update-pair', 'key' => (string) Str::uuid(), 'version' => 0,
            'data' => ['id' => 'usdc-base-mainnet', 'state' => 'paused', 'notes' => 'Cambio local']])->assertOk();
        $this->operation('scenario')->assertOk();
        $this->seed(FeriaCatalogSeeder::class);
        $this->assertDatabaseHas('feria_asset_networks', ['id' => 'usdc-base-mainnet', 'state' => 'paused', 'notes' => 'Cambio local']);
        $this->getJson('/api/lab')->assertJsonCount(2, 'users')->assertJsonPath('version', 1);
    }

    public function test_simulated_transfer_is_balanced_and_idempotent(): void
    {
        $this->administrator();
        $scenario = $this->operation('scenario')->assertOk()->json('snapshot');
        $key = (string) Str::uuid();
        $data = ['userId' => $scenario['users'][0]['id'], 'toUserId' => $scenario['users'][1]['id'], 'amount' => '100.000001'];
        $this->operation('transfer', $data, $key)->assertOk()->assertJsonPath('snapshot.users.0.available', 899999999)
            ->assertJsonPath('snapshot.users.1.available', 100000001)->assertJsonPath('snapshot.reconciliation.ok', true);
        $this->operation('transfer', $data, $key)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('snapshot.version', 2);
        $data['amount'] = '200';
        $this->operation('transfer', $data, $key)->assertConflict();
        $this->getJson('/api/lab')->assertJsonPath('users.0.available', 899999999);
    }

    public function test_simulated_insufficient_balance_and_self_transfer_do_not_write(): void
    {
        $this->administrator();
        $snapshot = $this->operation('scenario')->assertOk()->json('snapshot');
        $this->operation('transfer', ['userId' => $snapshot['users'][0]['id'], 'toUserId' => $snapshot['users'][1]['id'], 'amount' => '1001'])->assertUnprocessable();
        $this->operation('transfer', ['userId' => $snapshot['users'][0]['id'], 'toUserId' => $snapshot['users'][0]['id'], 'amount' => '1'])->assertUnprocessable();
        $this->getJson('/api/lab')->assertJsonPath('version', 1)->assertJsonPath('reconciliation.assets', 1000000000);
    }

    public function test_unknown_withdrawal_keeps_reserves_and_cannot_be_rebroadcast_or_cancelled(): void
    {
        $this->administrator();
        $scenario = $this->operation('scenario')->assertOk()->json('snapshot');
        $withdrawal = $this->operation('withdraw', ['userId' => $scenario['users'][0]['id'], 'amount' => '100', 'destination' => 'sim:external:test'])
            ->assertOk()->json('snapshot.withdrawals.0.id');
        $data = ['withdrawalId' => $withdrawal];
        $this->operation('approve', $data)->assertOk();
        $this->operation('broadcast', $data)->assertOk()->assertJsonPath('snapshot.reconciliation.committed', 100000000);
        $this->operation('unknown', $data)->assertOk();
        $this->operation('cancel', $data)->assertConflict();
        $this->operation('broadcast', $data)->assertConflict();
        $this->getJson('/api/lab')->assertJsonPath('reconciliation.reserved', 100000000)->assertJsonPath('reconciliation.hotAvailable', 900000000);
        $this->operation('confirm', $data)->assertOk()->assertJsonPath('snapshot.reconciliation.assets', 900000000)
            ->assertJsonPath('snapshot.reconciliation.reserved', 0)->assertJsonPath('snapshot.reconciliation.ok', true);
        $this->operation('confirm', $data)->assertConflict();
    }

    public function test_deposits_and_sweeps_preserve_total_and_deduplicate_reference(): void
    {
        $this->administrator();
        $snapshot = $this->operation('create-user', ['name' => 'Prueba'])->assertOk()->json('snapshot');
        $id = $snapshot['users'][0]['id'];
        $deposit = ['userId' => $id, 'amount' => '10.25', 'reference' => 'sim:deposit:reference'];
        $this->operation('deposit', $deposit)->assertOk()->assertJsonPath('snapshot.users.0.onWallet', 10250000);
        $this->operation('deposit', $deposit)->assertOk()->assertJsonPath('snapshot.reconciliation.assets', 10250000);
        $this->operation('sweep', ['userId' => $id, 'amount' => '10.25'])->assertOk()->assertJsonPath('snapshot.reconciliation.hot', 10250000)
            ->assertJsonPath('snapshot.users.0.onWallet', 0)->assertJsonPath('snapshot.reconciliation.ok', true);
        $this->operation('deposit', array_replace($deposit, ['amount' => '11']))->assertConflict();
        $this->operation('sweep', ['userId' => $id, 'amount' => '1'])->assertUnprocessable();
    }

    public function test_definitive_failure_returns_reserved_funds(): void
    {
        $this->administrator();
        $s = $this->operation('scenario')->assertOk()->json('snapshot');
        $id = $this->operation('withdraw', ['userId' => $s['users'][0]['id'], 'amount' => '20', 'destination' => 'sim:external:test'])->assertOk()->json('snapshot.withdrawals.0.id');
        $this->operation('approve', ['withdrawalId' => $id])->assertOk();
        $this->operation('broadcast', ['withdrawalId' => $id])->assertOk();
        $this->operation('fail', ['withdrawalId' => $id])->assertOk()->assertJsonPath('snapshot.users.0.available', 1000000000)
            ->assertJsonPath('snapshot.reconciliation.committed', 0)->assertJsonPath('snapshot.reconciliation.ok', true);
    }

    public function test_circle_configuration_encrypts_secrets_and_does_not_create_wallets(): void
    {
        $this->administrator();
        Http::fake([
            'api.circle.com/v1/w3s/config/entity/publicKey' => Http::response(['data' => ['publicKey' => 'test-public-key']]),
            'api.circle.com/v1/w3s/wallets' => Http::response(['data' => ['wallets' => []]]),
        ]);
        $secret = str_repeat('a', 64);
        $this->post('/administracion/circle', ['apiKey' => 'LIVE_API_KEY:test', 'entitySecret' => $secret])->assertRedirect('/administracion');
        $encrypted = DB::table('circle_mainnet_config')->where('id', 'mainnet')->value('encrypted');
        $this->assertStringNotContainsString($secret, $encrypted);
        $this->assertSame($secret, json_decode(Crypt::decryptString($encrypted), true)['entitySecret']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r->method() === 'GET' && $r->url() === 'https://api.circle.com/v1/w3s/wallets');
        $this->get('/administracion')->assertOk()->assertDontSee('LIVE_API_KEY:test')->assertDontSee($secret);
    }

    public function test_failed_provider_verification_does_not_store_credentials(): void
    {
        $this->administrator();
        Http::fake(['api.circle.com/*' => Http::response([], 401)]);
        $this->postJson('/administracion/circle', ['apiKey' => 'LIVE_API_KEY:test', 'entitySecret' => str_repeat('a', 64)])->assertUnprocessable();
        $this->assertDatabaseCount('circle_mainnet_config', 0);
    }

    public function test_invalid_circle_fields_are_not_flashed_to_session(): void
    {
        $this->administrator();
        $this->from('/administracion')->post('/administracion/circle', ['apiKey' => 'wrong', 'entitySecret' => 'secret'])
            ->assertSessionHasErrors(['apiKey', 'entitySecret'])->assertSessionMissing('_old_input.apiKey')->assertSessionMissing('_old_input.entitySecret');
        Http::assertNothingSent();
    }
}
