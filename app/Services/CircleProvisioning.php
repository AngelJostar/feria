<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CircleProvisioning
{
    public function __construct(private CircleCipher $cipher) {}

    public function request(string $path, ?array $body = null): array
    {
        $config = DB::table('circle_mainnet_config')->where('id', 'mainnet')->first();
        abort_unless($config, 409, 'Primero configura la conexión de Mainnet en Tesorería.');
        $c = json_decode(Crypt::decryptString($config->encrypted), true, 512, JSON_THROW_ON_ERROR);
        try {
            $client = Http::withToken($c['apiKey'])->acceptJson()->connectTimeout(5)->timeout(20)->withoutRedirecting();
            $response = $body === null ? $client->get('https://api.circle.com/v1/w3s'.$path) : $client->post('https://api.circle.com/v1/w3s'.$path, $body);
        } catch (ConnectionException) {
            abort(503, 'No se pudo contactar a Circle. Conservamos la misma solicitud; puedes reanudarla.');
        }
        abort_unless($response->successful() && is_array($response->json('data')), 502, 'Circle no pudo completar la consulta. Conservamos la solicitud para su revisión o recuperación.');

        return $response->json('data');
    }

    private function allocate(string $id, string $kind, ?string $network, ?string $account, array $payload): object
    {
        return DB::transaction(function () use ($id, $kind, $network, $account, $payload): object {
            $config = DB::table('circle_mainnet_config')->where('id', 'mainnet')->lockForUpdate()->first();
            abort_unless($config, 409, 'Primero configura Mainnet.');
            $old = DB::table('circle_wallet_operations')->where('id', $id)->first();
            if ($old) {
                return $old;
            }
            DB::table('circle_wallet_operations')->insert(['id' => $id, 'request_id' => (string) Str::uuid(), 'kind' => $kind, 'network' => $network, 'account_id' => $account, 'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);

            return DB::table('circle_wallet_operations')->where('id', $id)->first();
        }, 3);
    }

    private function operation(object $operation): array
    {
        if ($operation->result_json) {
            return json_decode($operation->result_json, true, 512, JSON_THROW_ON_ERROR);
        }
        $lease = (string) Str::uuid();
        DB::transaction(function () use ($operation, $lease): void {
            $row = DB::table('circle_wallet_operations')->where('id', $operation->id)->lockForUpdate()->first();
            if ($row->result_json !== null) {
                return;
            }
            abort_if($row->submitted_at && CarbonImmutable::parse($row->submitted_at)->lte(now()->subHour()), 409, 'La solicitud pendiente necesita revisión en Circle. Conserva esta misma referencia.');
            abort_if($row->lease_until && CarbonImmutable::parse($row->lease_until)->isFuture(), 409, 'La creación sigue en curso. Reanuda esta misma solicitud en un minuto.');
            DB::table('circle_wallet_operations')->where('id', $row->id)->update(['lease_id' => $lease, 'lease_until' => now()->addSeconds(90), 'updated_at' => now()]);
        }, 3);
        $completed = DB::table('circle_wallet_operations')->where('id', $operation->id)->value('result_json');
        if ($completed !== null) {
            return json_decode($completed, true, 512, JSON_THROW_ON_ERROR);
        }
        try {
            $pub = $this->request('/config/entity/publicKey')['publicKey'] ?? null;
            abort_unless(is_string($pub), 502, 'Circle no devolvió su clave pública.');
            $config = DB::table('circle_mainnet_config')->where('id', 'mainnet')->first();
            $c = json_decode(Crypt::decryptString($config->encrypted), true, 512, JSON_THROW_ON_ERROR);
            $ciphertext = $this->cipher->encrypt($c['entitySecret'], $pub);
            $changed = DB::table('circle_wallet_operations')->where('id', $operation->id)->where('lease_id', $lease)->where('lease_until', '>', now())->update(['submitted_at' => $operation->submitted_at ?? now(), 'updated_at' => now()]);
            abort_unless($changed === 1, 409, 'La solicitud requiere una nueva consulta antes de continuar.');
            $payload = json_decode($operation->payload_json, true, 512, JSON_THROW_ON_ERROR);
            $raw = $this->request($operation->kind === 'set' ? '/developer/walletSets' : '/developer/wallets', $payload + ['idempotencyKey' => $operation->request_id, 'entitySecretCiphertext' => $ciphertext]);
            if ($operation->kind === 'set') {
                $id = $raw['walletSet']['id'] ?? null;
                abort_unless(is_string($id) && Str::isUuid($id), 502, 'Circle no devolvió el conjunto de billeteras esperado.');
                $result = ['id' => $id];
            } else {
                abort_unless(isset($raw['wallets']) && is_array($raw['wallets']) && count($raw['wallets']) === 1, 502, 'Circle no devolvió una única billetera. Recupera la misma solicitud.');
                $result = $this->validateWallet($raw['wallets'][0], $operation);
            }
            $saved = DB::table('circle_wallet_operations')->where('id', $operation->id)->where('lease_id', $lease)->whereNull('result_json')->update(['result_json' => json_encode($result, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            abort_unless($saved === 1, 409, 'El resultado necesita revisión. Conservamos la referencia de creación.');

            return $result;
        } finally {
            DB::table('circle_wallet_operations')->where('id', $operation->id)->where('lease_id', $lease)->update(['lease_id' => null, 'lease_until' => null]);
        }
    }

    private function validateWallet(mixed $w, object $operation): array
    {
        $p = json_decode($operation->payload_json, true, 512, JSON_THROW_ON_ERROR);
        $n = CustomerWallets::NETWORKS[$operation->network];
        abort_unless(is_array($w) && is_string($w['id'] ?? null) && Str::isUuid($w['id']) && is_string($w['address'] ?? null) && preg_match('/^0x[a-fA-F0-9]{40}$/D', $w['address']) && ! preg_match('/^0x0{40}$/i', $w['address']) && strtolower($w['address']) !== $n['contract'] && ($w['walletSetId'] ?? null) === $p['walletSetId'] && ($w['refId'] ?? null) === $p['metadata'][0]['refId'] && ($w['blockchain'] ?? null) === $n['code'] && ($w['state'] ?? null) === 'LIVE' && ($w['accountType'] ?? null) === 'EOA' && ($w['custodyType'] ?? null) === 'DEVELOPER', 502, 'La billetera recibida no coincide con la solicitud, cuenta y red.');

        return ['id' => $w['id'], 'address' => strtolower($w['address']), 'walletSetId' => $w['walletSetId'], 'refId' => $w['refId'], 'blockchain' => $w['blockchain'], 'state' => $w['state'], 'accountType' => $w['accountType'], 'custodyType' => $w['custodyType']];
    }

    private function verifyAndAssign(object $operation, array $saved): array
    {
        $live = $this->validateWallet($this->request('/wallets/'.$saved['id'])['wallet'] ?? null, $operation);
        abort_unless($live['id'] === $saved['id'] && $live['address'] === $saved['address'], 502, 'La dirección cambió respecto a la creación guardada. No envíes fondos.');
        try {
            DB::transaction(function () use ($operation, $live): void {
                DB::table('circle_wallet_operations')->where('id', $operation->id)->lockForUpdate()->first();
                $old = DB::table('circle_wallet_registry')->where('purpose', $operation->id)->first();
                if ($old) {
                    abort_unless($old->wallet_id === $live['id'] && $old->address === $live['address'], 409, 'La asignación requiere revisión.');
                    DB::table('circle_wallet_registry')->where('purpose', $operation->id)->update(['verified_at' => now()]);

                    return;
                }
                foreach (['mainnet', 'usdt'] as $table) {
                    $other = DB::table('customer_'.$table.'_accounts')->where(function ($q) use ($live): void {
                        $q->where('wallet_id', $live['id'])->orWhere('address', $live['address']);
                    })->first();
                    abort_if($other, 409, 'La billetera ya está asignada a una cuenta. Revisa la solicitud.');
                }
                DB::table('circle_wallet_registry')->insert(['purpose' => $operation->id, 'wallet_id' => $live['id'], 'address' => $live['address'], 'network' => $operation->network, 'account_id' => $operation->account_id, 'wallet_json' => json_encode($live, JSON_THROW_ON_ERROR), 'verified_at' => now(), 'created_at' => now()]);
                if ($operation->kind === 'customer') {
                    $table = CustomerWallets::NETWORKS[$operation->network]['table'];
                    DB::table('customer_'.$table.'_accounts')->insert(['account_id' => $operation->account_id, 'wallet_id' => $live['id'], 'address' => $live['address'], 'wallet_set_id' => $live['walletSetId'], 'ref_id' => $live['refId'], 'created_at' => now()]);
                }
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'La billetera ya tiene una asignación. Conserva esta solicitud para revisión.');
        }

        return $live;
    }

    public function setup(): array
    {
        $set = $this->operation($this->allocate('set', 'set', null, null, ['name' => 'Feria Mainnet']));
        $payload = ['walletSetId' => $set['id'], 'blockchains' => ['BASE'], 'count' => 1, 'accountType' => 'EOA', 'metadata' => [['name' => 'Tesorería Mainnet', 'refId' => 'feria-mainnet-treasury']]];
        $operation = $this->allocate('treasury', 'treasury', 'base-mainnet', null, $payload);
        $this->verifyAndAssign($operation, $this->operation($operation));

        return $this->status();
    }

    public function provision(string $accountId, string $network): void
    {
        abort_unless(isset(CustomerWallets::NETWORKS[$network]), 422);
        $n = CustomerWallets::NETWORKS[$network];
        if (DB::table('customer_'.$n['table'].'_accounts')->where('account_id', $accountId)->exists()) {
            return;
        }
        $account = DB::table('demo_accounts')->where('id', $accountId)->first();
        abort_unless($account, 404);
        $treasury = DB::table('circle_wallet_registry')->where('purpose', 'treasury')->first();
        abort_unless($treasury, 409, 'Primero prepara la tesorería Mainnet desde Administración.');
        $treasuryOperation = DB::table('circle_wallet_operations')->where('id', 'treasury')->first();
        $verified = $this->verifyAndAssign($treasuryOperation, json_decode($treasury->wallet_json, true, 512, JSON_THROW_ON_ERROR));
        $ref = 'feria-customer-'.$n['code'].'-'.$accountId;
        $payload = ['walletSetId' => $verified['walletSetId'], 'blockchains' => [$n['code']], 'count' => 1, 'accountType' => 'EOA', 'metadata' => [['name' => $account->name, 'refId' => $ref]]];
        $operation = $this->allocate('customer:'.$accountId.':'.$network, 'customer', $network, $accountId, $payload);
        $expected = $this->operation($operation);
        abort_unless($expected['id'] !== $verified['id'] && $expected['address'] !== $verified['address'], 502, 'La billetera individual no puede usar la tesorería.');
        $this->verifyAndAssign($operation, $expected);
    }

    public function inspectTreasury(): array
    {
        $operation = DB::table('circle_wallet_operations')->where('id', 'treasury')->first();
        abort_unless($operation && $operation->result_json, 409, 'Primero crea la tesorería.');

        return $this->verifyAndAssign($operation, json_decode($operation->result_json, true, 512, JSON_THROW_ON_ERROR));
    }

    public function setupGasTreasury(string $network): array
    {
        $definitions = ['ETH' => ['key' => 'ethereum-mainnet', 'name' => 'Feria gas treasury Ethereum', 'ref' => 'feria-gas-treasury-eth'], 'BASE' => ['key' => 'base-mainnet', 'name' => 'Feria gas treasury Base', 'ref' => 'feria-gas-treasury-base']];
        abort_unless(isset($definitions[$network]), 422, 'Selecciona Ethereum Mainnet o Base Mainnet.');
        $definition = $definitions[$network];
        $set = $this->operation($this->allocate('gas:'.$network.':set', 'set', null, null, ['name' => $definition['name']]));
        $payload = ['walletSetId' => $set['id'], 'blockchains' => [$network], 'count' => 1, 'accountType' => 'EOA', 'metadata' => [['name' => $definition['name'], 'refId' => $definition['ref']]]];
        $operation = $this->allocate('gas:'.$network.':wallet', 'gas', $definition['key'], null, $payload);

        return $this->verifyAndAssign($operation, $this->operation($operation));
    }

    public function inspectGasTreasury(string $network): array
    {
        abort_unless(in_array($network, ['ETH', 'BASE'], true), 422);
        $id = 'gas:'.$network.':wallet';
        $operation = DB::table('circle_wallet_operations')->where('id', $id)->first();
        abort_unless($operation && $operation->result_json, 409, 'Primero crea esta tesorería de comisiones.');

        return $this->verifyAndAssign($operation, json_decode($operation->result_json, true, 512, JSON_THROW_ON_ERROR));
    }

    public function gasStatus(string $network): array
    {
        $id = 'gas:'.$network.':wallet';
        $wallet = DB::table('circle_wallet_registry')->where('purpose', $id)->first();
        $pending = DB::table('circle_wallet_operations')->whereIn('id', ['gas:'.$network.':set', $id])->whereNull('result_json')->get(['id', 'request_id', 'submitted_at']);

        return ['wallet' => $wallet ? ['id' => $wallet->wallet_id, 'address' => $wallet->address, 'verifiedAt' => $wallet->verified_at, 'amount' => $wallet->amount, 'checkedAt' => $wallet->balance_at] : null, 'pending' => $pending, 'started' => DB::table('circle_wallet_operations')->where('id', 'like', 'gas:'.$network.':%')->exists()];
    }

    public function authorizedPost(string $path, array $payload, string $requestId): array
    {
        abort_unless(Str::isUuid($requestId), 422, 'Referencia de operación inválida.');
        $pub = $this->request('/config/entity/publicKey')['publicKey'] ?? null;
        abort_unless(is_string($pub), 502, 'Circle no devolvió su clave pública.');
        $config = DB::table('circle_mainnet_config')->where('id', 'mainnet')->first();
        abort_unless($config, 409, 'Primero configura Mainnet.');
        $credentials = json_decode(Crypt::decryptString($config->encrypted), true, 512, JSON_THROW_ON_ERROR);

        return $this->request($path, $payload + ['idempotencyKey' => $requestId, 'entitySecretCiphertext' => $this->cipher->encrypt($credentials['entitySecret'],$pub)]);
    }

    public function status(): array
    {
        $wallet = DB::table('circle_wallet_registry')->where('purpose','treasury')->first();
        $pending = DB::table('circle_wallet_operations')->whereIn('id',['set', 'treasury'])->whereNull('result_json')->get(['id', 'request_id', 'submitted_at']);

        return ['wallet' => $wallet ? ['address' => $wallet->address, 'verifiedAt' => $wallet->verified_at] : null, 'pending' => $pending, 'started' => DB::table('circle_wallet_operations')->exists(), 'balance' => $wallet && $wallet->balance_at ? ['amount' => $wallet->amount, 'eth' => $wallet->eth_amount, 'checkedAt' => $wallet->balance_at] : null];
    }
}
