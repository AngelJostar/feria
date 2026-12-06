<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use App\Services\CustomerMxDollarWallets;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FeriaMxDollarWalletTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mx-dollar.contract_address' => '0x1111111111111111111111111111111111111111', 'mx-dollar.deployment_block' => 100]);
    }

    public function test_provisioning_stores_an_encrypted_key_and_reuses_the_original_wallet(): void
    {
        Http::preventStrayRequests();
        $account = FeriaAccount::factory()->create();
        $wallets = app(CustomerMxDollarWallets::class);

        $address = $wallets->provision($account->id);
        $first = DB::table('customer_mx_dollar_wallets')->where('account_id', $account->id)->first();
        $again = $wallets->provision($account->id);

        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{40}$/D', $address);
        $this->assertSame($address, $again);
        $this->assertDatabaseCount('customer_mx_dollar_wallets', 1);
        $this->assertDatabaseHas('customer_mx_dollar_wallets', [
            'account_id' => $account->id, 'network' => 'base-sepolia', 'chain_id' => 84532,
            'address' => $address, 'encrypted_private_key' => $first->encrypted_private_key,
        ]);
        $privateKey = Crypt::decryptString($first->encrypted_private_key);
        $this->assertTrue(preg_match('/^[a-f0-9]{64}$/D', $privateKey) === 1);
        $this->assertFalse(str_contains($first->encrypted_private_key, $privateKey));
        $der = hex2bin('302e0201010420'.$privateKey.'a00706052b8104000a');
        $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
        $restoredKey = openssl_pkey_get_private($pem);
        $this->assertNotFalse($restoredKey);
        $details = openssl_pkey_get_details($restoredKey);
        $publicKey = '04'.bin2hex(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)).bin2hex(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT));
        $process = new Process([config('feria.node_binary'), resource_path('contracts/scripts/public-key-address.mjs')], base_path(), null, $publicKey, 10);
        $process->run();
        $this->assertTrue($process->isSuccessful());
        $this->assertSame($address, trim($process->getOutput()));
        Http::assertNothingSent();
    }

    public function test_provisioning_rejects_non_customer_accounts_without_creating_a_wallet(): void
    {
        $account = FeriaAccount::factory()->create(['role' => 'ADMIN']);

        try {
            app(CustomerMxDollarWallets::class)->provision($account->id);
            $this->fail('Debe rechazar cuentas que no sean cliente.');
        } catch (RuntimeException $exception) {
            $this->assertSame('La cuenta debe ser un cliente registrado de Feria.', $exception->getMessage());
        }

        $this->assertDatabaseCount('customer_mx_dollar_wallets', 0);
    }

    public function test_creation_rejects_mainnet_configuration_without_generating_a_wallet(): void
    {
        $account = FeriaAccount::factory()->create();
        config(['mx-dollar.chain_id' => 8453]);

        try {
            app(CustomerMxDollarWallets::class)->provision($account->id);
            $this->fail('Debe rechazar Mainnet.');
        } catch (RuntimeException $exception) {
            $this->assertSame('La billetera MX$ solo puede prepararse para el contrato de prueba en Base Sepolia.', $exception->getMessage());
        }

        $this->assertDatabaseCount('customer_mx_dollar_wallets', 0);
    }

    public function test_missing_wallet_stays_unknown_and_reading_does_not_create_one(): void
    {
        Http::preventStrayRequests();
        $account = $this->login();

        $this->getJson('/api/mobile/mx-dollar')->assertOk()
            ->assertJsonPath('mxDollar.linked', false)->assertJsonPath('mxDollar.amount', null)
            ->assertJsonPath('mxDollar.address', null)->assertJsonPath('mxDollar.capabilities.receive', false);

        $this->assertDatabaseCount('customer_mx_dollar_wallets', 0);
        Http::assertNothingSent();
    }

    public function test_endpoint_requires_authentication_and_rejects_an_administrator_with_403(): void
    {
        $this->getJson('/api/mobile/mx-dollar')->assertUnauthorized();
        $this->login(['role' => 'ADMIN']);

        $this->getJson('/api/mobile/mx-dollar')->assertForbidden();
    }

    public function test_mobile_overview_reports_only_the_owned_mx_dollar_balance_and_public_fields(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $account = $this->login();
        $other = FeriaAccount::factory()->create();
        $address = $this->wallet($account);
        $this->wallet($other, '0x'.str_repeat('b', 40));
        Http::fake(['https://sepolia.base.org' => Http::response($this->rpc('1dcd6500'))]);

        $response = $this->getJson('/api/mobile/overview?account_id='.$other->id)->assertOk()
            ->assertJsonPath('mxDollar', [
                'network' => 'base-sepolia', 'networkName' => 'Base Sepolia', 'asset' => 'MX$',
                'chainId' => 84532, 'contractAddress' => config('mx-dollar.contract_address'),
                'linked' => true, 'address' => $address, 'amount' => '500', 'checkedAt' => now()->toISOString(),
                'testnet' => true, 'capabilities' => ['receive' => true, 'send' => false],
            ])
            ->assertJsonMissingPath('mxDollar.encrypted_private_key')->assertJsonMissingPath('mxDollar.private_key');

        $this->assertStringNotContainsString('0x'.str_repeat('b', 40), $response->getContent());
        $this->assertDatabaseHas('customer_mx_dollar_wallets', ['account_id' => $account->id, 'amount' => '500']);
        $this->assertDatabaseHas('customer_mx_dollar_wallets', ['account_id' => $other->id, 'amount' => null]);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($address): bool {
            $calls = $request->data();

            return count($calls) === 4 && $calls[0]['method'] === 'eth_chainId'
                && $calls[1]['method'] === 'eth_getCode' && $calls[2]['method'] === 'eth_call'
                && $calls[3]['method'] === 'eth_call'
                && $calls[3]['params'][0]['to'] === config('mx-dollar.contract_address')
                && $calls[3]['params'][0]['data'] === '0x70a08231'.str_pad(substr($address, 2), 64, '0', STR_PAD_LEFT);
        });
    }

    public function test_fresh_verified_balance_is_cached_for_at_most_ten_seconds(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $account = $this->login();
        $this->wallet($account);
        Http::fake(['https://sepolia.base.org' => Http::sequence()->push($this->rpc('1dcd6500'))->push($this->rpc('1dcd6501'))]);

        $this->getJson('/api/mobile/mx-dollar')->assertOk()->assertJsonPath('mxDollar.amount', '500');
        $this->travel(5)->seconds();
        $this->getJson('/api/mobile/mx-dollar')->assertOk()->assertJsonPath('mxDollar.amount', '500');
        $this->travel(6)->seconds();
        $this->getJson('/api/mobile/mx-dollar')->assertOk()->assertJsonPath('mxDollar.amount', '500.000001');

        Http::assertSentCount(2);
    }

    public function test_rpc_failure_clears_stale_balance_without_turning_it_into_zero(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $account = $this->login();
        $address = $this->wallet($account);
        DB::table('customer_mx_dollar_wallets')->where('account_id', $account->id)->update(['amount' => '500', 'checked_at' => now()->subSeconds(11)]);
        Http::fake(['https://sepolia.base.org' => Http::failedConnection()]);

        $this->getJson('/api/mobile/mx-dollar')->assertOk()->assertJsonPath('mxDollar.amount', null)
            ->assertJsonPath('mxDollar.checkedAt', null)->assertJsonPath('mxDollar.address', $address)
            ->assertJsonPath('mxDollar.capabilities.receive', false);

        $this->assertDatabaseHas('customer_mx_dollar_wallets', ['account_id' => $account->id, 'amount' => null, 'checked_at' => null]);
    }

    public static function unverifiedResponses(): array
    {
        return [
            'Mainnet' => [0, '0x2105'],
            'wrong runtime' => [1, '0x6000'],
            'wrong decimals' => [2, '0x'.str_pad('12', 64, '0', STR_PAD_LEFT)],
            'truncated balance' => [3, '0x1'],
        ];
    }

    #[DataProvider('unverifiedResponses')]
    public function test_unverified_rpc_results_do_not_publish_a_balance(int $index, string $value): void
    {
        Http::preventStrayRequests();
        $account = $this->login();
        $this->wallet($account);
        $responses = $this->rpc('1dcd6500');
        $responses[$index]['result'] = $value;
        Http::fake(['https://sepolia.base.org' => Http::response($responses)]);

        $this->getJson('/api/mobile/mx-dollar')->assertOk()->assertJsonPath('mxDollar.amount', null)->assertJsonPath('mxDollar.checkedAt', null)->assertJsonPath('mxDollar.capabilities.receive', false);

        Http::assertSentCount(1);
    }

    public static function exactBalances(): array
    {
        return [
            'zero' => ['0', '0'],
            'one smallest unit' => ['1', '0.000001'],
            'uint256 maximum' => [str_repeat('f', 64), '115792089237316195423570985008687907853269984665640564039457584007913129.639935'],
        ];
    }

    #[DataProvider('exactBalances')]
    public function test_balances_are_converted_exactly_without_floating_point(string $hex, string $amount): void
    {
        Http::preventStrayRequests();
        $account = $this->login();
        $this->wallet($account);
        Http::fake(['https://sepolia.base.org' => Http::response($this->rpc($hex))]);

        $this->getJson('/api/mobile/mx-dollar')->assertOk()->assertJsonPath('mxDollar.amount', $amount);

        Http::assertSentCount(1);
    }

    public function test_command_requires_create_option_and_prints_only_public_wallet_data(): void
    {
        Http::preventStrayRequests();
        $account = FeriaAccount::factory()->create();
        Http::fake(['https://sepolia.base.org' => Http::response($this->rpc('0'))]);

        $this->artisan('feria:mx-dollar-wallet', ['username' => $account->username])->expectsOutputToContain('Sin preparar')->assertSuccessful();
        $this->assertDatabaseCount('customer_mx_dollar_wallets', 0);
        $this->assertSame(0, Artisan::call('feria:mx-dollar-wallet', ['username' => $account->username, '--create' => true]));

        $wallet = DB::table('customer_mx_dollar_wallets')->where('account_id', $account->id)->first();
        $output = Artisan::output();
        $this->assertStringContainsString($wallet->address, $output);
        $this->assertFalse(str_contains($output, Crypt::decryptString($wallet->encrypted_private_key)));
        $this->assertFalse(str_contains($output, $wallet->encrypted_private_key));
        Http::assertSentCount(1);
    }

    /** @param array<string, mixed> $attributes */
    private function login(array $attributes = []): FeriaAccount
    {
        $account = FeriaAccount::factory()->create($attributes);
        $this->withToken($account->createToken('mx-dollar-test')->plainTextToken);

        return $account;
    }

    private function wallet(FeriaAccount $account, string $address = '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): string
    {
        DB::table('customer_mx_dollar_wallets')->insert([
            'account_id' => $account->id, 'network' => 'base-sepolia', 'chain_id' => 84532, 'address' => $address,
            'encrypted_private_key' => Crypt::encryptString(str_repeat('1', 64)),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $address;
    }

    /** @return list<array{jsonrpc: string, id: int, result: string}> */
    private function rpc(string $balanceHex): array
    {
        $artifact = json_decode(file_get_contents(resource_path('contracts/artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json')), true, 512, JSON_THROW_ON_ERROR);

        return [
            ['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x14a34'],
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => $artifact['deployedBytecode']],
            ['jsonrpc' => '2.0', 'id' => 3, 'result' => '0x'.str_pad('6', 64, '0', STR_PAD_LEFT)],
            ['jsonrpc' => '2.0', 'id' => 4, 'result' => '0x'.str_pad($balanceHex, 64, '0', STR_PAD_LEFT)],
        ];
    }
}
