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

class FeriaFeeQuoteTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_quote_requires_authentication_and_never_exposes_other_accounts(): void
    {
        $this->get('/cotizaciones')->assertRedirectContains('/acceso');
        $a = FeriaAccount::factory()->create();
        $b = FeriaAccount::factory()->create();
        DB::table('feria_fee_quotes')->insert(['id' => (string) Str::uuid(), 'account_id' => $b->id, 'network' => 'base-mainnet', 'wallet_id' => (string) Str::uuid(), 'destination' => '0x'.str_repeat('b', 40), 'amount' => '1', 'network_fee_eth' => '0.001', 'buffered_fee_eth' => '0.001', 'state' => 'READY', 'automatic_advances' => false, 'observed_at' => now(), 'expires_at' => now()->addMinutes(2), 'evidence_json' => '{}']);
        $this->actingAs($a)->withSession(['account_version' => 1])->get('/cotizaciones')->assertOk()->assertSee('Aún no hay cotizaciones')->assertDontSee(str_repeat('b', 40));
    }

    public function test_fresh_wallet_can_create_an_indicative_quote_without_transfer(): void
    {
        $this->seed(FeriaCatalogSeeder::class);
        DB::table('feria_asset_networks')->where('id', 'usdc-base-mainnet')->update(['state' => 'enabled']);
        $a = FeriaAccount::factory()->create();
        $wallet = (string) Str::uuid();
        $token = (string) Str::uuid();
        DB::table('customer_mainnet_accounts')->insert(['account_id' => $a->id, 'wallet_id' => $wallet, 'address' => '0x'.str_repeat('a', 40), 'wallet_set_id' => (string) Str::uuid(), 'ref_id' => 'customer-base', 'created_at' => now()]);
        DB::table('customer_wallet_balances')->insert(['account_id' => $a->id, 'network' => 'base-mainnet', 'wallet_id' => $wallet, 'token_id' => $token, 'amount' => '10', 'eth_amount' => '0.01', 'checked_at' => now()]);
        DB::table('circle_mainnet_config')->insert(['id' => 'mainnet', 'encrypted' => Crypt::encryptString(json_encode(['apiKey' => 'LIVE_API_KEY:test', 'entitySecret' => str_repeat('a', 64)], JSON_THROW_ON_ERROR)), 'created_at' => now(), 'verified_at' => now()]);
        Http::fake(function ($r) use ($wallet) {
            if (str_ends_with($r->url(), '/wallets/'.$wallet)) {
                return Http::response(['data' => ['wallet' => ['id' => $wallet, 'address' => '0x'.str_repeat('a', 40), 'blockchain' => 'BASE', 'state' => 'LIVE', 'custodyType' => 'DEVELOPER', 'accountType' => 'EOA', 'walletSetId' => DB::table('customer_mainnet_accounts')->where('wallet_id', $wallet)->value('wallet_set_id'), 'refId' => 'customer-base']]]);
            }
            if (str_ends_with($r->url(), '/transactions/validateAddress')) {
                return Http::response(['data' => ['isValid' => true]]);
            }

            return Http::response(['data' => ['medium' => ['networkFee' => '0.00012']]]);
        });
        $id = (string) Str::uuid();
        $this->actingAs($a)->withSession(['account_version' => 1])->post('/cotizaciones', ['id' => $id, 'network' => 'base-mainnet', 'destination' => '0x'.str_repeat('b', 40), 'amount' => '1'])->assertRedirect();
        $this->assertDatabaseHas('feria_fee_quotes', ['id' => $id, 'state' => 'READY', 'automatic_advances' => false, 'network_fee_eth' => '0.000120000000000000']);
        $this->assertDatabaseCount('circle_mainnet_transfers', 0);
        Http::assertSentCount(3);
    }
}
