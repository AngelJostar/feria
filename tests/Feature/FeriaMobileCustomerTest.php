<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use App\Services\CustomerUsdtTransfers;
use Database\Seeders\FeriaCatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeriaMobileCustomerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public static function privateEndpoints(): array
    {
        return array_map(fn (string $path): array => [$path], [
            'overview', 'wallet', 'movements', 'transfers', 'merchant', 'alerts', 'testnet',
        ]);
    }

    #[DataProvider('privateEndpoints')]
    public function test_private_customer_endpoints_return_401_without_a_token(string $path): void
    {
        $this->getJson('/api/mobile/'.$path)->assertUnauthorized();
    }

    public function test_overview_maps_owned_wallets_and_history_without_external_requests(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $account = $this->login();
        $other = FeriaAccount::factory()->create();
        $wallet = $this->wallet($account, 'mainnet');
        $this->wallet($other, 'mainnet');
        DB::table('customer_wallet_balances')->insert([
            'account_id' => $account->id, 'network' => 'base-mainnet', 'wallet_id' => $wallet['wallet_id'],
            'amount' => '12.50', 'eth_amount' => '0.01', 'checked_at' => now(),
        ]);
        $ownReference = $this->movement($account, 'mainnet');
        $this->movement($other, 'mainnet');

        $this->getJson('/api/mobile/overview')->assertOk()
            ->assertJsonPath('account.username', $account->username)
            ->assertJsonMissingPath('account.password')
            ->assertJsonPath('wallets.0.address', $wallet['address'])
            ->assertJsonPath('wallets.0.amount', '12.50')
            ->assertJsonPath('wallets.1.linked', false)
            ->assertJsonCount(1, 'recent')
            ->assertJsonPath('recent.0.circle_id', $ownReference)
            ->assertJsonPath('recent.0.network', 'base-mainnet');
        Http::assertNothingSent();
    }

    public function test_movements_merge_both_networks_and_hide_other_accounts_with_404(): void
    {
        $this->freezeTime();
        $account = $this->login();
        $other = FeriaAccount::factory()->create();
        $this->wallet($account, 'mainnet');
        $this->wallet($account, 'usdt');
        $this->wallet($other, 'mainnet');
        $baseReference = $this->movement($account, 'mainnet');
        $this->travel(1)->minutes();
        $ethReference = $this->movement($account, 'usdt');
        $privateReference = $this->movement($other, 'mainnet');

        $this->getJson('/api/mobile/movements')->assertOk()->assertJsonCount(2, 'movements')
            ->assertJsonPath('movements.0.circle_id', $ethReference)
            ->assertJsonPath('movements.0.network', 'ethereum-mainnet')
            ->assertJsonPath('movements.1.circle_id', $baseReference);
        $this->getJson('/api/mobile/movements/'.$ethReference)->assertOk()
            ->assertJsonPath('movement.network', 'ethereum-mainnet');
        $this->getJson('/api/mobile/movements/'.$privateReference)->assertNotFound();
    }

    public function test_mobile_transfers_reuse_owned_drafts_and_preserve_confirmation(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $account = $this->login();
        $quote = $this->readyQuote($account);
        $payload = ['action' => 'prepare', 'id' => $quote, 'quoteId' => $quote];

        $this->postJson('/api/mobile/transfers', $payload)->assertOk()
            ->assertJsonPath('transfers.0.state', 'DRAFT')->assertJsonPath('transfers.0.id', $quote);
        $this->postJson('/api/mobile/transfers', $payload)->assertOk()->assertJsonCount(1, 'transfers');
        $this->postJson('/api/mobile/transfers', ['action' => 'submit', 'id' => $quote])
            ->assertUnprocessable()->assertJsonValidationErrors(['confirmedMainnet', 'confirmNetwork', 'confirmDestination', 'confirmAmount']);
        $this->assertDatabaseHas('customer_usdt_transfers', ['id' => $quote, 'state' => 'DRAFT']);
        $this->postJson('/api/mobile/transfers', ['action' => 'discard', 'id' => $quote])->assertOk()
            ->assertJsonPath('transfers.0.state', 'DISCARDED');
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $quote, 'state' => 'RELEASED']);
        Http::assertNothingSent();
    }

    public function test_another_accounts_quote_is_not_exposed_or_prepared(): void
    {
        $this->freezeTime();
        $other = FeriaAccount::factory()->create();
        $quote = $this->readyQuote($other);
        $this->login();

        $this->getJson('/api/mobile/transfers')->assertOk()->assertJsonCount(0, 'quotes')->assertJsonCount(0, 'transfers');
        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'id' => $quote, 'quoteId' => $quote])->assertConflict();
        $this->postJson('/api/mobile/quotes', [
            'id' => $quote, 'network' => 'ethereum-mainnet', 'destination' => '0x'.str_repeat('b', 40), 'amount' => '1',
        ])->assertConflict()->assertJsonPath('message', 'La referencia corresponde a otra cotización.');
        $this->assertDatabaseCount('customer_usdt_transfers', 0);
    }

    public function test_quote_retries_reuse_a_concurrent_result_without_sending_funds(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $account = $this->login();
        $this->seed(FeriaCatalogSeeder::class);
        DB::table('feria_asset_networks')->where('id', 'usdt-ethereum-mainnet')->update(['state' => 'enabled']);
        $wallet = $this->wallet($account, 'usdt');
        DB::table('customer_wallet_balances')->insert([
            'account_id' => $account->id, 'network' => 'ethereum-mainnet', 'wallet_id' => $wallet['wallet_id'],
            'token_id' => (string) Str::uuid(), 'amount' => '10', 'eth_amount' => '0.01', 'checked_at' => now(),
        ]);
        DB::table('circle_mainnet_config')->insert([
            'id' => 'mainnet', 'encrypted' => Crypt::encryptString(json_encode(['apiKey' => 'LIVE_API_KEY:test', 'entitySecret' => str_repeat('a', 64)], JSON_THROW_ON_ERROR)),
            'created_at' => now(), 'verified_at' => now(),
        ]);
        $quote = (string) Str::uuid();
        Http::fake([
            'https://api.circle.com/v1/w3s/wallets/'.$wallet['wallet_id'] => Http::response(['data' => ['wallet' => [
                'id' => $wallet['wallet_id'], 'address' => $wallet['address'], 'blockchain' => 'ETH', 'state' => 'LIVE',
                'custodyType' => 'DEVELOPER', 'accountType' => 'EOA', 'walletSetId' => $wallet['wallet_set_id'], 'refId' => $wallet['ref_id'],
            ]]]),
            'https://api.circle.com/v1/w3s/transactions/validateAddress' => Http::response(['data' => ['isValid' => true]]),
            'https://api.circle.com/v1/w3s/transactions/transfer/estimateFee' => function () use ($account, $wallet, $quote) {
                DB::table('feria_fee_quotes')->insert([
                    'id' => $quote, 'account_id' => $account->id, 'network' => 'ethereum-mainnet', 'wallet_id' => $wallet['wallet_id'],
                    'destination' => '0x'.str_repeat('b', 40), 'amount' => '1', 'network_fee_eth' => '0.00015', 'buffered_fee_eth' => '0.00015',
                    'state' => 'READY', 'automatic_advances' => false, 'observed_at' => now(), 'expires_at' => now()->addMinutes(2), 'evidence_json' => '{}',
                ]);

                return Http::response(['data' => ['medium' => ['networkFee' => '0.00012']]]);
            },
        ]);

        $this->postJson('/api/mobile/quotes', [
            'id' => $quote, 'network' => 'ethereum-mainnet', 'destination' => '0x'.str_repeat('b', 40), 'amount' => '1',
        ])->assertOk()->assertJsonPath('quotes.0.id', $quote)->assertJsonPath('quotes.0.state', 'READY')->assertJsonCount(0, 'transfers');
        $this->postJson('/api/mobile/quotes', [
            'id' => $quote, 'network' => 'ethereum-mainnet', 'destination' => '0x'.str_repeat('b', 40), 'amount' => '1.00',
        ])->assertOk()->assertJsonCount(1, 'quotes')->assertJsonPath('quotes.0.id', $quote);
        $this->postJson('/api/mobile/quotes', [
            'id' => $quote, 'network' => 'ethereum-mainnet', 'destination' => '0x'.str_repeat('b', 40), 'amount' => '2',
        ])->assertConflict()->assertJsonPath('message', 'La referencia corresponde a otra cotización.');
        $this->assertDatabaseHas('feria_fee_quotes', ['id' => $quote, 'account_id' => $account->id]);
        $this->assertDatabaseHas('feria_fee_quotes', ['id' => $quote, 'network_fee_eth' => '0.00015']);
        $this->assertDatabaseCount('feria_fee_quotes', 1);
        $this->assertDatabaseCount('customer_usdt_transfers', 0);
        Http::assertSentCount(3);
    }

    public function test_mobile_wallet_uses_existing_validation_and_owned_data(): void
    {
        Http::preventStrayRequests();
        $this->login();

        $this->getJson('/api/mobile/wallet')->assertOk()->assertJsonPath('linked', false);
        $this->getJson('/api/mobile/wallet?network=unknown')->assertUnprocessable()->assertJsonValidationErrors('network');
        $this->postJson('/api/mobile/wallet', ['action' => 'provision', 'network' => 'base-mainnet'])
            ->assertUnprocessable()->assertJsonValidationErrors('confirmedMainnet');
        Http::assertNothingSent();
    }

    public function test_alerts_report_only_the_current_accounts_pending_operations(): void
    {
        $this->freezeTime();
        $account = $this->login();
        $quote = $this->readyQuote($account);
        $this->wallet($account, 'mainnet');
        $other = FeriaAccount::factory()->create();
        $otherQuote = $this->readyQuote($other);
        app(CustomerUsdtTransfers::class)->prepare($other->id, ['id' => $otherQuote, 'quoteId' => $otherQuote]);

        $this->getJson('/api/mobile/alerts')->assertOk()->assertJsonCount(0, 'alerts');
        $this->postJson('/api/mobile/transfers', ['action' => 'prepare', 'id' => $quote, 'quoteId' => $quote])->assertOk();
        $this->getJson('/api/mobile/alerts')->assertOk()->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.id', 'pending-transfers');
    }

    public function test_missing_configuration_keeps_wallets_unavailable_without_asking_the_customer_to_activate(): void
    {
        Http::preventStrayRequests();
        $this->login();

        foreach (['base-mainnet', 'ethereum-mainnet'] as $network) {
            $this->getJson('/api/mobile/wallet?network='.$network)->assertOk()
                ->assertJsonPath('onboarding', 'unavailable')
                ->assertJsonPath('linked', false)
                ->assertJsonPath('wallet', null)
                ->assertJsonPath('capabilities', ['receive' => false, 'send' => false]);
        }
        $this->getJson('/api/mobile/overview')->assertOk()
            ->assertJsonPath('wallets.0.onboarding', 'unavailable')
            ->assertJsonPath('wallets.1.capabilities.send', false);
        Http::assertNothingSent();
    }

    public function test_configured_wallet_is_prepared_automatically_before_an_address_is_available(): void
    {
        Http::preventStrayRequests();
        $this->login();
        $this->configureCircle();

        $this->getJson('/api/mobile/wallet?network=base-mainnet')->assertOk()
            ->assertJsonPath('onboarding', 'pending')
            ->assertJsonPath('onboardingMessage', 'Estamos preparando tu billetera automáticamente. No necesitas activarla.')
            ->assertJsonPath('wallet', null)
            ->assertJsonPath('capabilities', ['receive' => false, 'send' => false]);
        Http::assertNothingSent();
    }

    public function test_owned_wallet_can_receive_and_enabled_network_can_send(): void
    {
        Http::preventStrayRequests();
        $account = $this->login();
        $this->configureCircle();
        $this->seed(FeriaCatalogSeeder::class);
        $wallet = $this->wallet($account, 'mainnet');
        DB::table('feria_asset_networks')->where('id', 'usdc-base-mainnet')->update(['state' => 'enabled']);

        $this->getJson('/api/mobile/wallet?network=base-mainnet')->assertOk()
            ->assertJsonPath('onboarding', 'ready')
            ->assertJsonPath('onboardingMessage', null)
            ->assertJsonPath('wallet.address', $wallet['address'])
            ->assertJsonPath('capabilities', ['receive' => true, 'send' => true]);

        DB::table('feria_asset_networks')->where('id', 'usdc-base-mainnet')->update(['state' => 'paused']);
        $this->getJson('/api/mobile/wallet?network=base-mainnet')->assertOk()
            ->assertJsonPath('onboarding', 'ready')
            ->assertJsonPath('capabilities', ['receive' => true, 'send' => false]);
        Http::assertNothingSent();
    }

    public function test_failed_preparation_reports_review_instead_of_an_endless_pending_state(): void
    {
        Http::preventStrayRequests();
        $account = $this->login();
        $this->configureCircle();
        DB::table('customer_wallet_provisioning')->insert([
            'account_id' => $account->id, 'network' => 'ethereum-mainnet', 'status' => 'review',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->getJson('/api/mobile/wallet?network=ethereum-mainnet')->assertOk()
            ->assertJsonPath('onboarding', 'review')
            ->assertJsonPath('capabilities', ['receive' => false, 'send' => false]);
        $this->getJson('/api/mobile/alerts')->assertOk()
            ->assertJsonPath('alerts.1.message', 'Estamos revisando la preparación de tu billetera. No necesitas activarla ni repetir la solicitud.');
        Http::assertNothingSent();
    }

    public function test_alerts_distinguish_new_wallets_from_creation_requiring_review(): void
    {
        $this->freezeTime();
        $account = $this->login();
        DB::table('circle_wallet_operations')->insert([
            'id' => 'customer:'.$account->id.':base-mainnet', 'request_id' => (string) Str::uuid(),
            'kind' => 'customer', 'network' => 'base-mainnet', 'account_id' => $account->id,
            'payload_json' => '{}', 'submitted_at' => now()->subHours(2), 'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2),
        ]);

        $this->getJson('/api/mobile/alerts')->assertOk()->assertJsonCount(2, 'alerts')
            ->assertJsonPath('alerts.0.message', 'Estamos revisando la preparación de tu billetera. No necesitas activarla ni repetir la solicitud.')
            ->assertJsonPath('alerts.1.message', 'El servicio de billeteras todavía no está disponible. Feria la preparará automáticamente cuando esté listo.');
    }

    public function test_mobile_merchant_profile_stays_owned_by_the_authenticated_customer(): void
    {
        $account = $this->login();
        $other = FeriaAccount::factory()->create();

        $this->postJson('/api/mobile/merchant', ['action' => 'profile', 'name' => 'Mi negocio', 'account_id' => $other->id])
            ->assertOk()->assertJsonPath('profile.name', 'Mi negocio');
        $this->assertDatabaseHas('merchant_profiles', ['account_id' => $account->id, 'name' => 'Mi negocio']);
        $this->assertDatabaseMissing('merchant_profiles', ['account_id' => $other->id]);
    }

    public function test_unconfigured_testnet_reports_its_state_and_refuses_mutations_with_409(): void
    {
        Http::preventStrayRequests();
        $this->login();

        $this->getJson('/api/mobile/testnet')->assertOk()->assertJsonPath('connected', false)->assertJsonPath('wallet', null);
        $this->postJson('/api/mobile/testnet', ['action' => 'provision'])->assertConflict()
            ->assertJsonPath('message', 'La conexión de Circle Testnet todavía debe configurarse en Laravel antes de crear esta billetera.');
        $this->postJson('/api/mobile/testnet', ['action' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors('action');
        Http::assertNothingSent();
    }

    public function test_checkout_returns_order_data_without_claiming_payments_are_enabled(): void
    {
        $this->freezeTime();
        $merchant = FeriaAccount::factory()->create();
        DB::table('merchant_profiles')->insert(['account_id' => $merchant->id, 'name' => 'Café Feria', 'created_at' => now()]);
        $order = (string) Str::uuid();
        DB::table('merchant_orders')->insert([
            'id' => $order, 'merchant_id' => $merchant->id, 'request_key' => (string) Str::uuid(),
            'concept' => 'Café', 'network' => 'base-mainnet', 'asset' => 'USDC', 'amount' => '2',
            'merchant_wallet_id' => (string) Str::uuid(), 'destination_address' => '0x'.str_repeat('a', 40),
            'transfer_id' => (string) Str::uuid(), 'state' => 'OPEN', 'expires_at' => now()->subMinute(),
            'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
        ]);
        $this->login();

        $this->getJson('/api/mobile/checkout/'.$order)->assertOk()->assertJsonPath('business', 'Café Feria')
            ->assertJsonPath('paymentEnabled', false)->assertJsonPath('order.networkName', 'Base Mainnet')
            ->assertJsonPath('order.mine', false)->assertJsonPath('order.state', 'EXPIRED');
        $this->getJson('/api/mobile/checkout/'.Str::uuid())->assertNotFound();
    }

    private function login(): FeriaAccount
    {
        $account = FeriaAccount::factory()->create();
        $this->withToken($account->createToken('mobile-test')->plainTextToken);

        return $account;
    }

    private function configureCircle(): void
    {
        DB::table('circle_mainnet_config')->insert([
            'id' => 'mainnet',
            'encrypted' => Crypt::encryptString(json_encode(['apiKey' => 'LIVE_API_KEY:test', 'entitySecret' => str_repeat('a', 64)], JSON_THROW_ON_ERROR)),
            'created_at' => now(), 'verified_at' => now(),
        ]);
    }

    private function wallet(FeriaAccount $account, string $chain): array
    {
        $wallet = [
            'account_id' => $account->id, 'wallet_id' => (string) Str::uuid(), 'address' => '0x'.substr(hash('sha256', $account->id.$chain), 0, 40),
            'wallet_set_id' => (string) Str::uuid(), 'ref_id' => (string) Str::uuid(), 'created_at' => now(),
        ];
        DB::table('customer_'.$chain.'_accounts')->insert($wallet);

        return $wallet;
    }

    private function movement(FeriaAccount $account, string $chain): string
    {
        $reference = (string) Str::uuid();
        DB::table('customer_'.$chain.'_history')->insert([
            'account_id' => $account->id, 'circle_id' => $reference, 'asset' => $chain === 'mainnet' ? 'USDC' : 'USDT',
            'direction' => 'INBOUND', 'source_address' => '0x'.str_repeat('b', 40), 'destination_address' => '0x'.str_repeat('a', 40),
            'amount' => '2.00', 'state' => 'COMPLETE', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $reference;
    }

    private function readyQuote(FeriaAccount $account): string
    {
        $this->seed(FeriaCatalogSeeder::class);
        DB::table('feria_asset_networks')->where('id', 'usdt-ethereum-mainnet')->update(['state' => 'enabled']);
        $wallet = $this->wallet($account, 'usdt');
        DB::table('customer_wallet_balances')->insert([
            'account_id' => $account->id, 'network' => 'ethereum-mainnet', 'wallet_id' => $wallet['wallet_id'],
            'token_id' => (string) Str::uuid(), 'amount' => '10', 'eth_amount' => '0.01', 'checked_at' => now(),
        ]);
        $quote = (string) Str::uuid();
        DB::table('feria_fee_quotes')->insert([
            'id' => $quote, 'account_id' => $account->id, 'network' => 'ethereum-mainnet', 'wallet_id' => $wallet['wallet_id'],
            'destination' => '0x'.str_repeat('b', 40), 'amount' => '1', 'network_fee_eth' => '0.001', 'buffered_fee_eth' => '0.001',
            'state' => 'READY', 'automatic_advances' => false, 'observed_at' => now(), 'expires_at' => now()->addMinutes(2), 'evidence_json' => '{}',
        ]);

        return $quote;
    }
}
