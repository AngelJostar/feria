<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Database\Seeders\FeriaCatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class FeriaCustomerUsdtTransferTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function ready(): array
    {
        $this->seed(FeriaCatalogSeeder::class);
        DB::table('feria_asset_networks')->where('id', 'usdt-ethereum-mainnet')->update(['state' => 'enabled']);
        $a = FeriaAccount::factory()->create();
        $w = (string) Str::uuid();
        $q = (string) Str::uuid();
        $token = (string) Str::uuid();
        DB::table('customer_usdt_accounts')->insert(['account_id' => $a->id, 'wallet_id' => $w, 'address' => '0x'.str_repeat('a', 40), 'wallet_set_id' => (string) Str::uuid(), 'ref_id' => 'eth-user', 'created_at' => now()]);
        DB::table('customer_wallet_balances')->insert(['account_id' => $a->id, 'network' => 'ethereum-mainnet', 'wallet_id' => $w, 'token_id' => $token, 'amount' => '10', 'eth_amount' => '0.01', 'checked_at' => now()]);
        DB::table('feria_fee_quotes')->insert(['id' => $q, 'account_id' => $a->id, 'network' => 'ethereum-mainnet', 'wallet_id' => $w, 'destination' => '0x'.str_repeat('b', 40), 'amount' => '1', 'network_fee_eth' => '0.001', 'buffered_fee_eth' => '0.001', 'state' => 'READY', 'automatic_advances' => false, 'observed_at' => now(), 'expires_at' => now()->addMinutes(2), 'evidence_json' => '{}']);

        return [$a, $q];
    }

    public function test_prepare_requires_owner_quote_and_is_idempotent(): void
    {
        [$a,$q] = $this->ready();
        $this->actingAs($a)->withSession(['account_version' => 1]);
        $id = (string) Str::uuid();
        $p = ['action' => 'prepare', 'id' => $id, 'quoteId' => $q];
        $this->post('/envios/ethereum', $p)->assertRedirect();
        $this->post('/envios/ethereum', $p)->assertRedirect();
        $this->assertDatabaseCount('customer_usdt_transfers', 1);
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'state' => 'HELD']);
    }

    public function test_submit_needs_explicit_mainnet_confirmation(): void
    {
        [$a,$q] = $this->ready();
        $this->actingAs($a)->withSession(['account_version' => 1]);
        $id = (string) Str::uuid();
        $this->post('/envios/ethereum', ['action' => 'prepare', 'id' => $id, 'quoteId' => $q]);
        $this->postJson('/envios/ethereum', ['action' => 'submit', 'id' => $id, 'confirmNetwork' => 'ETH', 'confirmDestination' => '0x'.str_repeat('b', 40), 'confirmAmount' => '1'])->assertUnprocessable();
        $this->assertDatabaseHas('customer_usdt_transfers', ['id' => $id, 'state' => 'DRAFT']);
    }

    public function test_discard_releases_reservation(): void
    {
        [$a,$q] = $this->ready();
        $this->actingAs($a)->withSession(['account_version' => 1]);
        $id = (string) Str::uuid();
        $this->post('/envios/ethereum', ['action' => 'prepare', 'id' => $id, 'quoteId' => $q]);
        $this->post('/envios/ethereum', ['action' => 'discard', 'id' => $id])->assertRedirect();
        $this->assertDatabaseHas('customer_transfer_reservations', ['transfer_id' => $id, 'state' => 'RELEASED']);
    }
}
