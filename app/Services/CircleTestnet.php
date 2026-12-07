<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CircleTestnet
{
    private const BLOCKCHAIN = 'BASE-SEPOLIA';

    public function __construct(private CircleCipher $cipher) {}

    public function configured(): bool
    {
        return DB::table('circle_testnet_config')->where('id', 'testnet')->exists();
    }

    public function connection(): ?object
    {
        return DB::table('circle_testnet_config')->where('id', 'testnet')->first(['created_at', 'verified_at']);
    }

    public function verifyApiKey(#[\SensitiveParameter] string $apiKey): void
    {
        try {
            foreach (['/config/entity/publicKey', '/wallets'] as $path) {
                $response = Http::withToken($apiKey)->acceptJson()->connectTimeout(5)->timeout(20)
                    ->withoutRedirecting()->get('https://api.circle.com/v1/w3s'.$path);
                abort_unless($response->successful() && is_array($response->json('data')), 422, 'Circle Sandbox no pudo verificar la API Key de Testnet.');
            }
        } catch (ConnectionException) {
            abort(503, 'No se pudo contactar a Circle Sandbox.');
        }
    }

    public function request(string $path, ?array $body = null): array
    {
        $config = DB::table('circle_testnet_config')->where('id', 'testnet')->first();
        abort_unless($config, 409, 'Primero configura Circle Testnet desde la administración web.');
        $credentials = json_decode(Crypt::decryptString($config->encrypted), true, 512, JSON_THROW_ON_ERROR);
        try {
            $client = Http::withToken($credentials['apiKey'])->acceptJson()->connectTimeout(5)->timeout(20)->withoutRedirecting();
            $response = $body === null ? $client->get('https://api.circle.com/v1/w3s'.$path) : $client->post('https://api.circle.com/v1/w3s'.$path, $body);
        } catch (ConnectionException) {
            abort(503, 'No se pudo contactar a Circle Testnet. La solicitud conserva su referencia.');
        }
        abort_unless($response->successful() && is_array($response->json('data')), 502, 'Circle Testnet no pudo completar la consulta.');

        return $response->json('data');
    }

    private function allocate(string $id, string $kind, ?string $accountId, array $payload): object
    {
        return DB::transaction(function () use ($id, $kind, $accountId, $payload): object {
            DB::table('circle_testnet_config')->where('id', 'testnet')->lockForUpdate()->first();
            $old = DB::table('circle_testnet_operations')->where('id', $id)->first();
            if ($old) {
                return $old;
            }
            DB::table('circle_testnet_operations')->insert([
                'id' => $id, 'request_id' => (string) Str::uuid(), 'kind' => $kind, 'account_id' => $accountId,
                'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return DB::table('circle_testnet_operations')->where('id', $id)->first();
        }, 3);
    }

    private function execute(object $operation): array
    {
        if ($operation->result_json) {
            return json_decode($operation->result_json, true, 512, JSON_THROW_ON_ERROR);
        }
        $lease = (string) Str::uuid();
        DB::transaction(function () use ($operation, $lease): void {
            $row = DB::table('circle_testnet_operations')->where('id', $operation->id)->lockForUpdate()->first();
            if ($row->result_json) {
                return;
            }
            abort_if($row->submitted_at && CarbonImmutable::parse($row->submitted_at)->lte(now()->subHour()), 409, 'La solicitud Testnet pendiente requiere revisión en Circle.');
            abort_if($row->lease_until && CarbonImmutable::parse($row->lease_until)->isFuture(), 409, 'La creación Testnet sigue en curso.');
            DB::table('circle_testnet_operations')->where('id', $row->id)->update(['lease_id' => $lease, 'lease_until' => now()->addSeconds(90), 'updated_at' => now()]);
        }, 3);
        $completed = DB::table('circle_testnet_operations')->where('id', $operation->id)->value('result_json');
        if ($completed) {
            return json_decode($completed, true, 512, JSON_THROW_ON_ERROR);
        }
        try {
            $publicKey = $this->request('/config/entity/publicKey')['publicKey'] ?? null;
            abort_unless(is_string($publicKey), 502, 'Circle no devolvió la clave pública de Testnet.');
            $config = DB::table('circle_testnet_config')->where('id', 'testnet')->first();
            $credentials = json_decode(Crypt::decryptString($config->encrypted), true, 512, JSON_THROW_ON_ERROR);
            $payload = json_decode($operation->payload_json, true, 512, JSON_THROW_ON_ERROR);
            $changed = DB::table('circle_testnet_operations')->where('id', $operation->id)->where('lease_id', $lease)->where('lease_until', '>', now())
                ->update(['submitted_at' => $operation->submitted_at ?? now(), 'updated_at' => now()]);
            abort_unless($changed === 1, 409, 'Actualiza Testnet antes de reanudar la solicitud.');
            $raw = $this->request($operation->kind === 'set' ? '/developer/walletSets' : '/developer/wallets', $payload + [
                'idempotencyKey' => $operation->request_id,
                'entitySecretCiphertext' => $this->cipher->encrypt($credentials['entitySecret'], $publicKey),
            ]);
            if ($operation->kind === 'set') {
                $id = $raw['walletSet']['id'] ?? null;
                abort_unless(is_string($id) && Str::isUuid($id), 502, 'Circle no devolvió el conjunto Testnet esperado.');
                $result = ['id' => $id];
            } else {
                abort_unless(is_array($raw['wallets'] ?? null) && count($raw['wallets']) === 1, 502, 'Circle no devolvió una única billetera Testnet.');
                $result = $this->validateWallet($raw['wallets'][0], $payload);
            }
            $saved = DB::table('circle_testnet_operations')->where('id', $operation->id)->where('lease_id', $lease)->whereNull('result_json')
                ->update(['result_json' => json_encode($result, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            abort_unless($saved === 1, 409, 'El resultado Testnet requiere revisión.');

            return $result;
        } finally {
            DB::table('circle_testnet_operations')->where('id', $operation->id)->where('lease_id', $lease)->update(['lease_id' => null, 'lease_until' => null]);
        }
    }

    private function validateWallet(mixed $wallet, array $payload): array
    {
        abort_unless(is_array($wallet) && is_string($wallet['id'] ?? null) && Str::isUuid($wallet['id'])
            && is_string($wallet['address'] ?? null) && preg_match('/^0x[a-fA-F0-9]{40}$/D', $wallet['address'])
            && ($wallet['walletSetId'] ?? null) === $payload['walletSetId'] && ($wallet['refId'] ?? null) === $payload['metadata'][0]['refId']
            && ($wallet['blockchain'] ?? null) === self::BLOCKCHAIN && ($wallet['state'] ?? null) === 'LIVE'
            && ($wallet['accountType'] ?? null) === 'EOA' && ($wallet['custodyType'] ?? null) === 'DEVELOPER', 502, 'La billetera Testnet no coincide con la cuenta y red solicitadas.');

        return ['id' => $wallet['id'], 'address' => strtolower($wallet['address']), 'walletSetId' => $wallet['walletSetId'], 'refId' => $wallet['refId']];
    }

    public function provision(string $accountId): void
    {
        if (DB::table('customer_testnet_accounts')->where('account_id', $accountId)->exists()) {
            return;
        }
        abort_unless($this->configured(), 409, 'Primero configura Circle Testnet desde la administración web.');
        $account = DB::table('demo_accounts')->where('id', $accountId)->first();
        abort_unless($account, 404);
        $set = $this->execute($this->allocate('set', 'set', null, ['name' => 'Feria Testnet']));
        $ref = 'feria-testnet-'.$accountId;
        $payload = ['walletSetId' => $set['id'], 'blockchains' => [self::BLOCKCHAIN], 'count' => 1, 'accountType' => 'EOA', 'metadata' => [['name' => $account->name, 'refId' => $ref]]];
        $wallet = $this->execute($this->allocate('customer:'.$accountId, 'customer', $accountId, $payload));
        $live = $this->validateWallet($this->request('/wallets/'.$wallet['id'])['wallet'] ?? null, $payload);
        DB::transaction(function () use ($accountId, $live): void {
            $old = DB::table('customer_testnet_accounts')->where('account_id', $accountId)->lockForUpdate()->first();
            if ($old) {
                abort_unless($old->wallet_id === $live['id'] && $old->address === $live['address'], 409, 'La cuenta Testnet requiere revisión.');

                return;
            }
            DB::table('customer_testnet_accounts')->insert(['account_id' => $accountId, 'wallet_id' => $live['id'], 'address' => $live['address'], 'wallet_set_id' => $live['walletSetId'], 'ref_id' => $live['refId'], 'created_at' => now()]);
        }, 3);
    }

    public function refresh(string $accountId): void
    {
        $wallet = DB::table('customer_testnet_accounts')->where('account_id', $accountId)->first();
        abort_unless($wallet, 409, 'Primero crea tu billetera de prueba.');
        $data = $this->request('/wallets/'.$wallet->wallet_id.'/balances');
        $amount = null;
        $eth = null;
        foreach (($data['tokenBalances'] ?? []) as $item) {
            $token = $item['token'] ?? [];
            $raw = $item['amount'] ?? null;
            if (($token['blockchain'] ?? null) !== self::BLOCKCHAIN || ! is_string($raw)) {
                continue;
            }
            if (($token['isNative'] ?? null) === true) {
                $eth = $raw;
            }
            if (($token['isNative'] ?? null) === false && ($token['decimals'] ?? null) === 6 && strtoupper((string) ($token['symbol'] ?? '')) === 'USDC') {
                $amount = $raw;
            }
        }
        DB::table('customer_testnet_balances')->updateOrInsert(['account_id' => $accountId], ['wallet_id' => $wallet->wallet_id, 'amount' => $amount, 'eth_amount' => $eth, 'checked_at' => now()]);
    }

    public function snapshot(string $accountId): array
    {
        $wallet = DB::table('customer_testnet_accounts')->where('account_id', $accountId)->first();
        $balance = $wallet ? DB::table('customer_testnet_balances')->where('account_id', $accountId)->where('wallet_id', $wallet->wallet_id)->first() : null;
        $operation = DB::table('circle_testnet_operations')->where('id', 'customer:'.$accountId)->first();
        $onboarding = $wallet ? 'ready' : ($operation ? 'pending' : 'new');

        return ['connected' => $this->configured(), 'network' => self::BLOCKCHAIN, 'networkName' => 'Base Sepolia', 'asset' => 'USDC', 'onboarding' => $onboarding,
            'wallet' => $wallet ? ['address' => $wallet->address] : null,
            'balance' => $balance ? ['amount' => $balance->amount, 'ethAmount' => $balance->eth_amount, 'checkedAt' => $balance->checked_at] : null];
    }
}
