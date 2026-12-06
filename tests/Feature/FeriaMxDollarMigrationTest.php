<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use App\Services\CustomerMxDollarWallets;
use App\Services\MxDollarChain;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeriaMxDollarMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const CONTRACT = '0x1111111111111111111111111111111111111111';

    public function test_migration_preserves_legacy_custody_and_history_without_copying_token_balances(): void
    {
        Http::preventStrayRequests();
        $account = FeriaAccount::factory()->create();
        $encrypted = Crypt::encryptString(str_repeat('1', 64));
        DB::table('customer_mxnt_wallets')->insert([
            'account_id' => $account->id, 'network' => 'base-sepolia', 'chain_id' => 84532,
            'address' => '0x'.str_repeat('a', 40), 'encrypted_private_key' => $encrypted,
            'amount' => '500', 'checked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->legacyEvent();
        $migration = require database_path('migrations/2026_12_02_131319_create_mx_dollar_tables.php');
        $migration->down();
        $migration->up();

        $this->assertDatabaseHas('customer_mxnt_wallets', ['account_id' => $account->id, 'amount' => '500', 'encrypted_private_key' => $encrypted]);
        $this->assertDatabaseHas('customer_mx_dollar_wallets', ['account_id' => $account->id, 'address' => '0x'.str_repeat('a', 40),
            'encrypted_private_key' => $encrypted, 'amount' => null, 'checked_at' => null, 'balance_contract_address' => null]);
        $this->assertDatabaseCount('mxnt_chain_events', 1);
        $this->assertDatabaseCount('mx_dollar_chain_events', 0);
        $this->assertDatabaseHas('mx_dollar_index_state', ['id' => 1, 'contract_address' => null, 'next_block' => null, 'issued_units' => '0']);
        Http::assertNothingSent();
    }

    public function test_pending_deployment_exposes_unknown_balances_and_separate_read_only_legacy_history(): void
    {
        $this->admin();
        config(['mx-dollar.contract_address' => null, 'mx-dollar.deployment_block' => null]);
        Http::preventStrayRequests();
        $this->legacyEvent();
        DB::table('mxnt_index_state')->where('id', 1)->update(['next_block' => 101, 'issued_units' => '500000000', 'updated_at' => now()]);

        $this->getJson('/api/admin/mx-dollar')->assertOk()->assertJsonPath('chain.configured', false)
            ->assertJsonPath('chain.available', false)->assertJsonPath('chain.supply', null)->assertJsonPath('history', [])
            ->assertJsonPath('legacy.symbol', 'MXNT')->assertJsonPath('legacy.readOnly', true)
            ->assertJsonPath('legacy.contractAddress', CustomerMxDollarWallets::LEGACY_CONTRACT_ADDRESS)
            ->assertJsonPath('legacy.history.0.amount', '500')->assertJsonPath('legacy.issued', '500');
        $this->getJson('/api/admin/mx-dollar/artifact')->assertOk()->assertJsonPath('contractName', 'MXDollarTestnet');
        Http::assertNothingSent();
    }

    public static function unavailableContracts(): array
    {
        return [[null], [''], ['0x'.str_repeat('0', 40)], [CustomerMxDollarWallets::LEGACY_CONTRACT_ADDRESS], ['invalid']];
    }

    #[DataProvider('unavailableContracts')]
    public function test_unconfigured_or_legacy_contract_never_exposes_a_customer_balance_or_receive_capability(?string $contract): void
    {
        Http::preventStrayRequests();
        config(['mx-dollar.contract_address' => $contract]);
        $account = FeriaAccount::factory()->create();
        $this->withToken($account->createToken('mx-dollar-test')->plainTextToken);
        $this->getJson('/api/mobile/overview')->assertOk()->assertJsonPath('mxDollar.asset', 'MX$')
            ->assertJsonPath('mxDollar.contractAddress', null)->assertJsonPath('mxDollar.amount', null)
            ->assertJsonPath('mxDollar.capabilities.receive', false)->assertJsonMissingPath('mxnt');
        Http::assertNothingSent();
    }

    public function test_cached_balances_and_ledger_from_another_contract_are_not_relabelled(): void
    {
        $this->freezeTime();
        config(['mx-dollar.contract_address' => self::CONTRACT, 'mx-dollar.deployment_block' => 100]);
        $account = FeriaAccount::factory()->create();
        DB::table('customer_mx_dollar_wallets')->insert([
            'account_id' => $account->id, 'network' => 'base-sepolia', 'chain_id' => 84532,
            'address' => '0x'.str_repeat('a', 40), 'encrypted_private_key' => 'not-public',
            'amount' => '500', 'checked_at' => now(), 'balance_contract_address' => '0x'.str_repeat('2', 40),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('mx_dollar_index_state')->where('id', 1)->update(['contract_address' => '0x'.str_repeat('2', 40), 'next_block' => 200, 'issued_units' => '500000000']);
        Http::preventStrayRequests();
        Http::fake(['https://sepolia.base.org' => Http::failedConnection()]);

        $snapshot = app(CustomerMxDollarWallets::class)->snapshot($account->id);
        $this->assertNull($snapshot['amount']);
        $this->assertFalse($snapshot['capabilities']['receive']);
        $this->assertDatabaseHas('customer_mx_dollar_wallets', ['account_id' => $account->id, 'amount' => null]);
        $this->admin();
        $this->getJson('/api/admin/mx-dollar')->assertOk()->assertJsonPath('history', [])
            ->assertJsonPath('indexing.complete', false)->assertJsonPath('indexing.issued', null)
            ->assertJsonPath('indexing.error', 'El historial pertenece a otro contrato. Revisa la configuración de MX$.');
        $this->assertDatabaseHas('mx_dollar_index_state', ['issued_units' => '500000000']);
        Http::assertSentCount(2);
    }

    public function test_old_admin_link_redirects_but_old_mutating_api_is_not_reused(): void
    {
        $this->admin();
        Http::preventStrayRequests();
        $this->get('/administracion/mxnt')->assertRedirectToRoute('admin.mx-dollar');
        $this->postJson('/api/admin/mxnt/sync')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_deployment_verification_prints_only_verified_configuration_and_restores_runtime_config(): void
    {
        config(['mx-dollar.contract_address' => null]);
        $this->fakeDeployment();

        $this->assertSame(0, Artisan::call('feria:mx-dollar-verify-deployment', ['contract' => self::CONTRACT, '--deployment-block' => '100']));
        $output = Artisan::output();
        $this->assertStringContainsString('MX_DOLLAR_CONTRACT_ADDRESS='.self::CONTRACT, $output);
        $this->assertStringContainsString('MX_DOLLAR_DEPLOYMENT_BLOCK=100', $output);
        $this->assertStringContainsString('No se modificó .env', $output);
        $this->assertNull(config('mx-dollar.contract_address'));
        Http::assertSentCount(3);
    }

    public function test_deployment_verification_rejects_wrong_symbol_without_printing_configuration(): void
    {
        $this->fakeDeployment('MXNT');

        $this->assertSame(1, Artisan::call('feria:mx-dollar-verify-deployment', ['contract' => self::CONTRACT, '--deployment-block' => '100']));
        $this->assertStringNotContainsString('MX_DOLLAR_CONTRACT_ADDRESS=', Artisan::output());
        Http::assertSentCount(3);
    }

    public static function invalidDeployments(): array
    {
        return [
            'wrong runtime' => [self::CONTRACT, '100', true, 2],
            'contract already existed' => [self::CONTRACT, '101', false, 3],
            'insufficient confirmations' => [self::CONTRACT, '1001', false, 2],
            'invalid block' => [self::CONTRACT, '0', false, 0],
            'legacy contract' => [CustomerMxDollarWallets::LEGACY_CONTRACT_ADDRESS, '100', false, 0],
        ];
    }

    #[DataProvider('invalidDeployments')]
    public function test_deployment_verification_rejects_invalid_runtime_block_or_legacy_address(string $contract, string $block, bool $wrongRuntime, int $requests): void
    {
        config(['mx-dollar.contract_address' => null]);
        $this->fakeDeployment('MX$', $wrongRuntime);

        $this->assertSame(1, Artisan::call('feria:mx-dollar-verify-deployment', ['contract' => $contract, '--deployment-block' => $block]));
        $this->assertStringNotContainsString('MX_DOLLAR_CONTRACT_ADDRESS=', Artisan::output());
        $this->assertNull(config('mx-dollar.contract_address'));
        Http::assertSentCount($requests);
    }

    private function admin(): void
    {
        $this->actingAs(FeriaAccount::factory()->create(['role' => 'ADMIN']))->withSession(['account_version' => 1]);
    }

    private function legacyEvent(): void
    {
        DB::table('mxnt_chain_events')->insert(['transaction_hash' => '0x'.str_repeat('a', 64), 'log_index' => 0,
            'block_number' => 100, 'block_hash' => '0x'.str_repeat('b', 64), 'type' => 'mint',
            'from_address' => MxDollarChain::ZERO, 'to_address' => MxDollarChain::TREASURY,
            'amount_units' => '500000000', 'indexed_at' => now()]);
    }

    private function fakeDeployment(string $symbol = 'MX$', bool $wrongRuntime = false): void
    {
        Http::preventStrayRequests();
        $runtime = $wrongRuntime ? '0x6000' : app(MxDollarChain::class)->artifact()['deployedBytecode'];
        Http::fake(['https://sepolia.base.org' => function (Request $request) use ($symbol, $runtime) {
            $results = [];
            foreach ($request->data() as $call) {
                $params = $call['params'];
                $result = match ($call['method']) {
                    'eth_chainId' => '0x14a34',
                    'eth_blockNumber' => '0x3f4',
                    'eth_getCode' => $params[1] === '0x63' ? '0x' : $runtime,
                    'eth_getBlockByNumber' => ['number' => $params[0], 'hash' => '0x'.str_repeat('a', 64)],
                    'eth_call' => match (substr($params[0]['data'], 0, 10)) {
                        '0x313ce567' => '0x'.str_pad('6', 64, '0', STR_PAD_LEFT),
                        '0x84ef8ffc' => '0x'.str_pad(substr(MxDollarChain::TREASURY, 2), 64, '0', STR_PAD_LEFT),
                        '0x95d89b41' => '0x'.str_pad('20', 64, '0', STR_PAD_LEFT).str_pad(dechex(strlen($symbol)), 64, '0', STR_PAD_LEFT).str_pad(bin2hex($symbol), 64, '0'),
                        default => '0x'.str_repeat('0', 64),
                    },
                };
                $results[] = ['jsonrpc' => '2.0', 'id' => $call['id'], 'result' => $result];
            }

            return Http::response($results);
        }]);
    }
}
