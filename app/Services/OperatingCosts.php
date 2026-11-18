<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OperatingCosts
{
    public const NOTICE = 'Registro contable, sin pagos ni cobros automáticos. Los costos pendientes no se consideran cero. Los totales incluyen únicamente importes confirmados a cargo de Feria.';

    public function decimal(string $value): string
    {
        if (! preg_match('/^(?:0|[1-9][0-9]{0,29})(?:\.[0-9]{1,18})?$/D', $value)) {
            throw ValidationException::withMessages(['amount' => 'Usa un importe decimal exacto, sin comas ni exponentes (máximo 18 decimales).']);
        }

        return $this->trim($value);
    }

    private function trim(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    public function add(string $a, string $b): string
    {
        return $this->trim(bcadd($a, $b, 36));
    }

    public function view(object $row): array
    {
        $result = [];
        foreach ((array) $row as $key => $value) {
            if (in_array($key, ['source_key', 'metadata_json'])) {
                continue;
            }
            $result[Str::camel($key)] = $value;
        }
        $result['version'] = (int) $row->version;
        $result['metadata'] = json_decode($row->metadata_json, true, 512, JSON_THROW_ON_ERROR);

        return $result;
    }

    public function detail(string $id): array
    {
        $row = DB::table('feria_operating_costs')->where('id', $id)->first();
        abort_unless($row, 404, 'No encontramos ese costo.');
        $audit = DB::table('feria_operating_cost_audit')->where('cost_id', $id)->orderByDesc('version')->get()->map(fn ($r) => [
            'requestId' => $r->request_id, 'actorAccountId' => $r->actor_account_id, 'action' => $r->action, 'version' => (int) $r->version,
            'before' => $r->before_json ? json_decode($r->before_json, true) : null, 'after' => json_decode($r->after_json, true), 'createdAt' => $r->created_at,
        ])->all();

        return ['row' => $this->view($row), 'audit' => $audit];
    }

    public function reconcile(array $data, string $actor): array
    {
        $amount = isset($data['amount']) ? $this->decimal($data['amount']) : null;
        $currency = $data['currency'] ?? null;
        $status = $data['status'];
        $evidence = trim($data['evidence']);
        if ($status === 'PENDING' && $amount !== null) {
            throw ValidationException::withMessages(['amount' => 'Un importe pendiente debe quedar sin confirmar.']);
        }
        if ($status !== 'PENDING' && ($amount === null || $currency === null)) {
            throw ValidationException::withMessages(['amount' => 'Indica el importe y moneda comprobados.']);
        }
        if ($status === 'NOT_CHARGED' && $amount !== '0') {
            throw ValidationException::withMessages(['amount' => 'Sin cargo requiere importe cero.']);
        }
        $fxRate = $data['fxRate'] ?? null;
        $fxSource = $data['fxSource'] ?? null;
        $fxAt = $data['fxAt'] ?? null;
        $usd = $currency === 'USD' ? $amount : null;
        if ($fxRate !== null || $fxSource !== null || $fxAt !== null) {
            if (! $currency || $currency === 'USD' || $amount === null || $status === 'PENDING' || ! $fxRate || ! $fxSource || ! $fxAt) {
                throw ValidationException::withMessages(['fxRate' => 'El tipo de cambio requiere importe confirmado, fuente y fecha en otra moneda.']);
            }
            $fxRate = $this->decimal($fxRate);
            if ($fxRate === '0') {
                throw ValidationException::withMessages(['fxRate' => 'El tipo de cambio debe ser positivo.']);
            }
            $usd = $this->trim(bcmul($amount, $fxRate, 36));
            $fxAt = CarbonImmutable::parse($fxAt)->utc()->toDateTimeString();
        }
        $patch = ['payer' => $data['payer'], 'fee_status' => $status, 'cost_currency' => $currency, 'cost_amount' => $amount, 'usd_amount' => $usd, 'fx_rate' => $fxRate, 'fx_source' => $fxSource, 'fx_at' => $fxAt, 'evidence' => $evidence];
        $fingerprint = hash('sha256', json_encode([$data['id'], (int) $data['version'], $actor, $patch], JSON_THROW_ON_ERROR));
        try {
            DB::transaction(function () use ($data, $actor, $patch, $fingerprint): void {
                $old = DB::table('feria_operating_costs')->where('id', $data['id'])->lockForUpdate()->first();
                abort_unless($old, 404, 'No encontramos ese costo.');
                $previous = DB::table('feria_operating_cost_audit')->where('request_id', $data['requestId'])->first();
                if ($previous) {
                    abort_unless(hash_equals($previous->fingerprint, $fingerprint), 409, 'La referencia de la solicitud ya fue utilizada.');

                    return;
                }
                abort_unless((int) $old->version === (int) $data['version'], 409, 'Este costo cambió. Actualiza antes de conciliar.');
                if ($patch['fee_status'] !== 'PENDING' && $patch['fee_status'] !== $old->fee_status && $patch['evidence'] === trim($old->evidence)) {
                    throw ValidationException::withMessages(['evidence' => 'Agrega la referencia del comprobante; la nota automática no es un comprobante.']);
                }
                $updated = array_merge((array) $old, $patch, ['version' => $old->version + 1, 'updated_at' => now()->toDateTimeString()]);
                DB::table('feria_operating_costs')->where('id', $old->id)->update(array_merge($patch, ['version' => $updated['version'], 'updated_at' => $updated['updated_at']]));
                DB::table('feria_operating_cost_audit')->insert(['request_id' => $data['requestId'], 'cost_id' => $old->id, 'actor_account_id' => $actor, 'action' => 'RECONCILE', 'version' => $updated['version'], 'fingerprint' => $fingerprint, 'before_json' => json_encode($this->view($old), JSON_THROW_ON_ERROR), 'after_json' => json_encode($this->view((object) $updated), JSON_THROW_ON_ERROR), 'created_at' => now()]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'La referencia de la solicitud ya fue utilizada.');
        }

        return $this->detail($data['id']);
    }

    public function sync(string $actor): int
    {
        $created = 0;
        foreach (['mainnet' => ['BASE', 'USDC'], 'usdt' => ['ETH', 'USDT']] as $chain => [$network,$asset]) {
            $wallets = DB::table("customer_{$chain}_accounts as w")->join('demo_accounts as a', 'a.id', '=', 'w.account_id')->where('a.role', 'USER')->select('w.*', 'a.name', 'a.username')->orderBy('w.account_id')->cursor();
            foreach ($wallets as $wallet) {
                if (! preg_match('/^0x[a-fA-F0-9]{40}$/D', $wallet->address) || ! Str::isUuid($wallet->wallet_id)) {
                    continue;
                }
                $created += DB::transaction(function () use ($wallet, $chain, $network, $asset, $actor): int {
                    DB::table("customer_{$chain}_accounts")->where('account_id', $wallet->account_id)->lockForUpdate()->first();
                    $base = ['account_id' => $wallet->account_id, 'user_name' => $wallet->name, 'user_handle' => $wallet->username, 'wallet_id' => $wallet->wallet_id, 'wallet_address' => $wallet->address, 'network' => $network, 'asset' => $asset, 'source_address' => null, 'destination_address' => $wallet->address, 'received_amount' => null, 'provider_reference' => $wallet->wallet_id, 'tx_hash' => null, 'event_at' => $wallet->created_at, 'payer' => 'FERIA', 'cost_currency' => 'ETH', 'cost_amount' => '0', 'usd_amount' => null, 'fx_rate' => null, 'fx_source' => null, 'fx_at' => null, 'fee_status' => 'NOT_CHARGED', 'metadata_json' => json_encode(['source' => "customer_{$chain}_accounts", 'walletType' => 'EOA']), 'version' => 1, 'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()];
                    $count = 0;
                    $count += $this->discover($base + ['stage' => 'WALLET_CREATION', 'component' => 'NETWORK', 'concept' => 'Creación de billetera EOA: gas de red', 'evidence' => 'Creación EOA sin despliegue on-chain; no requiere una transacción de creación.'], $actor);
                    $provider = ['cost_currency' => null, 'cost_amount' => null, 'usd_amount' => null, 'fx_rate' => null, 'fx_source' => null, 'fx_at' => null, 'payer' => 'FERIA', 'fee_status' => 'PENDING'];
                    $count += $this->discover(array_merge($base, $provider, ['stage' => 'WALLET_CREATION', 'component' => 'PROVIDER', 'concept' => 'Creación de billetera: cargo del proveedor por conciliar', 'evidence' => 'El costo de Circle depende del plan y requiere factura o comprobante; importe aún desconocido.']), $actor);
                    $history = DB::table("customer_{$chain}_history")->where('account_id', $wallet->account_id)->where('direction', 'INBOUND')->where('state', 'COMPLETE')->whereRaw('LOWER(destination_address) = ?', [strtolower($wallet->address)])->orderBy('created_at')->orderBy('circle_id')->first();
                    if (! $history || ! preg_match('/^0x[a-fA-F0-9]{64}$/D', $history->tx_hash ?? '') || ! preg_match('/^0x[a-fA-F0-9]{40}$/D', $history->source_address) || ! in_array($history->asset, [$asset, 'ETH'])) {
                        return $count;
                    }
                    try {
                        $amount = $this->decimal($history->amount);
                    } catch (ValidationException) {
                        return $count;
                    }
                    if ($amount === '0') {
                        return $count;
                    }
                    $receipt = array_merge($base, ['asset' => $history->asset, 'source_address' => $history->source_address, 'destination_address' => $history->destination_address, 'received_amount' => $amount, 'provider_reference' => $history->circle_id, 'tx_hash' => $history->tx_hash, 'event_at' => $history->created_at, 'stage' => 'INITIAL_RECEIPT', 'metadata_json' => json_encode(['source' => "customer_{$chain}_history", 'historicalCoverage' => 'LIMITED_TO_AVAILABLE_LOCAL_HISTORY'])]);
                    $count += $this->discover($receipt + ['component' => 'NETWORK', 'concept' => 'Recepción inicial observada: gas de red del receptor', 'evidence' => 'Movimiento entrante confirmado. El remitente paga el gas; recibir no genera gas para Feria. No hay reembolso registrado.'], $actor);
                    $first = DB::table('feria_operating_costs')->where('source_key', "$network:{$wallet->wallet_id}:INITIAL_RECEIPT:NETWORK")->first();
                    if ($first) {
                        $fixed = (array) $first;
                        unset($fixed['id'],$fixed['source_key']);
                        $count += $this->discover(array_merge($fixed, $provider, ['component' => 'PROVIDER', 'concept' => 'Recepción inicial observada: cargo del proveedor por conciliar', 'evidence' => 'Recepción confirmada; cargo del proveedor desconocido hasta disponer de factura o comprobante. No equivale a costo cero.', 'version' => 1]), $actor);
                    }

                    return $count;
                }, 3);
            }
        }

        return $created;
    }

    private function discover(array $row, string $actor): int
    {
        $key = $row['network'].':'.$row['wallet_id'].':'.$row['stage'].':'.$row['component'];
        if (DB::table('feria_operating_costs')->where('source_key', $key)->exists()) {
            return 0;
        }
        $row['id'] = (string) Str::uuid();
        $row['source_key'] = $key;
        DB::table('feria_operating_costs')->insert($row);
        DB::table('feria_operating_cost_audit')->insert(['request_id' => (string) Str::uuid(), 'cost_id' => $row['id'], 'actor_account_id' => $actor, 'action' => 'DISCOVER', 'version' => 1, 'fingerprint' => hash('sha256', $key), 'before_json' => null, 'after_json' => json_encode($this->view((object) $row), JSON_THROW_ON_ERROR), 'created_at' => now()]);

        return 1;
    }
}
