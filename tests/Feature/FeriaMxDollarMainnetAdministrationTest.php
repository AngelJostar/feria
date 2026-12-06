<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use App\Services\CustomerMxDollarWallets;
use App\Services\MxDollarChain;
use Brick\Math\BigInteger;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class FeriaMxDollarMainnetAdministrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const CONTRACT = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mx-dollar.chain_id' => 8453, 'mx-dollar.network' => 'base-mainnet',
            'mx-dollar.network_name' => 'Base Mainnet', 'mx-dollar.rpc_url' => 'https://mainnet.base.org',
            'mx-dollar.explorer_url' => 'https://basescan.org', 'mx-dollar.testnet' => false,
            'mx-dollar.contract_address' => self::CONTRACT, 'mx-dollar.deployment_block' => 100]);
    }

    public function test_admin_sees_mainnet_balances_and_artifact_even_when_the_address_matches_legacy_sepolia(): void
    {
        $this->admin();
        $this->fakeChain();

        $this->getJson('/api/admin/mx-dollar')->assertOk()->assertJsonPath('network.chainId', 8453)
            ->assertJsonPath('network.testnet', false)->assertJsonPath('chain.supply', '1000')
            ->assertJsonPath('chain.treasuryBalance', '1000')->assertJsonPath('chain.circulating', '0');
        $this->getJson('/api/admin/mx-dollar/artifact')->assertOk()->assertJsonPath('contractName', 'MXDollar')
            ->assertJsonPath('sourceName', 'src/MXDollar.sol');
        $this->get('/administracion/mx-dollar')->assertOk()->assertViewHas('mxDollarConfig', fn (array $config): bool => $config['chainId'] === 8453
            && $config['rpcUrl'] === 'https://mainnet.base.org' && $config['networkLabel'] === 'Base Mainnet'
            && $config['explorerUrl'] === 'https://basescan.org' && $config['testnet'] === false);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://mainnet.base.org'
            && $request->data()[0]['method'] === 'eth_getCode' && $request->data()[0]['params'][1] === '0x2ee0');
    }

    public function test_mainnet_index_is_independent_from_sepolia_and_duplicate_sync_does_not_duplicate_mints(): void
    {
        $this->admin();
        DB::table('mx_dollar_index_state')->where('id', 1)->update(['contract_address' => self::CONTRACT, 'next_block' => 70000, 'issued_units' => '999000000']);
        DB::table('mx_dollar_chain_events')->insert($this->eventRow('999000000'));
        $this->fakeChain();

        $this->postJson('/api/admin/mx-dollar/sync')->assertOk()->assertJsonPath('indexing.complete', true)
            ->assertJsonPath('indexing.issued', '1000')->assertJsonPath('indexing.burned', '0')
            ->assertJsonPath('history.0.amount', '1000')->assertJsonPath('history.0.explorerUrl', 'https://basescan.org/tx/'.$this->hash(42));
        $this->postJson('/api/admin/mx-dollar/sync')->assertOk()->assertJsonPath('indexing.issued', '1000');

        $this->assertDatabaseCount('mx_dollar_mainnet_chain_events', 1);
        $this->assertDatabaseHas('mx_dollar_mainnet_index_state', ['next_block' => 12001, 'issued_units' => '1000000000']);
        $this->assertDatabaseHas('mx_dollar_index_state', ['next_block' => 70000, 'issued_units' => '999000000']);
        $this->assertDatabaseHas('mx_dollar_chain_events', ['amount_units' => '999000000']);
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://mainnet.base.org'
            && array_filter($request->data(), fn (array $call): bool => $call['method'] === 'eth_getLogs') !== []);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://base-rpc.publicnode.com');
    }

    public static function badResponses(): array
    {
        return [['wrongChain'], ['wrongHistoryChain'], ['fork'], ['wrongRuntime'], ['removed'], ['logsFailed']];
    }

    #[DataProvider('badResponses')]
    public function test_failed_verification_never_advances_mainnet_history_or_reports_zero_as_a_known_balance(string $failure): void
    {
        $this->admin();
        $this->fakeChain($failure);

        $response = $this->postJson('/api/admin/mx-dollar/sync')->assertOk()->assertJsonPath('indexing.complete', false)
            ->assertJsonPath('indexing.issued', null)->assertJsonPath('history', []);
        if (in_array($failure, ['wrongChain', 'wrongRuntime'], true)) {
            $response->assertJsonPath('chain.available', false)->assertJsonPath('chain.supply', null);
        }

        $this->assertDatabaseHas('mx_dollar_mainnet_index_state', ['next_block' => null, 'issued_units' => '0']);
        $this->assertDatabaseCount('mx_dollar_mainnet_chain_events', 0);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://mainnet.base.org');
    }

    public function test_mainnet_cannot_reuse_a_customer_test_balance_or_create_a_real_custodial_wallet(): void
    {
        $customer = FeriaAccount::factory()->create();
        DB::table('customer_mx_dollar_wallets')->insert(['account_id' => $customer->id, 'network' => 'base-sepolia', 'chain_id' => 84532,
            'address' => '0x'.str_repeat('a', 40), 'encrypted_private_key' => 'test-only', 'amount' => '500',
            'balance_contract_address' => self::CONTRACT, 'checked_at' => now()]);
        Http::preventStrayRequests();

        $snapshot = app(CustomerMxDollarWallets::class)->snapshot($customer->id, true);

        $this->assertSame(8453, $snapshot['chainId']);
        $this->assertFalse($snapshot['testnet']);
        $this->assertNull($snapshot['address']);
        $this->assertNull($snapshot['amount']);
        $this->assertSame(['receive' => false, 'send' => false], $snapshot['capabilities']);
        Http::assertNothingSent();
        $this->assertDatabaseHas('customer_mx_dollar_wallets', ['network' => 'base-sepolia', 'amount' => '500']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('solo puede prepararse para el contrato de prueba');
        app(CustomerMxDollarWallets::class)->provision($customer->id);
    }

    public function test_invalid_network_configuration_cannot_send_rpc_requests(): void
    {
        config(['mx-dollar.chain_id' => 1]);
        Http::preventStrayRequests();

        $snapshot = app(MxDollarChain::class)->snapshot();

        $this->assertFalse($snapshot['available']);
        $this->assertNull($snapshot['supply']);
        Http::assertNothingSent();
    }

    private function admin(): void
    {
        $this->actingAs(FeriaAccount::factory()->create(['role' => 'ADMIN']))->withSession(['account_version' => 1]);
    }

    private function fakeChain(?string $failure = null): void
    {
        Http::preventStrayRequests();
        $runtime = json_decode(file_get_contents(resource_path('contracts/artifacts/src/MXDollar.sol/MXDollar.json')), true)['deployedBytecode'];
        $respond = function (Request $request) use ($failure, $runtime) {
            $history = $request->url() === 'https://base-rpc.publicnode.com';
            if ($history && $failure === 'logsFailed') {
                return Http::response([], 503);
            }
            $results = [];
            foreach ($request->data() as $call) {
                $params = $call['params'];
                $result = match ($call['method']) {
                    'eth_chainId' => ($failure === 'wrongChain' || ($history && $failure === 'wrongHistoryChain')) ? '0x14a34' : '0x2105',
                    'eth_blockNumber' => '0x2eec',
                    'eth_getCode' => $failure === 'wrongRuntime' ? '0x6000' : $runtime,
                    'eth_getBlockByNumber' => ['number' => $params[0], 'hash' => $history && $failure === 'fork' ? $this->hash(1) : $this->hash(hexdec($params[0]))],
                    'eth_getLogs' => hexdec($params[0]['fromBlock']) <= 7500 && hexdec($params[0]['toBlock']) >= 7500 ? [$this->log($failure === 'removed')] : [],
                    'eth_call' => match (substr($params[0]['data'], 0, 10)) {
                        '0x313ce567' => $this->word('6'), '0x18160ddd', '0x70a08231' => $this->word('1000000000'),
                        '0x5c975abb' => $this->word('0'),
                        '0x84ef8ffc' => '0x'.str_pad(substr(MxDollarChain::TREASURY, 2), 64, '0', STR_PAD_LEFT),
                    },
                };
                $results[] = ['jsonrpc' => '2.0', 'id' => $call['id'], 'result' => $result];
            }

            return Http::response($results);
        };
        Http::fake(['https://mainnet.base.org' => $respond, 'https://base-rpc.publicnode.com' => $respond]);
    }

    private function log(bool $removed): array
    {
        return ['address' => self::CONTRACT, 'blockNumber' => '0x1d4c', 'blockHash' => $this->hash(7500),
            'transactionHash' => $this->hash(42), 'logIndex' => '0x0', 'data' => $this->word('1000000000'), 'removed' => $removed,
            'topics' => [MxDollarChain::TRANSFER, '0x'.str_repeat('0', 64), '0x'.str_pad(substr(MxDollarChain::TREASURY, 2), 64, '0', STR_PAD_LEFT)]];
    }

    private function eventRow(string $amount): array
    {
        return ['transaction_hash' => $this->hash(42), 'log_index' => 0, 'block_number' => 7500,
            'block_hash' => $this->hash(7500), 'type' => 'mint', 'from_address' => MxDollarChain::ZERO,
            'to_address' => MxDollarChain::TREASURY, 'amount_units' => $amount, 'indexed_at' => now()];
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
