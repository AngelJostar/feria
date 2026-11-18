<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class FeriaOperatingCostsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function administrator(): void
    {
        $this->actingAs(FeriaAccount::factory()->create(['role' => 'ADMIN']))->withSession(['account_version' => 1]);
        Http::preventStrayRequests();
    }

    private function wallet(bool $receipt = false): string
    {
        $account = FeriaAccount::factory()->create(['name' => 'Ana', 'username' => 'ana_'.Str::lower(Str::random(6))]);
        $wallet = (string) Str::uuid();
        DB::table('customer_mainnet_accounts')->insert(['account_id' => $account->id, 'wallet_id' => $wallet, 'address' => '0x'.str_repeat('a', 40), 'wallet_set_id' => (string) Str::uuid(), 'ref_id' => (string) Str::uuid(), 'created_at' => '2026-11-16 04:00:00']);
        if ($receipt) {
            DB::table('customer_mainnet_history')->insert(['account_id' => $account->id, 'circle_id' => (string) Str::uuid(), 'asset' => 'USDC', 'direction' => 'INBOUND', 'source_address' => '0x'.str_repeat('b', 40), 'destination_address' => '0x'.str_repeat('a', 40), 'amount' => '25.123456', 'state' => 'COMPLETE', 'tx_hash' => '0x'.str_repeat('c', 64), 'created_at' => '2026-11-16 08:00:00', 'updated_at' => '2026-11-16 08:00:00']);
        }

        return $wallet;
    }

    private function discover(bool $receipt = false): string
    {
        $this->wallet($receipt);
        $this->postJson('/api/admin/operating-costs', ['action' => 'sync'])->assertOk();

        return DB::table('feria_operating_costs')->where('stage', 'WALLET_CREATION')->where('component', 'PROVIDER')->value('id');
    }

    private function reconciliation(string $id, array $patch = []): array
    {
        return array_replace(['action' => 'reconcile', 'id' => $id, 'requestId' => (string) Str::uuid(), 'version' => 1, 'payer' => 'FERIA', 'status' => 'CONFIRMED', 'currency' => 'USD', 'amount' => '0.10', 'evidence' => 'Factura Circle número 123, noviembre 2026.', 'fxRate' => null, 'fxSource' => null, 'fxAt' => null], $patch);
    }

    public function test_guests_and_customers_cannot_read_or_write_operating_records(): void
    {
        $this->getJson('/api/admin/operating-costs')->assertUnauthorized();
        $this->actingAs(FeriaAccount::factory()->create())->withSession(['account_version' => 1]);
        $this->get('/administracion/costos')->assertForbidden();
        $this->getJson('/api/admin/security')->assertForbidden();
        $this->postJson('/api/admin/operating-costs', ['action' => 'sync'])->assertForbidden();
        $this->assertDatabaseCount('feria_operating_costs', 0);
    }

    public function test_admin_can_open_pages_and_read_empty_state_without_contacting_circle(): void
    {
        $this->administrator();
        $this->get('/administracion/costos')->assertOk()->assertSee('Costos operativos');
        $this->get('/administracion/seguridad')->assertOk()->assertSee('Seguridad operativa');
        $this->getJson('/api/admin/operating-costs')->assertOk()->assertJsonPath('total', 0)->assertJsonPath('summary.confirmedUsd', '0');
        Http::assertNothingSent();
    }

    public function test_sync_records_creation_and_first_confirmed_receipt_once(): void
    {
        $this->administrator();
        $this->wallet(true);
        $this->postJson('/api/admin/operating-costs', ['action' => 'sync'])->assertOk()->assertJsonPath('created', 4);
        $this->postJson('/api/admin/operating-costs', ['action' => 'sync'])->assertOk()->assertJsonPath('created', 0);
        $this->assertDatabaseCount('feria_operating_costs', 4);
        $this->assertDatabaseCount('feria_operating_cost_audit', 4);
        $this->getJson('/api/admin/operating-costs')->assertJsonPath('summary.pendingCount', 2)->assertJsonPath('summary.notChargedCount', 2);
        $this->assertDatabaseHas('feria_operating_costs', ['stage' => 'INITIAL_RECEIPT', 'component' => 'PROVIDER', 'cost_amount' => null, 'received_amount' => '25.123456']);
        Http::assertNothingSent();
    }

    public function test_unconfirmed_history_does_not_create_receipt_costs(): void
    {
        $this->administrator();
        $this->wallet(true);
        DB::table('customer_mainnet_history')->update(['state' => 'PENDING']);
        $this->postJson('/api/admin/operating-costs', ['action' => 'sync'])->assertJsonPath('created', 2);
        $this->assertDatabaseMissing('feria_operating_costs', ['stage' => 'INITIAL_RECEIPT']);
    }

    public function test_reconciliation_is_audited_and_replay_does_not_duplicate(): void
    {
        $this->administrator();
        $id = $this->discover();
        $payload = $this->reconciliation($id);
        $this->postJson('/api/admin/operating-costs', $payload)->assertOk()->assertJsonPath('row.version', 2)->assertJsonPath('row.costAmount', '0.1');
        $this->postJson('/api/admin/operating-costs', $payload)->assertOk()->assertJsonPath('row.version', 2);
        $this->assertDatabaseCount('feria_operating_cost_audit', 3);
        $this->assertDatabaseHas('feria_operating_costs', ['id' => $id, 'fee_status' => 'CONFIRMED', 'usd_amount' => '0.1']);
        $this->postJson('/api/admin/operating-costs', array_replace($payload, ['amount' => '5']))->assertConflict();
        $this->getJson('/api/admin/operating-costs?id='.$id)->assertJsonCount(2, 'audit')->assertJsonPath('audit.0.before.feeStatus', 'PENDING');
    }

    public function test_stale_version_cannot_overwrite_evidence(): void
    {
        $this->administrator();
        $id = $this->discover();
        $this->postJson('/api/admin/operating-costs', $this->reconciliation($id))->assertOk();
        $this->postJson('/api/admin/operating-costs', $this->reconciliation($id, ['amount' => '3']))->assertConflict();
        $this->assertDatabaseHas('feria_operating_costs', ['id' => $id, 'cost_amount' => '0.1', 'version' => 2]);
    }

    public function test_exact_fx_and_totals_do_not_round_to_float(): void
    {
        $this->administrator();
        $this->travelTo(now()->setDate(2026, 11, 17));
        $id = $this->discover();
        $this->postJson('/api/admin/operating-costs', $this->reconciliation($id, ['currency' => 'ETH', 'amount' => '0.000000000000000001', 'fxRate' => '1234.123456789123456789', 'fxSource' => 'Factura de proveedor', 'fxAt' => '2026-11-16T12:00:00Z']))->assertOk()->assertJsonPath('row.usdAmount', '0.000000000000001234123456789123456789');
        $this->getJson('/api/admin/operating-costs')->assertJsonPath('summary.confirmedUsd', '0.000000000000001234123456789123456789');
    }

    public function test_pending_zero_and_evidence_rules_reject_false_accounting(): void
    {
        $this->administrator();
        $id = $this->discover();
        foreach ([['status' => 'PENDING'], ['status' => 'NOT_CHARGED'], ['amount' => '1e3'], ['amount' => '1,2'], ['amount' => '-1'], ['amount' => '1x2'], ['amount' => 1], ['evidence' => 'breve'], ['fxRate' => '3'], ['currency' => 'usd']] as $patch) {
            $this->postJson('/api/admin/operating-costs', $this->reconciliation($id, $patch))->assertUnprocessable();
        }
        $old = DB::table('feria_operating_costs')->where('id', $id)->value('evidence');
        $this->postJson('/api/admin/operating-costs', $this->reconciliation($id, ['evidence' => $old]))->assertUnprocessable();
        $this->assertDatabaseHas('feria_operating_costs', ['id' => $id, 'version' => 1, 'fee_status' => 'PENDING']);
    }

    public function test_filters_and_mexico_dates_apply_to_summary_and_csv(): void
    {
        $this->administrator();
        $id = $this->discover(true);
        $this->postJson('/api/admin/operating-costs', $this->reconciliation($id))->assertOk();
        $this->getJson('/api/admin/operating-costs?from=2026-11-16&to=2026-11-16')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('summary.confirmedUsd', '0');
        $this->getJson('/api/admin/operating-costs?status=CONFIRMED')->assertJsonPath('total', 1)->assertJsonPath('summary.confirmedUsd', '0.1');
        $this->getJson('/api/admin/operating-costs?q=%25')->assertJsonPath('total', 0);
        $this->getJson('/api/admin/operating-costs?network=BOGUS')->assertUnprocessable();
        $this->getJson('/api/admin/operating-costs?from=2026-11-17&to=2026-11-16')->assertUnprocessable();
    }

    public function test_csv_neutralizes_spreadsheet_formulas_and_respects_filters(): void
    {
        $this->administrator();
        $id = $this->discover();
        DB::table('feria_operating_costs')->where('id', $id)->update(['user_name' => '=HYPERLINK("test")']);
        $response = $this->get('/api/admin/operating-costs?format=csv&status=PENDING')->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('NOT_CHARGED', $csv);
    }

    public function test_security_reports_unresolved_send_without_exposing_credentials(): void
    {
        $this->administrator();
        DB::table('circle_mainnet_config')->insert(['id' => 'mainnet', 'encrypted' => 'secret-never-return', 'created_at' => now()->subDays(2), 'verified_at' => now()->subDays(2)]);
        DB::table('circle_mainnet_transfers')->insert(['id' => (string) Str::uuid(), 'source' => (string) Str::uuid(), 'source_address' => '0x'.str_repeat('a', 40), 'destination' => '0x'.str_repeat('b', 40), 'amount' => '1', 'token_id' => (string) Str::uuid(), 'state' => 'SUBMITTING', 'submitted_at' => now()->subMinutes(16), 'created_at' => now()->subMinutes(17), 'updated_at' => now()]);
        $this->getJson('/api/admin/security')->assertOk()->assertJsonPath('mode', 'READ_ONLY')->assertJsonPath('state', 'REVIEW_REQUIRED')->assertDontSee('secret-never-return');
        $this->assertDatabaseHas('circle_mainnet_config', ['encrypted' => 'secret-never-return']);
        Http::assertNothingSent();
    }
}
