<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Database\Seeders\FeriaCatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class FeriaMultiredTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_multired_dashboard_is_administrator_only(): void
    {
        $this->get('/administracion/multired')->assertRedirectContains('/acceso');
        $this->actingAs(FeriaAccount::factory()->create())->withSession(['account_version' => 1]);
        $this->get('/administracion/multired')->assertForbidden();
    }

    public function test_dashboard_reports_both_networks_without_provider_requests(): void
    {
        $this->seed(FeriaCatalogSeeder::class);
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $customer = FeriaAccount::factory()->create();
        DB::table('customer_mainnet_accounts')->insert([
            'account_id' => $customer->id, 'wallet_id' => (string) Str::uuid(), 'address' => '0x'.str_repeat('a', 40),
            'wallet_set_id' => (string) Str::uuid(), 'ref_id' => 'customer-base', 'created_at' => now(),
        ]);
        DB::table('customer_wallet_balances')->insert(['account_id' => $customer->id, 'network' => 'base-mainnet', 'wallet_id' => DB::table('customer_mainnet_accounts')->where('account_id', $customer->id)->value('wallet_id'), 'amount' => '5', 'eth_amount' => '0.01', 'checked_at' => now()]);
        $this->actingAs($admin)->withSession(['account_version' => 1]);
        Http::preventStrayRequests();
        $this->get('/administracion/multired')->assertOk()->assertSee('Base Mainnet')->assertSee('Ethereum Mainnet')->assertSee('Billeteras vinculadas')->assertSee('1');
        Http::assertNothingSent();
    }
}
