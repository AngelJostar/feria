<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FeriaProvisioningTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publicKey = "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAryvvypLe4TjLFfYW7RIh\nMNPtEpifUvruzNOJ2yq6VGvnqpIhA1qyJGkf+BQ7xgPO9aSew2BGTDYgM/Y/48f/\nbjH1+ismh1zVDx4Kq0vqBD6Zn0BQ3hl01cYleZRrnPPqsOlTZN1Od7gDwNgZAABP\nSdzO+cFKi/un/d2G/93Qzt+2ArE5tfIsgo7y4wGnvBTfr18oOV4dEbkmkbW6bzTg\n70oiwmGDN4p3nf7P1kdM7sm4zfw5Wwizcz4ofIIoaowpxm81erFGP4ZR55SpwquS\n0d83RFbnDNRKwvmYvRnWNLEFUdoOauOyvmmp3IfiXj7T0bduhfFDjE9yzyBR4U+J\nzwIDAQAB\n-----END PUBLIC KEY-----";
    }

    public function test_only_an_administrator_can_create_the_treasury_wallet(): void
    {
        $user = FeriaAccount::factory()->create();

        $this->actingAs($user)->withSession(['account_version' => 1])->post('/administracion/circle/billetera', ['action' => 'setup', 'confirmNetwork' => 'BASE'])
            ->assertForbidden();
    }

    public function test_treasury_creation_is_verified_and_idempotent(): void
    {
        $this->seedCredentials();
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $requestIds = [];

        Http::fake(function ($request) use (&$requestIds) {
            if (str_ends_with($request->url(), '/config/entity/publicKey')) {
                return Http::response(['data' => ['publicKey' => $this->publicKey]]);
            }
            if (str_ends_with($request->url(), '/developer/walletSets')) {
                $requestIds[] = $request['idempotencyKey'];

                return Http::response(['data' => ['walletSet' => ['id' => '11111111-1111-4111-8111-111111111111', 'name' => 'Feria Treasury']]]);
            }
            if (str_ends_with($request->url(), '/developer/wallets')) {
                $requestIds[] = $request['idempotencyKey'];

                return Http::response(['data' => ['wallets' => [$this->wallet('22222222-2222-4222-8222-222222222222', 'feria-mainnet-treasury')]]]);
            }

            return Http::response(['data' => ['wallet' => $this->wallet('22222222-2222-4222-8222-222222222222', 'feria-mainnet-treasury')]]);
        });

        $this->actingAs($admin)->withSession(['account_version' => 1])->post('/administracion/circle/billetera', ['action' => 'setup', 'confirmNetwork' => 'BASE'])
            ->assertRedirect('/administracion');
        $this->post('/administracion/circle/billetera', ['action' => 'setup', 'confirmNetwork' => 'BASE'])
            ->assertRedirect('/administracion');

        $this->assertCount(2, array_unique($requestIds));
        $this->assertDatabaseHas('circle_wallet_registry', ['purpose' => 'treasury', 'wallet_id' => '22222222-2222-4222-8222-222222222222']);
        $this->assertSame(2, DB::table('circle_wallet_operations')->count());
    }

    public function test_customer_wallet_requires_confirmation_and_uses_the_treasury_wallet_set(): void
    {
        $this->seedCredentials();
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $customer = FeriaAccount::factory()->create();
        $walletSetIds = [];

        Http::fake(function ($request) use (&$walletSetIds, $customer) {
            if (str_ends_with($request->url(), '/config/entity/publicKey')) {
                return Http::response(['data' => ['publicKey' => $this->publicKey]]);
            }
            if (str_ends_with($request->url(), '/developer/walletSets')) {
                return Http::response(['data' => ['walletSet' => ['id' => '11111111-1111-4111-8111-111111111111']]]);
            }
            if (str_ends_with($request->url(), '/developer/wallets') && $request->method() === 'POST') {
                $walletSetIds[] = $request['walletSetId'];
                $ref = $request['metadata'][0]['refId'];
                $id = $ref === 'feria-mainnet-treasury' ? '22222222-2222-4222-8222-222222222222' : '33333333-3333-4333-8333-333333333333';

                return Http::response(['data' => ['wallets' => [$this->wallet($id, $ref)]]]);
            }
            $id = str_ends_with($request->url(), '22222222-2222-4222-8222-222222222222') ? '22222222-2222-4222-8222-222222222222' : '33333333-3333-4333-8333-333333333333';
            $ref = $id === '22222222-2222-4222-8222-222222222222' ? 'feria-mainnet-treasury' : 'feria-customer-BASE-'.$customer->id;

            return Http::response(['data' => ['wallet' => $this->wallet($id, $ref)]]);
        });

        $this->actingAs($admin)->withSession(['account_version' => 1])->post('/administracion/circle/billetera', ['action' => 'setup', 'confirmNetwork' => 'BASE'])->assertRedirect();
        $this->actingAs($customer)->withSession(['account_version' => 1])->postJson('/api/customer/wallet', ['action' => 'provision', 'network' => 'base-mainnet'])
            ->assertUnprocessable();
        $this->postJson('/api/customer/wallet', ['action' => 'provision', 'network' => 'base-mainnet', 'confirmedMainnet' => true])
            ->assertOk();

        $this->assertSame(['11111111-1111-4111-8111-111111111111', '11111111-1111-4111-8111-111111111111'], $walletSetIds);
        $this->assertDatabaseHas('customer_mainnet_accounts', ['account_id' => $customer->id, 'wallet_id' => '33333333-3333-4333-8333-333333333333']);
    }

    public function test_failed_provider_call_keeps_the_same_idempotency_key_for_retry(): void
    {
        $this->seedCredentials();
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $attempt = 0;
        $keys = [];

        Http::fake(function ($request) use (&$attempt, &$keys) {
            if (str_ends_with($request->url(), '/config/entity/publicKey')) {
                return Http::response(['data' => ['publicKey' => $this->publicKey]]);
            }
            if (str_ends_with($request->url(), '/developer/walletSets')) {
                $keys[] = $request['idempotencyKey'];
                $attempt++;

                return $attempt === 1
                    ? Http::response(['message' => 'temporary'], 503)
                    : Http::response(['data' => ['walletSet' => ['id' => '11111111-1111-4111-8111-111111111111']]]);
            }
            if (str_ends_with($request->url(), '/developer/wallets')) {
                return Http::response(['message' => 'stop after set'], 503);
            }

            return Http::response([], 404);
        });

        $this->actingAs($admin)->withSession(['account_version' => 1])->postJson('/administracion/circle/billetera', ['action' => 'setup', 'confirmNetwork' => 'BASE'])->assertStatus(502);
        $this->postJson('/administracion/circle/billetera', ['action' => 'setup', 'confirmNetwork' => 'BASE'])->assertStatus(502);

        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1]);
    }

    private function seedCredentials(): void
    {
        DB::table('circle_mainnet_config')->insert([
            'id' => 'mainnet',
            'encrypted' => Crypt::encryptString(json_encode(['apiKey' => 'LIVE_API_KEY:test:secret', 'entitySecret' => str_repeat('a', 64)], JSON_THROW_ON_ERROR)),
            'created_at' => now(),
            'verified_at' => now(),
        ]);
    }

    private function wallet(string $id, string $ref): array
    {
        return [
            'id' => $id,
            'address' => '0x'.str_pad(substr(hash('sha256', $id), 0, 40), 40, '0'),
            'blockchain' => 'BASE',
            'walletSetId' => '11111111-1111-4111-8111-111111111111',
            'accountType' => 'EOA',
            'custodyType' => 'DEVELOPER',
            'refId' => $ref,
            'state' => 'LIVE',
        ];
    }
}
