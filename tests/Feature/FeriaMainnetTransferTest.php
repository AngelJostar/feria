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

class FeriaMainnetTransferTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const WALLET = '22222222-2222-4222-8222-222222222222';

    private const TOKEN = '44444444-4444-4444-8444-444444444444';

    private const SOURCE = '0x1111111111111111111111111111111111111111';

    private const DESTINATION = '0x2222222222222222222222222222222222222222';

    private function admin(): void
    {
        $this->actingAs(FeriaAccount::factory()->create(['role' => 'ADMIN']))->withSession(['account_version' => 1]);
    }

    private function ready(): void
    {
        $this->seed(FeriaCatalogSeeder::class);
        DB::table('feria_asset_networks')->where('id', 'usdc-base-mainnet')->update(['state' => 'enabled']);
        DB::table('circle_wallet_registry')->insert([
            'purpose' => 'treasury', 'wallet_id' => self::WALLET, 'address' => self::SOURCE, 'network' => 'base-mainnet', 'account_id' => null,
            'wallet_json' => '{}', 'token_id' => self::TOKEN, 'amount' => '10', 'eth_amount' => '0.01', 'balance_at' => now(), 'verified_at' => now(), 'created_at' => now(),
        ]);
    }

    public function test_pages_are_admin_only_and_empty_views_do_not_contact_circle(): void
    {
        $this->get('/mainnet/pruebas')->assertRedirectContains('/acceso');
        $this->actingAs(FeriaAccount::factory()->create())->withSession(['account_version' => 1]);
        $this->get('/mainnet/pruebas')->assertForbidden();
        $this->get('/administracion/reservas')->assertForbidden();
        $this->admin();
        Http::preventStrayRequests();
        $this->get('/mainnet/pruebas')->assertOk()->assertSee('Pruebas de transferencias');
        $this->get('/administracion/reservas')->assertOk()->assertSee('Aún no hay reservas');
        Http::assertNothingSent();
    }

    public function test_prepare_is_idempotent_and_creates_one_five_minute_reservation(): void
    {
        $this->admin();
        $this->ready();
        $id = (string) Str::uuid();
        $payload = ['action' => 'prepare', 'id' => $id, 'destination' => self::DESTINATION, 'amount' => '0.100000'];
        $this->post('/mainnet/pruebas', $payload)->assertRedirect();
        $this->post('/mainnet/pruebas', $payload)->assertRedirect();
        $this->assertDatabaseCount('circle_mainnet_transfers', 1);
        $this->assertDatabaseCount('feria_fee_reservations', 1);
        $this->assertDatabaseHas('circle_mainnet_transfers', ['id' => $id, 'state' => 'DRAFT', 'amount' => '0.100000']);
        $this->assertDatabaseHas('feria_fee_reservations', ['transfer_id' => $id, 'state' => 'HELD']);
    }

    public function test_prepare_requires_enabled_catalog_fresh_balance_and_gas(): void
    {
        $this->admin();
        $this->ready();
        $payload = ['action' => 'prepare', 'id' => (string) Str::uuid(), 'destination' => self::DESTINATION, 'amount' => '0.1'];
        DB::table('feria_asset_networks')->where('id', 'usdc-base-mainnet')->update(['state' => 'draft']);
        $this->postJson('/mainnet/pruebas', $payload)->assertConflict();
        DB::table('feria_asset_networks')->where('id', 'usdc-base-mainnet')->update(['state' => 'enabled']);
        DB::table('circle_wallet_registry')->update(['balance_at' => now()->subMinutes(16)]);
        $this->postJson('/mainnet/pruebas', array_replace($payload, ['id' => (string) Str::uuid()]))->assertConflict();
        DB::table('circle_wallet_registry')->update(['balance_at' => now(), 'eth_amount' => '0']);
        $this->postJson('/mainnet/pruebas', array_replace($payload, ['id' => (string) Str::uuid()]))->assertConflict();
        $this->assertDatabaseCount('circle_mainnet_transfers', 0);
    }

    public function test_submit_requires_exact_confirmation_and_uses_one_provider_request(): void
    {
        $this->admin();
        $this->ready();
        $this->credentials();
        $id = (string) Str::uuid();
        $this->post('/mainnet/pruebas', ['action' => 'prepare', 'id' => $id, 'destination' => self::DESTINATION, 'amount' => '0.1']);
        $this->postJson('/mainnet/pruebas', ['action' => 'submit', 'id' => $id, 'confirmNetwork' => 'BASE', 'confirmDestination' => self::DESTINATION, 'confirmAmount' => '0.1'])->assertUnprocessable();
        $transaction = $this->transaction($id, 'INITIATED');
        Http::fake(fn ($request) => str_ends_with($request->url(), '/config/entity/publicKey')
            ? Http::response(['data' => ['publicKey' => $this->publicKey()]])
            : Http::response(['data' => ['transaction' => $transaction]]));
        $this->post('/mainnet/pruebas', $this->confirmation($id))->assertRedirect();
        $this->assertDatabaseHas('circle_mainnet_transfers', ['id' => $id, 'state' => 'INITIATED', 'circle_id' => $transaction['id']]);
        $this->assertDatabaseHas('feria_fee_reservations', ['transfer_id' => $id, 'state' => 'IN_FLIGHT']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/developer/transactions/transfer') && $request['idempotencyKey'] === $id && $request['refId'] === $id);
    }

    public function test_uncertain_submit_is_never_posted_twice(): void
    {
        $this->admin();
        $this->ready();
        $this->credentials();
        $id = (string) Str::uuid();
        $this->post('/mainnet/pruebas', ['action' => 'prepare', 'id' => $id, 'destination' => self::DESTINATION, 'amount' => '0.1']);
        Http::fake(fn ($request) => str_ends_with($request->url(), '/config/entity/publicKey')
            ? Http::response(['data' => ['publicKey' => $this->publicKey()]])
            : Http::response(['message' => 'timeout'], 503));
        $this->postJson('/mainnet/pruebas', $this->confirmation($id))->assertStatus(502);
        $this->postJson('/mainnet/pruebas', $this->confirmation($id))->assertConflict();
        $this->assertDatabaseHas('circle_mainnet_transfers', ['id' => $id, 'state' => 'SUBMITTING', 'circle_id' => null]);
        Http::assertSentCount(2);
    }

    public function test_refresh_finalizes_the_transfer_and_settles_its_reservation(): void
    {
        $this->admin();
        $this->ready();
        $this->credentials();
        $id = (string) Str::uuid();
        $circleId = (string) Str::uuid();
        DB::table('circle_mainnet_transfers')->insert([
            'id' => $id, 'source' => self::WALLET, 'source_address' => self::SOURCE, 'destination' => self::DESTINATION, 'amount' => '0.1',
            'token_id' => self::TOKEN, 'state' => 'INITIATED', 'circle_id' => $circleId, 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('feria_fee_reservations')->insert(['network' => 'BASE', 'transfer_id' => $id, 'asset' => 'USDC', 'amount' => '0.1', 'state' => 'IN_FLIGHT', 'created_at' => now(), 'expires_at' => now()->addMinutes(5)]);
        $tx = $this->transaction($id, 'COMPLETE', $circleId) + ['txHash' => '0x'.str_repeat('a', 64), 'networkFee' => '0.00001'];
        Http::fake(['*' => Http::response(['data' => ['transaction' => $tx]])]);
        $this->post('/mainnet/pruebas', ['action' => 'refresh', 'id' => $id])->assertRedirect();
        $this->assertDatabaseHas('circle_mainnet_transfers', ['id' => $id, 'state' => 'COMPLETE', 'actual_fee' => '0.000010000000000000']);
        $this->assertDatabaseHas('feria_fee_reservations', ['transfer_id' => $id, 'state' => 'SETTLED']);
    }

    public function test_discard_releases_only_an_unsent_draft(): void
    {
        $this->admin();
        $this->ready();
        $id = (string) Str::uuid();
        $this->post('/mainnet/pruebas', ['action' => 'prepare', 'id' => $id, 'destination' => self::DESTINATION, 'amount' => '0.1']);
        $this->post('/mainnet/pruebas', ['action' => 'discard', 'id' => $id])->assertRedirect();
        $this->assertDatabaseHas('circle_mainnet_transfers', ['id' => $id, 'state' => 'DISCARDED']);
        $this->assertDatabaseHas('feria_fee_reservations', ['transfer_id' => $id, 'state' => 'RELEASED']);
    }

    private function credentials(): void
    {
        DB::table('circle_mainnet_config')->insert(['id' => 'mainnet', 'encrypted' => Crypt::encryptString(json_encode(['apiKey' => 'LIVE_API_KEY:test', 'entitySecret' => str_repeat('a', 64)], JSON_THROW_ON_ERROR)), 'created_at' => now(), 'verified_at' => now()]);
    }

    private function confirmation(string $id): array
    {
        return ['action' => 'submit', 'id' => $id, 'confirmNetwork' => 'BASE', 'confirmDestination' => self::DESTINATION, 'confirmAmount' => '0.1', 'confirmRealTransfer' => true];
    }

    private function transaction(string $ref, string $state, ?string $id = null): array
    {
        return ['id' => $id ?? (string) Str::uuid(), 'walletId' => self::WALLET, 'blockchain' => 'BASE', 'operation' => 'TRANSFER', 'transactionType' => 'OUTBOUND', 'sourceAddress' => self::SOURCE, 'destinationAddress' => self::DESTINATION, 'tokenId' => self::TOKEN, 'refId' => $ref, 'amounts' => ['0.1'], 'state' => $state];
    }

    private function publicKey(): string
    {
        return "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAryvvypLe4TjLFfYW7RIh\nMNPtEpifUvruzNOJ2yq6VGvnqpIhA1qyJGkf+BQ7xgPO9aSew2BGTDYgM/Y/48f/\nbjH1+ismh1zVDx4Kq0vqBD6Zn0BQ3hl01cYleZRrnPPqsOlTZN1Od7gDwNgZAABP\nSdzO+cFKi/un/d2G/93Qzt+2ArE5tfIsgo7y4wGnvBTfr18oOV4dEbkmkbW6bzTg\n70oiwmGDN4p3nf7P1kdM7sm4zfw5Wwizcz4ofIIoaowpxm81erFGP4ZR55SpwquS\n0d83RFbnDNRKwvmYvRnWNLEFUdoOauOyvmmp3IfiXj7T0bduhfFDjE9yzyBR4U+J\nzwIDAQAB\n-----END PUBLIC KEY-----";
    }
}
