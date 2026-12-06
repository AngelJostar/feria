<?php

namespace Tests\Feature;

use App\Jobs\ProvisionCustomerWallet;
use App\Models\FeriaAccount;
use App\Services\CircleProvisioning;
use App\Services\CustomerWalletProvisioning;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class FeriaAutomaticWalletProvisioningTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_registration_prepares_both_networks_in_the_background_without_customer_activation(): void
    {
        $this->seedCredentials();
        Queue::fake([ProvisionCustomerWallet::class]);

        $response = $this->postJson('/api/mobile/register', $this->registration())
            ->assertOk()->assertJsonPath('account.role', 'USER');
        $accountId = $response->json('account.id');

        foreach (['base-mainnet', 'ethereum-mainnet'] as $network) {
            Queue::assertPushed(ProvisionCustomerWallet::class, fn (ProvisionCustomerWallet $job): bool => $job->accountId === $accountId && $job->network === $network
                && $job->connection === 'wallet-provisioning' && $job->queue === 'wallet-provisioning'
                && $job->afterCommit === true);
            $this->assertDatabaseHas('customer_wallet_provisioning', ['account_id' => $accountId, 'network' => $network, 'status' => 'queued']);
        }
        Queue::assertPushed(ProvisionCustomerWallet::class, 2);
        $this->assertDatabaseHas('feria_customer_consents', ['account_id' => $accountId, 'policy_version' => config('feria.policy.version')]);
        $this->assertDatabaseCount('circle_wallet_operations', 0);
        Http::assertNothingSent();
    }

    public function test_registration_login_and_logout_work_without_circle_configuration(): void
    {
        Queue::fake();

        $this->postJson('/api/mobile/register', $this->registration())->assertOk();
        $this->app['auth']->forgetGuards();
        $response = $this->postJson('/api/mobile/login', [
            'username' => 'denisse', 'password' => 'test-password-123', 'device_name' => 'Android',
        ])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($response->json('token'))->postJson('/api/mobile/logout')->assertOk();

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('customer_wallet_provisioning', 0);
        $this->assertDatabaseCount('customer_mainnet_accounts', 0);
        $this->assertDatabaseCount('customer_usdt_accounts', 0);
        Http::assertNothingSent();
    }

    public function test_existing_customer_login_only_enqueues_missing_networks_once(): void
    {
        $this->seedCredentials();
        $account = FeriaAccount::factory()->create(['username' => 'denisse']);
        $this->linkBaseWallet($account);
        Queue::fake([ProvisionCustomerWallet::class]);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->app['auth']->forgetGuards();
            $this->postJson('/api/mobile/login', [
                'username' => 'denisse', 'password' => 'test-password-123', 'device_name' => 'Android',
            ])->assertOk();
        }

        Queue::assertPushed(ProvisionCustomerWallet::class, 1);
        Queue::assertPushed(ProvisionCustomerWallet::class, fn (ProvisionCustomerWallet $job): bool => $job->accountId === $account->id && $job->network === 'ethereum-mainnet');
        $this->assertDatabaseCount('feria_customer_consents', 0);
        Http::assertNothingSent();
    }

    public function test_configuring_circle_enqueues_both_networks_for_existing_customers(): void
    {
        $customer = FeriaAccount::factory()->create();
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        Queue::fake([ProvisionCustomerWallet::class]);
        Http::fake([
            'https://api.circle.com/v1/w3s/config/entity/publicKey' => Http::response(['data' => ['publicKey' => 'verified-public-key']]),
            'https://api.circle.com/v1/w3s/wallets' => Http::response(['data' => ['wallets' => []]]),
        ]);

        $this->actingAs($admin)->withSession(['account_version' => 1])->post('/administracion/circle', [
            'apiKey' => 'LIVE_API_KEY:test:secret', 'entitySecret' => str_repeat('a', 64),
        ])->assertRedirect('/administracion');

        Queue::assertPushed(ProvisionCustomerWallet::class, 2);
        foreach (['base-mainnet', 'ethereum-mainnet'] as $network) {
            Queue::assertPushed(ProvisionCustomerWallet::class, fn (ProvisionCustomerWallet $job): bool => $job->accountId === $customer->id && $job->network === $network);
        }
        $this->assertDatabaseCount('circle_mainnet_config', 1);
        $this->assertDatabaseCount('circle_wallet_operations', 0);
        $this->assertDatabaseCount('feria_customer_consents', 0);
        Http::assertSentCount(2);
    }

    public function test_backfill_skips_administrators_and_networks_needing_review(): void
    {
        $this->seedCredentials();
        $customer = FeriaAccount::factory()->create();
        FeriaAccount::factory()->create(['role' => 'ADMIN']);
        app(CustomerWalletProvisioning::class)->markForReview($customer->id, 'ethereum-mainnet');
        Queue::fake([ProvisionCustomerWallet::class]);

        $this->artisan('feria:provision-wallets')->assertSuccessful();

        Queue::assertPushed(ProvisionCustomerWallet::class, 1);
        Queue::assertPushed(ProvisionCustomerWallet::class, fn (ProvisionCustomerWallet $job): bool => $job->accountId === $customer->id && $job->network === 'base-mainnet');
        $this->assertDatabaseHas('customer_wallet_provisioning', ['account_id' => $customer->id, 'network' => 'ethereum-mainnet', 'status' => 'review']);
        Http::assertNothingSent();
    }

    public function test_jobs_never_repeat_an_expired_creation_request(): void
    {
        $this->freezeTime();
        $this->seedCredentials();
        $customer = FeriaAccount::factory()->create();
        $this->seedExpiredOperation('customer:'.$customer->id.':base-mainnet', $customer->id);
        $job = (new ProvisionCustomerWallet($customer->id, 'base-mainnet'))->withFakeQueueInteractions();

        $job->handle(app(CircleProvisioning::class), app(CustomerWalletProvisioning::class));

        $job->assertFailedWith(RuntimeException::class);
        Http::assertNothingSent();
        $this->assertDatabaseCount('circle_wallet_operations', 1);
    }

    public function test_expired_shared_wallet_set_blocks_creation_in_both_networks(): void
    {
        $this->freezeTime();
        $this->seedCredentials();
        $customer = FeriaAccount::factory()->create();
        $this->seedExpiredOperation('set', null);
        Queue::fake();

        app(CustomerWalletProvisioning::class)->dispatchFor($customer);

        Queue::assertNothingPushed();
        $this->assertTrue(app(CustomerWalletProvisioning::class)->reviewRequired($customer->id, 'base-mainnet'));
        $this->assertTrue(app(CustomerWalletProvisioning::class)->reviewRequired($customer->id, 'ethereum-mainnet'));
        Http::assertNothingSent();
    }

    public function test_exhausted_retries_persist_review_even_before_circle_accepts_a_request(): void
    {
        $this->seedCredentials();
        $customer = FeriaAccount::factory()->create();
        Http::fake(['https://api.circle.com/v1/w3s/config/entity/publicKey' => Http::response(['message' => 'temporary'], 503)]);
        $job = new ProvisionCustomerWallet($customer->id, 'base-mainnet');
        $job->tries = 1;
        Queue::connection('wallet-provisioning')->push($job->beforeCommit());

        $this->artisan('queue:work', ['connection' => 'wallet-provisioning', '--queue' => 'wallet-provisioning', '--once' => true, '--sleep' => 0])->assertSuccessful();

        $this->assertDatabaseHas('customer_wallet_provisioning', ['account_id' => $customer->id, 'network' => 'base-mainnet', 'status' => 'review']);
        $this->assertDatabaseHas('circle_wallet_operations', ['id' => 'set', 'submitted_at' => null, 'result_json' => null]);
        Queue::fake([ProvisionCustomerWallet::class]);
        app(CustomerWalletProvisioning::class)->dispatchFor($customer);
        Queue::assertNotPushed(ProvisionCustomerWallet::class, fn (ProvisionCustomerWallet $job): bool => $job->network === 'base-mainnet');
        Http::assertSentCount(1);
    }

    public function test_existing_wallet_job_clears_stale_queue_state_without_contacting_circle(): void
    {
        $this->seedCredentials();
        $customer = FeriaAccount::factory()->create();
        $this->linkBaseWallet($customer);
        app(CustomerWalletProvisioning::class)->markForReview($customer->id, 'base-mainnet');

        (new ProvisionCustomerWallet($customer->id, 'base-mainnet'))->handle(app(CircleProvisioning::class), app(CustomerWalletProvisioning::class));

        $this->assertDatabaseMissing('customer_wallet_provisioning', ['account_id' => $customer->id, 'network' => 'base-mainnet']);
        $this->assertDatabaseCount('customer_mainnet_accounts', 1);
        Http::assertNothingSent();
    }

    private function seedExpiredOperation(string $id, ?string $accountId): void
    {
        DB::table('circle_wallet_operations')->insert([
            'id' => $id, 'request_id' => (string) Str::uuid(), 'kind' => $accountId ? 'customer' : 'set',
            'network' => $accountId ? 'base-mainnet' : null, 'account_id' => $accountId,
            'payload_json' => '{}', 'submitted_at' => now()->subHours(2), 'created_at' => now()->subHours(2), 'updated_at' => now(),
        ]);
    }

    private function linkBaseWallet(FeriaAccount $account): void
    {
        DB::table('customer_mainnet_accounts')->insert([
            'account_id' => $account->id, 'wallet_id' => (string) Str::uuid(),
            'wallet_set_id' => (string) Str::uuid(), 'ref_id' => 'feria-customer-BASE-'.$account->id,
            'address' => '0x'.str_repeat('1', 40), 'created_at' => now(),
        ]);
    }

    private function seedCredentials(): void
    {
        DB::table('circle_mainnet_config')->insert([
            'id' => 'mainnet',
            'encrypted' => Crypt::encryptString(json_encode(['apiKey' => 'LIVE_API_KEY:test:secret', 'entitySecret' => str_repeat('a', 64)], JSON_THROW_ON_ERROR)),
            'created_at' => now(), 'verified_at' => now(),
        ]);
    }

    private function registration(): array
    {
        return [
            'username' => 'denisse', 'name' => 'Denisse', 'password' => 'test-password-123',
            'confirm_password' => 'test-password-123', 'device_name' => 'Android',
            'policy_accepted' => true, 'policy_version' => config('feria.policy.version'),
        ];
    }
}
