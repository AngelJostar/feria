<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use App\Services\MxDollarChain;
use Brick\Math\BigInteger;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeriaMxDollarAdministrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mx-dollar.contract_address' => '0x1111111111111111111111111111111111111111', 'mx-dollar.deployment_block' => 100]);
    }

    public function test_all_admin_endpoints_require_authentication(): void
    {
        Http::preventStrayRequests();
        $this->getJson('/api/admin/mx-dollar')->assertUnauthorized();
        $this->getJson('/api/admin/mx-dollar/artifact')->assertUnauthorized();
        foreach (['sync', 'reserves', 'redemptions', 'redemptions/'.Str::uuid().'/cancel'] as $path) {
            $this->postJson('/api/admin/mx-dollar/'.$path, [])->assertUnauthorized();
        }
        Http::assertNothingSent();
    }

    public function test_customer_cannot_view_or_change_issuer_data(): void
    {
        Http::preventStrayRequests();
        $this->actingAs(FeriaAccount::factory()->create())->withSession(['account_version' => 1]);
        $this->getJson('/api/admin/mx-dollar')->assertForbidden();
        $this->getJson('/api/admin/mx-dollar/artifact')->assertForbidden();
        $this->get('/administracion/mx-dollar')->assertForbidden();
        foreach (['sync', 'reserves', 'redemptions', 'redemptions/'.Str::uuid().'/cancel'] as $path) {
            $this->postJson('/api/admin/mx-dollar/'.$path, [])->assertForbidden();
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('mx_dollar_reserve_entries', 0);
    }

    public function test_mainnet_preparation_link_does_not_switch_the_issuer_panel_from_sepolia(): void
    {
        $this->admin();
        config(['mx-dollar.deployment_url' => 'http://127.0.0.1:9876/']);
        Http::preventStrayRequests();

        $this->get('/administracion/mx-dollar')->assertOk()
            ->assertSee('http://127.0.0.1:9876/mainnet.html')
            ->assertSee('Preparar piloto Mainnet')
            ->assertSee('BASE SEPOLIA · PROTOTIPO MX$')
            ->assertViewHas('mxDollarConfig', fn (array $config): bool => $config['chainId'] === 84532
                && $config['rpcUrl'] === 'https://sepolia.base.org'
                && $config['contractAddress'] === '0x1111111111111111111111111111111111111111');

        Http::assertNothingSent();
    }

    public function test_snapshot_reads_all_values_at_one_confirmed_block_without_losing_precision(): void
    {
        $this->admin();
        $this->fakeChain(['supply' => '123456789012345678901234567890', 'balance' => '500000000']);

        $response = $this->getJson('/api/admin/mx-dollar')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('chain.available', true)->assertJsonPath('chain.blockNumber', 1000)
            ->assertJsonPath('chain.supply', '123456789012345678901234.56789')
            ->assertJsonPath('chain.treasuryBalance', '500')->assertJsonPath('chain.circulating', '123456789012345678900734.56789')
            ->assertJsonPath('indexing.issued', null)->assertJsonPath('indexing.burned', null)->assertJsonPath('reserve.simulation', true);

        Http::assertSent(function (Request $request): bool {
            $calls = $request->data();
            if (count($calls) !== 7) {
                return false;
            }
            foreach ($calls as $call) {
                if ($call['method'] === 'eth_call' && $call['params'][1] !== '0x3e8') {
                    return false;
                }
            }

            return $calls[0]['params'][1] === '0x3e8';
        });
        $this->assertStringNotContainsString('encrypted_private_key', $response->getContent());
    }

    public function test_failed_rpc_does_not_display_zero_balances(): void
    {
        $this->admin();
        Http::preventStrayRequests();
        Http::fake(['https://sepolia.base.org' => Http::failedConnection()]);

        $this->getJson('/api/admin/mx-dollar')->assertOk()->assertJsonPath('chain.available', false)
            ->assertJsonPath('chain.supply', null)->assertJsonPath('chain.treasuryBalance', null)->assertJsonPath('chain.circulating', null);

        Http::assertSentCount(1);
    }

    public function test_public_rpc_rate_limit_retries_the_same_read_only_batch(): void
    {
        Http::preventStrayRequests();
        Sleep::fake();
        Http::fake(['https://sepolia.base.org' => Http::sequence()
            ->push([['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32007, 'message' => '25/second request limit reached']]])
            ->push([['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x14a34']])]);

        $result = app(MxDollarChain::class)->rpc([['eth_chainId', []]]);

        $this->assertSame(['0x14a34'], $result);
        Http::assertSentCount(2);
        Sleep::assertSleptTimes(1);
        Http::assertSent(fn (Request $request): bool => $request->data() === [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'eth_chainId', 'params' => []]]);
    }

    public function test_unexpected_runtime_is_not_trusted_and_artifact_contains_only_public_fields(): void
    {
        $this->admin();
        $this->fakeChain(['runtime' => '0x1234']);

        $this->getJson('/api/admin/mx-dollar')->assertOk()->assertJsonPath('chain.available', false)->assertJsonPath('chain.supply', null);
        $artifact = $this->getJson('/api/admin/mx-dollar/artifact')->assertOk()->assertJsonPath('contractName', 'MXDollarTestnet')->assertJsonPath('sourceName', 'src/MXDollarTestnet.sol')
            ->assertJsonStructure(['abi', 'bytecode', 'deployedBytecode'])->assertJsonMissingPath('privateKey');
        $this->assertInstanceOf(\stdClass::class, json_decode($artifact->getContent())->linkReferences);
        $this->assertInstanceOf(\stdClass::class, json_decode($artifact->getContent())->deployedLinkReferences);

        Http::assertSentCount(2);
    }

    public function test_sync_indexes_mints_burns_and_transfers_once_with_exact_totals(): void
    {
        $this->admin();
        config(['mx-dollar.deployment_block' => 100]);
        $logs = [$this->log(100, 1, MxDollarChain::ZERO, MxDollarChain::TREASURY, '1000000000'), $this->log(250, 2, MxDollarChain::TREASURY, '0x'.str_repeat('a', 40), '500000000'), $this->log(400, 3, '0x'.str_repeat('a', 40), MxDollarChain::ZERO, '100000000')];
        $this->fakeChain(['supply' => '900000000'], $logs);

        $this->postJson('/api/admin/mx-dollar/sync')->assertOk()->assertJsonPath('indexing.complete', true)->assertJsonPath('indexing.issued', '1000')->assertJsonPath('indexing.burned', '100')
            ->assertJsonPath('history.0.type', 'burn')->assertJsonPath('history.1.type', 'transfer')->assertJsonPath('history.2.type', 'mint');
        $this->postJson('/api/admin/mx-dollar/sync')->assertOk()->assertJsonPath('indexing.issued', '1000');

        $this->assertDatabaseCount('mx_dollar_chain_events', 3);
        $this->assertDatabaseHas('mx_dollar_index_state', ['next_block' => 1001, 'issued_units' => '1000000000', 'burned_units' => '100000000']);
        Http::assertSent(fn (Request $request): bool => $request->data()[0]['method'] === 'eth_getLogs');
    }

    public function test_sync_bounds_work_and_hides_incomplete_totals(): void
    {
        $this->admin();
        config(['mx-dollar.deployment_block' => 1]);
        $this->fakeChain(['head' => 5012]);

        $this->postJson('/api/admin/mx-dollar/sync')->assertOk()->assertJsonPath('indexing.complete', false)->assertJsonPath('indexing.nextBlock', 1001)->assertJsonPath('indexing.issued', null)->assertJsonPath('indexing.burned', null);

        $logRequests = Http::recorded(fn (Request $request): bool => $request->data()[0]['method'] === 'eth_getLogs');
        $this->assertCount(1, $logRequests);
        $logCalls = array_values(array_filter($logRequests->first()[0]->data(), fn (array $call): bool => $call['method'] === 'eth_getLogs'));
        $this->assertCount(5, $logCalls);
        foreach ($logCalls as $call) {
            $filter = $call['params'][0];
            $this->assertLessThanOrEqual(199, hexdec($filter['toBlock']) - hexdec($filter['fromBlock']));
        }
        Http::assertSentCount(4);
    }

    public function test_reorganization_rebuilds_index_before_reporting_issuance_totals(): void
    {
        $this->admin();
        config(['mx-dollar.deployment_block' => 100]);
        DB::table('mx_dollar_index_state')->where('id', 1)->update(['next_block' => 1001, 'last_block_hash' => '0x'.str_repeat('f', 64), 'issued_units' => '99000000000']);
        DB::table('mx_dollar_chain_events')->insert(['transaction_hash' => '0x'.str_repeat('e', 64), 'log_index' => 0, 'block_number' => 100, 'block_hash' => '0x'.str_repeat('f', 64), 'type' => 'mint', 'from_address' => MxDollarChain::ZERO, 'to_address' => MxDollarChain::TREASURY, 'amount_units' => '99000000000', 'indexed_at' => now()]);
        $this->fakeChain([], [$this->log(100, 1, MxDollarChain::ZERO, MxDollarChain::TREASURY, '1000000000')]);

        $this->postJson('/api/admin/mx-dollar/sync')->assertOk()->assertJsonPath('indexing.complete', false)->assertJsonPath('indexing.issued', null);
        $this->postJson('/api/admin/mx-dollar/sync')->assertOk()->assertJsonPath('indexing.complete', true)->assertJsonPath('indexing.issued', '1000');

        $this->assertDatabaseCount('mx_dollar_chain_events', 1);
        $this->assertDatabaseMissing('mx_dollar_chain_events', ['transaction_hash' => '0x'.str_repeat('e', 64)]);
        Http::assertSent(fn (Request $request): bool => $request->data()[0]['method'] === 'eth_getBlockByNumber');
    }

    public function test_failed_batch_preserves_cursor_and_exposes_partial_sync(): void
    {
        $this->admin();
        config(['mx-dollar.deployment_block' => 100]);
        $this->fakeChain(['failLogsAfter' => 299], [$this->log(100, 1, MxDollarChain::ZERO, MxDollarChain::TREASURY, '1000000000')]);

        $this->postJson('/api/admin/mx-dollar/sync')->assertOk()->assertJsonPath('indexing.nextBlock', 100)->assertJsonPath('indexing.issued', null)
            ->assertJsonPath('syncError', 'La sincronización quedó incompleta. Puedes continuar desde el último bloque guardado.');

        $this->assertDatabaseCount('mx_dollar_chain_events', 0);
        Http::assertSent(fn (Request $request): bool => $request->data()[0]['method'] === 'eth_getLogs');
    }

    public function test_incomplete_event_response_cannot_claim_reconciled_supply(): void
    {
        $this->admin();
        config(['mx-dollar.deployment_block' => 100]);
        $this->fakeChain();

        $this->postJson('/api/admin/mx-dollar/sync')->assertOk()->assertJsonPath('indexing.nextBlock', 1001)
            ->assertJsonPath('indexing.complete', false)->assertJsonPath('indexing.issued', null)->assertJsonPath('indexing.burned', null)
            ->assertJsonPath('syncError', 'El historial no coincide con el suministro del contrato. Los totales requieren revisión.');

        $this->assertDatabaseCount('mx_dollar_chain_events', 0);
        Http::assertSent(fn (Request $request): bool => $request->data()[0]['method'] === 'eth_getLogs');
    }

    public function test_log_from_orphaned_interior_block_is_not_indexed(): void
    {
        $this->admin();
        config(['mx-dollar.deployment_block' => 100]);
        $log = $this->log(150, 1, MxDollarChain::ZERO, MxDollarChain::TREASURY, '1000000000');
        $log['blockHash'] = '0x'.str_repeat('f', 64);
        $this->fakeChain([], [$log]);

        $this->postJson('/api/admin/mx-dollar/sync')->assertOk()->assertJsonPath('indexing.nextBlock', 100)
            ->assertJsonPath('indexing.complete', false)->assertJsonPath('indexing.issued', null)
            ->assertJsonPath('syncError', 'La sincronización quedó incompleta. Puedes continuar desde el último bloque guardado.');

        $this->assertDatabaseCount('mx_dollar_chain_events', 0);
        Http::assertSent(fn (Request $request): bool => $request->data()[0]['method'] === 'eth_getBlockByNumber');
    }

    public function test_overview_declares_variable_price_payments_without_a_peg_or_market_quote(): void
    {
        $this->admin();
        config(['mx-dollar.contract_address' => null]);
        Http::preventStrayRequests();

        $this->getJson('/api/admin/mx-dollar')->assertOk()
            ->assertJsonPath('economics.model', 'variable_price_payments')
            ->assertJsonPath('economics.utility', 'user_and_merchant_payments')
            ->assertJsonPath('economics.priceType', 'variable')
            ->assertJsonPath('economics.peg', null)
            ->assertJsonPath('economics.reserveBacked', false)
            ->assertJsonPath('economics.guaranteedRedemption', false)
            ->assertJsonPath('economics.marketPrice', null)
            ->assertJsonPath('economics.fiatCurrency', null)
            ->assertJsonPath('economics.legacySimulationsReadOnly', true)
            ->assertJsonPath('reserve.readOnly', true);

        Http::assertNothingSent();
    }

    #[DataProvider('reserveOperations')]
    public function test_simulated_reserve_mutations_return_409_without_changing_historical_balances(string $type): void
    {
        $admin = $this->admin();
        Http::preventStrayRequests();
        $entry = $this->historicalReserve($admin);
        $data = array_replace($this->reserveData('10'), ['type' => $type]);

        $this->postJson('/api/admin/mx-dollar/reserves', $data)->assertConflict()
            ->assertJsonPath('message', 'MX$ tiene precio variable, sin respaldo 1:1 ni canje garantizado. Las simulaciones anteriores son de solo lectura.');

        $this->assertDatabaseCount('mx_dollar_reserve_entries', 1);
        $this->assertDatabaseHas('mx_dollar_reserve_entries', $entry);
        $this->assertDatabaseHas('mx_dollar_simulated_reserve', ['id' => 1, 'balance_units' => '1234567890123457']);
        Http::assertNothingSent();
    }

    public static function reserveOperations(): array
    {
        return ['deposit' => ['deposit'], 'withdrawal' => ['withdrawal']];
    }

    public function test_replaying_historical_reserve_request_returns_409_without_changing_the_entry(): void
    {
        $admin = $this->admin();
        Http::preventStrayRequests();
        $entry = $this->historicalReserve($admin);
        $data = array_replace($this->reserveData('20'), ['idempotencyKey' => $entry['idempotency_key']]);

        $this->postJson('/api/admin/mx-dollar/reserves', $data)->assertConflict();

        $this->assertDatabaseCount('mx_dollar_reserve_entries', 1);
        $this->assertDatabaseHas('mx_dollar_reserve_entries', $entry);
        $this->assertDatabaseHas('mx_dollar_simulated_reserve', ['balance_units' => '1234567890123457']);
        Http::assertNothingSent();
    }

    public function test_redemption_request_returns_409_even_for_a_registered_wallet(): void
    {
        $this->admin();
        Http::preventStrayRequests();
        $customer = FeriaAccount::factory()->create();
        DB::table('customer_mx_dollar_wallets')->insert(['account_id' => $customer->id, 'network' => 'base-sepolia', 'chain_id' => 84532,
            'address' => '0x'.str_repeat('a', 40), 'encrypted_private_key' => 'secret-not-for-api', 'created_at' => now(), 'updated_at' => now()]);

        $this->postJson('/api/admin/mx-dollar/redemptions', $this->reserveData('12.123456') + ['accountId' => $customer->id])
            ->assertConflict()->assertJsonPath('message', 'MX$ tiene precio variable, sin respaldo 1:1 ni canje garantizado. Las simulaciones anteriores son de solo lectura.');

        $this->assertDatabaseEmpty('mx_dollar_redemptions');
        $this->assertDatabaseHas('mx_dollar_simulated_reserve', ['balance_units' => '0']);
        Http::assertNothingSent();
    }

    public function test_cancelling_historical_redemption_returns_409_and_preserves_the_entire_record(): void
    {
        $admin = $this->admin();
        Http::preventStrayRequests();
        $customer = FeriaAccount::factory()->create();
        $entry = $this->historicalRedemption($admin, $customer);

        $this->postJson('/api/admin/mx-dollar/redemptions/'.$entry['id'].'/cancel', ['reason' => 'Cancelación de prueba'])
            ->assertConflict()->assertJsonPath('message', 'MX$ tiene precio variable, sin respaldo 1:1 ni canje garantizado. Las simulaciones anteriores son de solo lectura.');

        $this->assertDatabaseCount('mx_dollar_redemptions', 1);
        $this->assertDatabaseHas('mx_dollar_redemptions', $entry + ['cancelled_by' => null, 'cancellation_reason' => null, 'cancelled_at' => null]);
        Http::assertNothingSent();
    }

    public function test_historical_simulations_remain_readable_without_becoming_current_backing_or_redemption_promises(): void
    {
        $admin = $this->admin();
        $customer = FeriaAccount::factory()->create();
        $reserve = $this->historicalReserve($admin);
        $redemption = $this->historicalRedemption($admin, $customer);
        config(['mx-dollar.contract_address' => null]);
        Http::preventStrayRequests();

        $this->getJson('/api/admin/mx-dollar')->assertOk()
            ->assertJsonPath('reserve.balance', '12345678901234.57')
            ->assertJsonPath('reserve.entries.0.id', $reserve['id'])
            ->assertJsonPath('reserve.entries.0.readOnly', true)
            ->assertJsonPath('reserve.entries.0.actorName', $admin->name)
            ->assertJsonPath('redemptions.0.id', $redemption['id'])
            ->assertJsonPath('redemptions.0.amount', '12.123456')
            ->assertJsonPath('redemptions.0.status', 'requested')
            ->assertJsonPath('redemptions.0.customerName', $customer->name)
            ->assertJsonPath('redemptions.0.simulation', true)
            ->assertJsonPath('redemptions.0.readOnly', true)
            ->assertJsonPath('economics.reserveBacked', false)
            ->assertJsonPath('economics.guaranteedRedemption', false);

        $this->assertDatabaseHas('mx_dollar_reserve_entries', $reserve);
        $this->assertDatabaseHas('mx_dollar_redemptions', $redemption);
        Http::assertNothingSent();
    }

    private function historicalReserve(FeriaAccount $admin): array
    {
        $entry = ['id' => (string) Str::uuid(), 'idempotency_key' => (string) Str::uuid(), 'actor_id' => $admin->id, 'type' => 'deposit',
            'amount_units' => '1234567890123457', 'reference' => 'HISTORICAL-001', 'reason' => 'Simulación histórica', 'simulation' => true, 'created_at' => '2026-12-01 12:00:00'];
        DB::table('mx_dollar_reserve_entries')->insert($entry);
        DB::table('mx_dollar_simulated_reserve')->where('id', 1)->update(['balance_units' => '1234567890123457']);

        return $entry;
    }

    private function historicalRedemption(FeriaAccount $admin, FeriaAccount $customer): array
    {
        $entry = ['id' => (string) Str::uuid(), 'idempotency_key' => (string) Str::uuid(), 'actor_id' => $admin->id, 'account_id' => $customer->id,
            'address' => '0x'.str_repeat('a', 40), 'amount_units' => '12123456', 'reference' => 'HISTORICAL-002', 'reason' => 'Simulación histórica',
            'status' => 'requested', 'simulation' => true, 'created_at' => '2026-12-01 12:00:00', 'updated_at' => '2026-12-01 12:00:00'];
        DB::table('mx_dollar_redemptions')->insert($entry);

        return $entry;
    }

    private function admin(): FeriaAccount
    {
        $account = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $this->actingAs($account)->withSession(['account_version' => 1]);

        return $account;
    }

    private function reserveData(string $amount): array
    {
        return ['idempotencyKey' => (string) Str::uuid(), 'type' => 'deposit', 'amount' => $amount, 'reference' => 'DEMO-001', 'reason' => 'Registro de prueba'];
    }

    private function fakeChain(array $options = [], array $logs = []): void
    {
        Http::preventStrayRequests();
        $runtime = json_decode(file_get_contents(resource_path('contracts/artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json')), true)['deployedBytecode'];
        Http::fake(['https://sepolia.base.org' => function (Request $request) use ($options, $logs, $runtime) {
            $results = [];
            foreach ($request->data() as $call) {
                $params = $call['params'];
                if ($call['method'] === 'eth_getLogs' && hexdec($params[0]['fromBlock']) > ($options['failLogsAfter'] ?? PHP_INT_MAX)) {
                    return Http::response([], 503);
                }
                $result = match ($call['method']) {
                    'eth_chainId' => '0x14a34',
                    'eth_blockNumber' => '0x'.dechex($options['head'] ?? 1012),
                    'eth_getCode' => $options['runtime'] ?? $runtime,
                    'eth_getBlockByNumber' => ['number' => $params[0], 'hash' => $this->hash(hexdec($params[0]))],
                    'eth_getLogs' => array_values(array_filter($logs, fn (array $log): bool => hexdec($log['blockNumber']) >= hexdec($params[0]['fromBlock']) && hexdec($log['blockNumber']) <= hexdec($params[0]['toBlock']))),
                    'eth_call' => match (substr($params[0]['data'], 0, 10)) {
                        '0x313ce567' => $this->word('6'), '0x18160ddd' => $this->word($options['supply'] ?? '1000000000'),
                        '0x70a08231' => $this->word($options['balance'] ?? '500000000'), '0x5c975abb' => $this->word('0'),
                        '0x84ef8ffc' => '0x'.str_pad(substr(MxDollarChain::TREASURY, 2), 64, '0', STR_PAD_LEFT),
                    },
                };
                $results[] = ['jsonrpc' => '2.0', 'id' => $call['id'], 'result' => $result];
            }

            return Http::response($results);
        }]);
    }

    private function log(int $block, int $transaction, string $from, string $to, string $units): array
    {
        return ['address' => config('mx-dollar.contract_address'), 'blockNumber' => '0x'.dechex($block), 'blockHash' => $this->hash($block),
            'transactionHash' => $this->hash($transaction), 'logIndex' => '0x0', 'data' => $this->word($units), 'removed' => false,
            'topics' => [MxDollarChain::TRANSFER, '0x'.str_pad(substr($from, 2), 64, '0', STR_PAD_LEFT), '0x'.str_pad(substr($to, 2), 64, '0', STR_PAD_LEFT)]];
    }

    private function hash(int $number): string
    {
        return '0x'.str_pad(dechex($number), 64, '0', STR_PAD_LEFT);
    }

    private function word(string $number): string
    {
        return '0x'.str_pad(BigInteger::of($number)->toBase(16), 64, '0', STR_PAD_LEFT);
    }
}
