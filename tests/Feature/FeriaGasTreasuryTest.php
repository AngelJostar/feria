<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class FeriaGasTreasuryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function admin(): FeriaAccount
    {
        $account = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $this->actingAs($account)->withSession(['account_version' => 1]);
        Http::preventStrayRequests();

        return $account;
    }

    public function test_only_administrators_can_open_or_change_gas_treasuries(): void
    {
        $this->get('/administracion/tesoreria-comisiones')->assertRedirectContains('/acceso');
        $this->actingAs(FeriaAccount::factory()->create())->withSession(['account_version' => 1]);
        $this->get('/administracion/tesoreria-comisiones')->assertForbidden();
        $this->post('/administracion/tesoreria-comisiones', ['action' => 'policy'])->assertForbidden();
    }

    public function test_empty_page_renders_both_real_networks_without_provider_calls(): void
    {
        $this->admin();
        $this->get('/administracion/tesoreria-comisiones')->assertOk()
            ->assertSee('Ethereum Mainnet')->assertSee('Base Mainnet')
            ->assertSee('adelantos automáticos desactivados');
        Http::assertNothingSent();
    }

    public function test_policy_is_exact_audited_idempotent_and_versioned(): void
    {
        $admin = $this->admin();
        $payload = $this->policy();
        $this->post('/administracion/tesoreria-comisiones', $payload)->assertRedirect();
        $this->post('/administracion/tesoreria-comisiones', $payload)->assertRedirect();
        $this->assertDatabaseCount('feria_gas_treasury_audit', 1);
        $this->assertDatabaseHas('feria_gas_treasuries', ['network' => 'BASE', 'policy_version' => 1, 'max_advance_eth' => '0.0002']);
        $this->assertDatabaseHas('feria_gas_treasury_audit', ['actor_account_id' => $admin->id, 'action' => 'POLICY']);
        $this->postJson('/administracion/tesoreria-comisiones', array_replace($payload, ['requestId' => (string) Str::uuid()]))->assertConflict();
    }

    public function test_policy_rejects_exponents_and_unsafe_limits(): void
    {
        $this->admin();
        foreach ([
            ['minReserveEth' => '1e-3'],
            ['lowBalanceEth' => '0.0001'],
            ['maxAdvanceEth' => '0'],
            ['dailyBudgetEth' => '0.0001'],
        ] as $patch) {
            $this->postJson('/administracion/tesoreria-comisiones', array_replace($this->policy(), $patch, ['requestId' => (string) Str::uuid()]))->assertUnprocessable();
        }
        $this->assertDatabaseCount('feria_gas_treasury_audit', 0);
    }

    public function test_wallet_creation_requires_explicit_real_network_confirmation(): void
    {
        $this->admin();
        $this->postJson('/administracion/tesoreria-comisiones', ['action' => 'setup', 'network' => 'ETH'])->assertUnprocessable();
        $this->postJson('/administracion/tesoreria-comisiones', ['action' => 'setup', 'network' => 'ETH', 'confirmedNetwork' => 'BASE', 'confirmRealWallet' => true])->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertDatabaseCount('circle_wallet_operations', 0);
    }

    private function policy(): array
    {
        return [
            'action' => 'policy', 'network' => 'BASE', 'requestId' => (string) Str::uuid(), 'version' => 0, 'paused' => true,
            'minReserveEth' => '0.0005', 'lowBalanceEth' => '0.001', 'maxAdvanceEth' => '0.0002', 'dailyBudgetEth' => '0.005',
            'evidence' => 'Política piloto aprobada para preparar cotizaciones.',
        ];
    }
}
