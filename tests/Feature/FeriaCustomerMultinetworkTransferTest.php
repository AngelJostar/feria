<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use App\Services\CircleCipher;
use Database\Seeders\FeriaCatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeriaCustomerMultinetworkTransferTest extends TestCase
{
    use LazilyRefreshDatabase;

    public static function networks(): array
    {
        return [
            'Base USDC' => ['base-mainnet', 'BASE', 'USDC'],
            'Ethereum USDT' => ['ethereum-mainnet', 'ETH', 'USDT'],
        ];
    }

    #[DataProvider('networks')]
    public function test_customer_can_prepare_and_submit_once_on_each_network(string $network, string $code, string $asset): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        [$account, $quote, $wallet, $token] = $this->ready($network);
        $this->withToken($account->createToken('mobile-test')->plainTextToken);
        $id = (string) Str::uuid();
        $prepare = ['action' => 'prepare', 'network' => $network, 'id' => $id, 'quoteId' => $quote];

        $this->postJson('/api/mobile/transfers', $prepare)->assertOk()
            ->assertJsonPath('transfers.0.network', $network)->assertJsonPath('transfers.0.asset', $asset);
        $this->postJson('/api/mobile/transfers', $prepare)->assertOk()->assertJsonCount(1, 'transfers');
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'network' => $code, 'asset' => $asset, 'state' => 'HELD']);

        $transaction = $this->transaction($id, $wallet, $token, $code);
        $this->circleCredentials();
        $this->mock(CircleCipher::class)->shouldReceive('encrypt')->once()->with(str_repeat('a', 64), 'test-public-key')->andReturn('test-ciphertext');
        Http::fake([
            'https://api.circle.com/v1/w3s/config/entity/publicKey' => Http::response(['data' => ['publicKey' => 'test-public-key']]),
            'https://api.circle.com/v1/w3s/developer/transactions/transfer' => Http::response(['data' => ['transaction' => $transaction]]),
        ]);
        $submit = $this->confirmation($network, $code, $id);

        $this->postJson('/api/mobile/transfers', $submit)->assertOk()->assertJsonPath('transfers.0.state', 'INITIATED');
        $this->postJson('/api/mobile/transfers', $submit)->assertOk();

        $this->assertDatabaseHas('customer_usdt_transfers', ['id' => $id, 'account_id' => $account->id, 'network' => $network, 'asset' => $asset, 'circle_id' => $transaction['id'], 'state' => 'INITIATED']);
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'state' => 'IN_FLIGHT']);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.circle.com/v1/w3s/developer/transactions/transfer'
            && $request['walletId'] === $wallet && $request['tokenId'] === $token
            && $request['destinationAddress'] === '0x'.str_repeat('b', 40)
            && $request['amounts'] === ['9'] && $request['refId'] === $id && $request['idempotencyKey'] === $id);
    }

    public function test_network_lists_and_actions_are_scoped_to_the_owner_and_selected_network(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        [$account, $baseQuote] = $this->ready('base-mainnet');
        [, $ethQuote] = $this->ready('ethereum-mainnet', $account);
        [$other, $privateQuote] = $this->ready('base-mainnet', source: 'c');
        $this->withToken($account->createToken('mobile-test')->plainTextToken);
        $baseId = (string) Str::uuid();
        $ethId = (string) Str::uuid();

        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'network' => 'base-mainnet', 'id' => $baseId, 'quoteId' => $baseQuote])->assertOk();
        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'id' => $ethId, 'quoteId' => $ethQuote])->assertOk();
        $this->getJson('/api/mobile/transfers?network=base-mainnet')->assertOk()
            ->assertJsonCount(1, 'transfers')->assertJsonPath('transfers.0.id', $baseId)
            ->assertJsonCount(1, 'quotes')->assertJsonPath('quotes.0.id', $baseQuote);
        $this->getJson('/api/mobile/transfers')->assertOk()->assertJsonCount(1, 'transfers')->assertJsonPath('transfers.0.id', $ethId);
        $this->postJson('/api/mobile/quotes', ['id' => $baseQuote, 'network' => 'base-mainnet', 'destination' => '0x'.str_repeat('b', 40), 'amount' => '9'])
            ->assertOk()->assertJsonCount(1, 'transfers')->assertJsonPath('transfers.0.id', $baseId)
            ->assertJsonCount(1, 'quotes')->assertJsonPath('quotes.0.id', $baseQuote);
        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'network' => 'base-mainnet', 'id' => (string) Str::uuid(), 'quoteId' => $privateQuote])->assertConflict();
        $this->postJson('/api/mobile/transfers', ['action' => 'refresh', 'network' => 'ethereum-mainnet', 'id' => $baseId])->assertNotFound();
        $this->postJson('/api/mobile/transfers', ['action' => 'discard', 'network' => 'ethereum-mainnet', 'id' => $baseId])->assertConflict();

        $this->withToken($other->createToken('mobile-test')->plainTextToken);
        auth()->forgetGuards();
        $this->getJson('/api/mobile/transfers?network=base-mainnet')->assertOk()->assertJsonCount(0, 'transfers');
        $this->postJson('/api/mobile/transfers', $this->confirmation('base-mainnet', 'BASE', $baseId))->assertNotFound();
        $this->postJson('/api/mobile/transfers', ['action' => 'refresh', 'network' => 'base-mainnet', 'id' => $baseId])->assertNotFound();
        $this->assertDatabaseHas('customer_usdt_transfers', ['id' => $baseId, 'state' => 'DRAFT']);
        Http::assertNothingSent();
    }

    #[DataProvider('networks')]
    public function test_second_quote_cannot_reserve_the_same_network_twice(string $network, string $code, string $asset): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        [$account, $quote] = $this->ready($network);
        $this->withToken($account->createToken('mobile-test')->plainTextToken);
        $id = (string) Str::uuid();
        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'network' => $network, 'id' => $id, 'quoteId' => $quote])->assertOk();
        $secondQuote = (string) Str::uuid();
        $copy = (array) DB::table('feria_fee_quotes')->where('id', $quote)->first();
        $copy['id'] = $secondQuote;
        DB::table('feria_fee_quotes')->insert($copy);

        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'network' => $network, 'id' => (string) Str::uuid(), 'quoteId' => $secondQuote])
            ->assertConflict()->assertJsonPath('message', 'Ya existe un envío pendiente en esta red.');

        $this->assertDatabaseCount('customer_usdt_transfers', 1);
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'network' => $code, 'asset' => $asset, 'state' => 'HELD']);
        Http::assertNothingSent();
    }

    #[DataProvider('networks')]
    public function test_balance_changes_after_quote_or_prepare_cannot_spend_the_minimum_reserve(string $network, string $code, string $asset): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        [$account, $quote] = $this->ready($network);
        $this->withToken($account->createToken('mobile-test')->plainTextToken);
        $id = (string) Str::uuid();
        $prepare = ['action' => 'prepare', 'network' => $network, 'id' => $id, 'quoteId' => $quote];
        DB::table('customer_wallet_balances')->where('account_id', $account->id)->update(['amount' => '9.999999']);

        $this->postJson('/api/mobile/transfers', $prepare)->assertConflict()
            ->assertJsonPath('message', 'El saldo disponible debe conservar al menos 1 '.$asset.' después del envío.');
        $this->assertDatabaseCount('customer_transfer_reservations', 0);

        DB::table('customer_wallet_balances')->where('account_id', $account->id)->update(['amount' => '10']);
        $this->postJson('/api/mobile/transfers', $prepare)->assertOk();
        DB::table('customer_wallet_balances')->where('account_id', $account->id)->update(['amount' => '9.999999']);

        $this->postJson('/api/mobile/transfers', $this->confirmation($network, $code, $id))->assertConflict();
        $this->assertDatabaseHas('customer_usdt_transfers', ['id' => $id, 'state' => 'DRAFT', 'submitted_at' => null]);
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'state' => 'HELD']);
        Http::assertNothingSent();
    }

    #[DataProvider('networks')]
    public function test_submission_rejects_wrong_confirmation_network_and_changed_token(string $network, string $code, string $asset): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        [$account, $quote] = $this->ready($network);
        $this->withToken($account->createToken('mobile-test')->plainTextToken);
        $id = (string) Str::uuid();
        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'network' => $network, 'id' => $id, 'quoteId' => $quote])->assertOk();

        $this->postJson('/api/mobile/transfers', $this->confirmation($network, $code === 'BASE' ? 'ETH' : 'BASE', $id))
            ->assertUnprocessable()->assertJsonPath('message', 'Confirma la red, el destino y el importe exactos.');
        DB::table('customer_wallet_balances')->where('account_id', $account->id)->update(['token_id' => (string) Str::uuid()]);
        $this->postJson('/api/mobile/transfers', $this->confirmation($network, $code, $id))
            ->assertConflict()->assertJsonPath('message', 'El activo cambió desde la cotización.');

        $this->assertDatabaseHas('customer_usdt_transfers', ['id' => $id, 'asset' => $asset, 'state' => 'DRAFT', 'submitted_at' => null]);
        Http::assertNothingSent();
    }

    #[DataProvider('networks')]
    public function test_failed_response_is_reconciled_on_its_network_without_sending_again(string $network, string $code, string $asset): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        [$account, $quote, $wallet, $token] = $this->ready($network);
        $this->withToken($account->createToken('mobile-test')->plainTextToken);
        $id = (string) Str::uuid();
        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'network' => $network, 'id' => $id, 'quoteId' => $quote])->assertOk();
        $transaction = $this->transaction($id, $wallet, $token, $code);
        $transaction['state'] = 'COMPLETE';
        $this->circleCredentials();
        $this->mock(CircleCipher::class)->shouldReceive('encrypt')->once()->andReturn('test-ciphertext');
        Http::fake([
            'https://api.circle.com/v1/w3s/config/entity/publicKey' => Http::response(['data' => ['publicKey' => 'test-public-key']]),
            'https://api.circle.com/v1/w3s/developer/transactions/transfer' => Http::response([], 503),
            'https://api.circle.com/v1/w3s/transactions?*' => Http::response(['data' => ['transactions' => [$transaction]]]),
        ]);

        $this->postJson('/api/mobile/transfers', $this->confirmation($network, $code, $id))->assertStatus(502);
        $this->postJson('/api/mobile/transfers', $this->confirmation($network, $code, $id))->assertConflict();
        $this->postJson('/api/mobile/transfers', ['action' => 'refresh', 'network' => $network, 'id' => $id])->assertOk()
            ->assertJsonPath('transfers.0.state', 'COMPLETE');

        $this->assertDatabaseHas('customer_usdt_transfers', ['id' => $id, 'network' => $network, 'asset' => $asset, 'circle_id' => $transaction['id'], 'state' => 'COMPLETE']);
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'state' => 'SETTLED']);
        $this->assertDatabaseMissing('customer_wallet_balances', ['account_id' => $account->id, 'network' => $network]);
        $nextQuote = (string) Str::uuid();
        $copy = (array) DB::table('feria_fee_quotes')->where('id', $quote)->first();
        $copy['id'] = $nextQuote;
        DB::table('feria_fee_quotes')->insert($copy);
        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'network' => $network, 'id' => (string) Str::uuid(), 'quoteId' => $nextQuote])->assertConflict()
            ->assertJsonPath('message', 'Actualiza saldo y cotización antes de continuar.');
        Http::assertSentCount(3);
        Http::assertSent(function (Request $request) use ($code, $id, $wallet): bool {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return $request->method() === 'GET' && ($query['blockchain'] ?? null) === $code
                && ($query['walletIds'] ?? null) === $wallet && ($query['refId'] ?? null) === $id
                && ($query['txType'] ?? null) === 'OUTBOUND';
        });
    }

    public function test_base_transfer_rejects_provider_transaction_from_ethereum(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        [$account, $quote, $wallet, $token] = $this->ready('base-mainnet');
        $this->withToken($account->createToken('mobile-test')->plainTextToken);
        $id = (string) Str::uuid();
        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'network' => 'base-mainnet', 'id' => $id, 'quoteId' => $quote])->assertOk();
        $this->circleCredentials();
        $this->mock(CircleCipher::class)->shouldReceive('encrypt')->once()->andReturn('test-ciphertext');
        Http::fake([
            'https://api.circle.com/v1/w3s/config/entity/publicKey' => Http::response(['data' => ['publicKey' => 'test-public-key']]),
            'https://api.circle.com/v1/w3s/developer/transactions/transfer' => Http::response(['data' => ['transaction' => $this->transaction($id, $wallet, $token, 'ETH')]]),
        ]);

        $this->postJson('/api/mobile/transfers', $this->confirmation('base-mainnet', 'BASE', $id))
            ->assertStatus(502)->assertJsonPath('message', 'Circle devolvió una operación distinta.');

        $this->assertDatabaseHas('customer_usdt_transfers', ['id' => $id, 'state' => 'SUBMITTING', 'circle_id' => null]);
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'state' => 'IN_FLIGHT']);
        Http::assertSentCount(2);
    }

    public function test_base_draft_discard_releases_only_its_reservation(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        [$account, $quote] = $this->ready('base-mainnet');
        $this->withToken($account->createToken('mobile-test')->plainTextToken);
        $id = (string) Str::uuid();
        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'network' => 'base-mainnet', 'id' => $id, 'quoteId' => $quote])->assertOk();

        $this->postJson('/api/mobile/transfers', ['action' => 'discard', 'network' => 'base-mainnet', 'id' => $id])
            ->assertOk()->assertJsonPath('transfers.0.state', 'DISCARDED');

        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'network' => 'BASE', 'state' => 'RELEASED']);
        Http::assertNothingSent();
    }

    #[DataProvider('networks')]
    public function test_pausing_an_asset_blocks_prepare_and_submit_without_releasing_the_draft(string $network, string $code, string $asset): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        [$account, $quote] = $this->ready($network);
        $this->withToken($account->createToken('mobile-test')->plainTextToken);
        $id = (string) Str::uuid();
        $prepare = ['action' => 'prepare', 'network' => $network, 'id' => $id, 'quoteId' => $quote];
        $pair = strtolower($asset).'-'.$network;
        DB::table('feria_asset_networks')->where('id', $pair)->update(['state' => 'paused']);

        $this->postJson('/api/mobile/transfers', $prepare)->assertConflict()->assertJsonPath('message', 'Los envíos de este activo en esta red están pausados.');
        $this->assertDatabaseCount('customer_transfer_reservations', 0);
        DB::table('feria_asset_networks')->where('id', $pair)->update(['state' => 'enabled']);
        $this->postJson('/api/mobile/transfers', $prepare)->assertOk();
        DB::table('feria_asset_networks')->where('id', $pair)->update(['state' => 'paused']);

        $this->postJson('/api/mobile/transfers', $this->confirmation($network, $code, $id))->assertConflict()
            ->assertJsonPath('message', 'Los envíos de este activo en esta red están pausados.');
        $this->assertDatabaseHas('customer_usdt_transfers', ['id' => $id, 'state' => 'DRAFT', 'submitted_at' => null]);
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'state' => 'HELD']);
        Http::assertNothingSent();
    }

    #[DataProvider('networks')]
    public function test_stale_balance_and_expired_quote_block_submission_then_draft_reservation_expires(string $network, string $code, string $asset): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        [$account, $quote] = $this->ready($network);
        $this->withToken($account->createToken('mobile-test')->plainTextToken);
        $id = (string) Str::uuid();
        $prepare = ['action' => 'prepare', 'network' => $network, 'id' => $id, 'quoteId' => $quote];
        DB::table('customer_wallet_balances')->where('account_id', $account->id)->update(['checked_at' => now()->subMinutes(15)]);
        $this->postJson('/api/mobile/transfers', $prepare)->assertConflict()->assertJsonPath('message', 'Actualiza saldo y cotización antes de continuar.');
        DB::table('customer_wallet_balances')->where('account_id', $account->id)->update(['checked_at' => now()]);
        $this->postJson('/api/mobile/transfers', $prepare)->assertOk();
        DB::table('customer_wallet_balances')->where('account_id', $account->id)->update(['checked_at' => now()->subMinutes(15)]);
        $this->postJson('/api/mobile/transfers', $this->confirmation($network, $code, $id))->assertConflict()->assertJsonPath('message', 'Actualiza saldo y cotización antes de continuar.');
        DB::table('customer_wallet_balances')->where('account_id', $account->id)->update(['checked_at' => now()]);
        $this->travel(2)->minutes();

        $this->postJson('/api/mobile/transfers', $this->confirmation($network, $code, $id))->assertConflict()
            ->assertJsonPath('message', 'La cotización venció. Descarta el borrador y solicita una nueva cotización.');
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'asset' => $asset, 'state' => 'HELD']);
        $this->travel(3)->minutes();
        $this->getJson('/api/mobile/transfers?network='.$network)->assertOk()->assertJsonPath('transfers.0.state', 'DISCARDED');
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'asset' => $asset, 'state' => 'RELEASED']);
        Http::assertNothingSent();
    }

    /** @return array{FeriaAccount, string, string, string} */
    private function ready(string $network, ?FeriaAccount $account = null, string $source = 'a'): array
    {
        $this->seed(FeriaCatalogSeeder::class);
        DB::table('feria_asset_networks')->where('id', $network === 'base-mainnet' ? 'usdc-base-mainnet' : 'usdt-ethereum-mainnet')->update(['state' => 'enabled']);
        $account ??= FeriaAccount::factory()->create();
        $wallet = (string) Str::uuid();
        $quote = (string) Str::uuid();
        $token = (string) Str::uuid();
        $table = $network === 'base-mainnet' ? 'customer_mainnet_accounts' : 'customer_usdt_accounts';
        DB::table($table)->insert(['account_id' => $account->id, 'wallet_id' => $wallet, 'address' => '0x'.str_repeat($source, 40), 'wallet_set_id' => (string) Str::uuid(), 'ref_id' => $account->id.'-'.$network, 'created_at' => now()]);
        DB::table('customer_wallet_balances')->insert(['account_id' => $account->id, 'network' => $network, 'wallet_id' => $wallet, 'token_id' => $token, 'amount' => '10', 'eth_amount' => '0.01', 'checked_at' => now()]);
        DB::table('feria_fee_quotes')->insert(['id' => $quote, 'account_id' => $account->id, 'network' => $network, 'wallet_id' => $wallet, 'destination' => '0x'.str_repeat('b', 40), 'amount' => '9', 'network_fee_eth' => '0.001', 'buffered_fee_eth' => '0.001', 'state' => 'READY', 'automatic_advances' => false, 'observed_at' => now(), 'expires_at' => now()->addMinutes(2), 'evidence_json' => '{}']);

        return [$account, $quote, $wallet, $token];
    }

    /** @return array{action: string, network: string, id: string, confirmedMainnet: bool, confirmNetwork: string, confirmDestination: string, confirmAmount: string} */
    private function confirmation(string $network, string $code, string $id): array
    {
        return ['action' => 'submit', 'network' => $network, 'id' => $id, 'confirmedMainnet' => true, 'confirmNetwork' => $code, 'confirmDestination' => '0x'.str_repeat('b', 40), 'confirmAmount' => '9'];
    }

    /** @return array{id: string, walletId: string, blockchain: string, operation: string, transactionType: string, sourceAddress: string, destinationAddress: string, tokenId: string, refId: string, amounts: list<string>, state: string} */
    private function transaction(string $id, string $wallet, string $token, string $code): array
    {
        return ['id' => (string) Str::uuid(), 'walletId' => $wallet, 'blockchain' => $code, 'operation' => 'TRANSFER', 'transactionType' => 'OUTBOUND', 'sourceAddress' => '0x'.str_repeat('a', 40), 'destinationAddress' => '0x'.str_repeat('b', 40), 'tokenId' => $token, 'refId' => $id, 'amounts' => ['9'], 'state' => 'INITIATED'];
    }

    private function circleCredentials(): void
    {
        DB::table('circle_mainnet_config')->insert(['id' => 'mainnet', 'encrypted' => Crypt::encryptString(json_encode(['apiKey' => 'LIVE_API_KEY:test', 'entitySecret' => str_repeat('a', 64)], JSON_THROW_ON_ERROR)), 'created_at' => now(), 'verified_at' => now()]);
    }
}
