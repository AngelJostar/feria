<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use App\Services\LabEngine;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FeriaMobileAdminApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_administrator_can_open_mobile_admin_modules(): void
    {
        $user = FeriaAccount::factory()->create(['role' => 'USER']);
        $token = $user->createToken('mobile-user', ['mobile'])->plainTextToken;

        foreach (['overview', 'accounts', 'businesses', 'catalog', 'multired', 'security', 'costs', 'lab', 'gas', 'treasury'] as $module) {
            $this->withToken($token)->getJson('/api/mobile/admin/'.$module)->assertForbidden();
        }
    }

    public function test_administrator_can_create_and_enter_a_managed_business(): void
    {
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $token = $admin->createToken('mobile-admin', ['mobile'])->plainTextToken;

        $this->withToken($token)->getJson('/api/mobile/admin/overview')->assertOk()
            ->assertJsonPath('counts.accounts', 1);
        $created = $this->withToken($token)->postJson('/api/mobile/admin/businesses', [
            'name' => 'Cafetería Feria',
            'username' => 'cafeteria_feria',
        ])->assertCreated()->assertJsonCount(1, 'businesses');

        $businessId = $created->json('businesses.0.id');
        $this->assertDatabaseHas('merchant_profiles', [
            'account_id' => $businessId,
            'owner_admin_id' => $admin->id,
        ]);

        $entered = $this->withToken($token)->postJson('/api/mobile/admin/businesses/'.$businessId.'/enter')
            ->assertOk()->assertJsonPath('account.role', 'USER');
        $this->app['auth']->forgetGuards();
        $this->withToken($entered->json('token'))->getJson('/api/mobile/merchant')->assertOk()
            ->assertJsonPath('handle', 'cafeteria_feria');
    }

    public function test_administrator_can_read_operational_modules_and_use_simulated_lab(): void
    {
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $token = $admin->createToken('mobile-admin-modules', ['mobile'])->plainTextToken;
        DB::table('feria_catalog_control')->insert([
            'id' => 'catalog', 'version' => 0, 'updated_at' => now(),
        ]);
        DB::table('wallet_lab_state')->insert([
            'id' => 'lab', 'version' => 0, 'state_json' => json_encode(LabEngine::initial(), JSON_THROW_ON_ERROR),
        ]);

        $this->withToken($token)->getJson('/api/mobile/admin/catalog')->assertOk()->assertJsonStructure(['assets', 'networks', 'pairs']);
        $this->withToken($token)->getJson('/api/mobile/admin/accounts')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('accounts.0.username', $admin->username);
        $this->withToken($token)->getJson('/api/mobile/admin/multired')->assertOk()
            ->assertJsonCount(2, 'networks');
        $this->withToken($token)->getJson('/api/mobile/admin/security')->assertOk()->assertJsonPath('mode', 'READ_ONLY');
        $this->withToken($token)->getJson('/api/mobile/admin/costs')->assertOk()->assertJsonStructure(['rows', 'summary']);
        $this->withToken($token)->getJson('/api/mobile/admin/gas')->assertOk()->assertJsonCount(2, 'treasuries');
        $this->withToken($token)->getJson('/api/mobile/admin/treasury')->assertOk()
            ->assertJsonStructure(['connection', 'treasury', 'transfers', 'reservations']);
        $this->withToken($token)->postJson('/api/mobile/admin/gas', [
            'action' => 'setup', 'network' => 'BASE',
        ])->assertUnprocessable();
        $this->withToken($token)->postJson('/api/mobile/admin/treasury/wallet', [
            'action' => 'setup',
        ])->assertUnprocessable();
        $this->withToken($token)->postJson('/api/mobile/admin/lab', [
            'action' => 'scenario',
            'key' => 'mobile-scenario',
            'data' => [],
        ])->assertOk()->assertJsonCount(2, 'snapshot.users')->assertJsonPath('snapshot.mode', 'SIMULATED');
    }

    public function test_administrator_can_complete_the_simulated_mobile_lab_flow(): void
    {
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $token = $admin->createToken('mobile-admin-lab-flow', ['mobile'])->plainTextToken;
        DB::table('wallet_lab_state')->insert([
            'id' => 'lab', 'version' => 0, 'state_json' => json_encode(LabEngine::initial(), JSON_THROW_ON_ERROR),
        ]);

        $scenario = $this->withToken($token)->postJson('/api/mobile/admin/lab', [
            'action' => 'scenario', 'key' => 'mobile-flow-scenario', 'data' => [],
        ])->assertOk();
        $from = $scenario->json('snapshot.users.0.id');
        $to = $scenario->json('snapshot.users.1.id');

        $this->withToken($token)->postJson('/api/mobile/admin/lab', [
            'action' => 'transfer', 'key' => 'mobile-flow-transfer',
            'data' => ['userId' => $from, 'toUserId' => $to, 'amount' => '125'],
        ])->assertOk()->assertJsonPath('snapshot.reconciliation.ok', true);

        $withdrawal = $this->withToken($token)->postJson('/api/mobile/admin/lab', [
            'action' => 'withdraw', 'key' => 'mobile-flow-withdraw',
            'data' => ['userId' => $to, 'destination' => 'sim:external:mobile-test', 'amount' => '25'],
        ])->assertOk()->assertJsonPath('snapshot.withdrawals.0.state', 'RESERVED');
        $withdrawalId = $withdrawal->json('snapshot.withdrawals.0.id');

        foreach ([
            ['approve', 'APPROVED'],
            ['broadcast', 'SUBMITTED'],
            ['confirm', 'CONFIRMED'],
        ] as $index => [$action, $state]) {
            $this->withToken($token)->postJson('/api/mobile/admin/lab', [
                'action' => $action, 'key' => 'mobile-flow-transition-'.$index,
                'data' => ['withdrawalId' => $withdrawalId],
            ])->assertOk()->assertJsonPath('snapshot.withdrawals.0.state', $state)
                ->assertJsonPath('snapshot.reconciliation.ok', true);
        }
    }
}
