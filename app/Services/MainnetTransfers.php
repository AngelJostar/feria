<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MainnetTransfers
{
    public const TERMINAL = ['COMPLETE', 'FAILED', 'CANCELLED', 'DENIED', 'DISCARDED'];

    public function __construct(private CircleProvisioning $circle, private CustomerWallets $wallets) {}

    public function state(bool $releaseExpired = true): array
    {
        if ($releaseExpired) {
            $this->expireDrafts();
        }
        $wallet = DB::table('circle_wallet_registry')->where('purpose', 'treasury')->first();
        $catalog = DB::table('feria_asset_networks')->where('id', 'usdc-base-mainnet')->value('state');
        $transfers = $wallet ? DB::table('circle_mainnet_transfers')->where('source', $wallet->wallet_id)->orderByDesc('created_at')->limit(50)->get() : collect();

        return [
            'wallet' => $wallet,
            'catalogEnabled' => $catalog === 'enabled',
            'balanceFresh' => $wallet?->balance_at && CarbonImmutable::parse($wallet->balance_at)->isAfter(now()->subMinutes(15)),
            'transfers' => $transfers,
        ];
    }

    public function refreshBalance(): void
    {
        $live = $this->circle->inspectTreasury();
        $balance = $this->wallets->providerBalances($live['id'], 'base-mainnet');
        abort_unless($balance['token_id'], 409, 'La billetera todavía no muestra el token USDC oficial de Base.');
        DB::table('circle_wallet_registry')->where('purpose', 'treasury')->where('wallet_id', $live['id'])->update([
            'amount' => $balance['amount'], 'eth_amount' => $balance['eth_amount'], 'token_id' => $balance['token_id'], 'balance_at' => now(),
        ]);
    }

    public function prepare(array $data): void
    {
        $amount = $this->amount($data['amount']);
        abort_if($this->compare($amount, '0.000001') < 0 || $this->compare($amount, '1') > 0, 422, 'El piloto permite entre 0.000001 y 1 USDC.');
        $destination = strtolower($data['destination']);
        abort_if($destination === CustomerWallets::NETWORKS['base-mainnet']['contract'] || preg_match('/^0x0{40}$/', $destination), 422, 'La dirección de destino no es válida.');

        DB::transaction(function () use ($data, $amount, $destination): void {
            $wallet = DB::table('circle_wallet_registry')->where('purpose', 'treasury')->lockForUpdate()->first();
            abort_unless($wallet, 409, 'Primero crea la tesorería Base Mainnet.');
            abort_unless(DB::table('feria_asset_networks')->where('id', 'usdc-base-mainnet')->where('state', 'enabled')->exists(), 409, 'Habilita USDC · Base Mainnet en Activos y redes antes de preparar envíos.');
            abort_unless($wallet->balance_at && CarbonImmutable::parse($wallet->balance_at)->isAfter(now()->subMinutes(15)) && $wallet->token_id, 409, 'Actualiza el saldo antes de preparar el envío.');
            abort_if($destination === strtolower($wallet->address), 422, 'El destino no puede ser la billetera de origen.');
            abort_if(DB::table('circle_wallet_registry')->whereRaw('lower(address)=?', [$destination])->exists(), 422, 'Usa un destino externo de Base Mainnet.');
            abort_unless($wallet->amount !== null && $this->compare((string) $wallet->amount, $amount) >= 0, 409, 'Saldo USDC insuficiente.');
            abort_unless($wallet->eth_amount !== null && $this->compare((string) $wallet->eth_amount, '0') > 0, 409, 'La tesorería necesita ETH en Base para pagar la comisión.');
            $old = DB::table('circle_mainnet_transfers')->where('id', $data['id'])->first();
            if ($old) {
                abort_unless($old->source === $wallet->wallet_id && $old->destination === $destination && $this->amount((string) $old->amount) === $amount, 409, 'La referencia ya pertenece a otro envío.');

                return;
            }
            abort_if(DB::table('circle_mainnet_transfers')->where('source', $wallet->wallet_id)->whereNotIn('state', self::TERMINAL)->exists(), 409, 'Ya existe un envío pendiente. Complétalo o descarta su borrador.');
            $now = now();
            DB::table('circle_mainnet_transfers')->insert([
                'id' => $data['id'], 'source' => $wallet->wallet_id, 'source_address' => strtolower($wallet->address), 'destination' => $destination,
                'amount' => $amount, 'token_id' => $wallet->token_id, 'state' => 'DRAFT', 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('feria_fee_reservations')->insert([
                'network' => 'BASE', 'transfer_id' => $data['id'], 'account_id' => null, 'asset' => 'USDC', 'amount' => $amount,
                'state' => 'HELD', 'created_at' => $now, 'expires_at' => $now->copy()->addMinutes(5),
            ]);
        }, 3);
    }

    public function submit(array $data): void
    {
        $transfer = DB::transaction(function () use ($data): object {
            $row = DB::table('circle_mainnet_transfers')->where('id', $data['id'])->lockForUpdate()->first();
            abort_unless($row, 404, 'Solicitud de envío no encontrada.');
            if ($row->state !== 'DRAFT') {
                abort_if($row->state === 'SUBMITTING' && $row->circle_id === null, 409, 'El resultado sigue pendiente. Usa Actualizar resultado; no vuelvas a enviar.');

                return $row;
            }
            abort_if(CarbonImmutable::parse($row->created_at)->lte(now()->subMinutes(5)), 409, 'La revisión venció. Descarta el borrador y prepara uno nuevo.');
            abort_unless($data['confirmNetwork'] === 'BASE' && strtolower($data['confirmDestination']) === $row->destination && $this->amount($data['confirmAmount']) === $this->amount((string) $row->amount), 422, 'Confirma la red Base, el destino y el importe exactos.');
            $wallet = DB::table('circle_wallet_registry')->where('purpose', 'treasury')->lockForUpdate()->first();
            abort_unless($wallet && $wallet->wallet_id === $row->source && strtolower($wallet->address) === $row->source_address, 409, 'La billetera de origen cambió.');
            abort_unless($wallet->balance_at && CarbonImmutable::parse($wallet->balance_at)->isAfter(now()->subMinutes(15)), 409, 'Actualiza el saldo antes de confirmar.');
            DB::table('circle_mainnet_transfers')->where('id', $row->id)->where('state', 'DRAFT')->update(['state' => 'SUBMITTING', 'submitted_at' => now(), 'updated_at' => now()]);
            DB::table('feria_fee_reservations')->where('network', 'BASE')->where('transfer_id', $row->id)->where('state', 'HELD')->update(['state' => 'IN_FLIGHT']);

            return DB::table('circle_mainnet_transfers')->where('id', $row->id)->first();
        }, 3);

        if ($transfer->state !== 'SUBMITTING' || $transfer->circle_id) {
            return;
        }
        $result = $this->circle->authorizedPost('/developer/transactions/transfer', [
            'walletId' => $transfer->source, 'tokenId' => $transfer->token_id, 'destinationAddress' => $transfer->destination,
            'amounts' => [$this->amount((string) $transfer->amount)], 'feeLevel' => 'MEDIUM', 'refId' => $transfer->id,
        ], $transfer->id);
        $transaction = $result['transaction'] ?? null;
        $this->validateProvider($transaction, $transfer);
        DB::transaction(function () use ($transfer, $transaction): void {
            DB::table('circle_mainnet_transfers')->where('id', $transfer->id)->where('state', 'SUBMITTING')->whereNull('circle_id')->update([
                'circle_id' => $transaction['id'], 'state' => $transaction['state'], 'tx_hash' => $transaction['txHash'] ?? null,
                'actual_fee' => $transaction['networkFee'] ?? null, 'updated_at' => now(),
            ]);
            $this->closeReservation($transfer->id, $transaction['state']);
        });
    }

    public function refresh(string $id): void
    {
        $row = DB::table('circle_mainnet_transfers')->where('id', $id)->first();
        abort_unless($row, 404, 'Solicitud no encontrada.');
        if ($row->state === 'DRAFT' || ($row->circle_id && in_array($row->state, self::TERMINAL, true))) {
            return;
        }
        if ($row->circle_id) {
            $transaction = $this->circle->request('/transactions/'.$row->circle_id.'?txType=OUTBOUND')['transaction'] ?? null;
        } else {
            $query = http_build_query(['walletIds' => $row->source, 'blockchain' => 'BASE', 'refId' => $row->id, 'txType' => 'OUTBOUND', 'includeAll' => 'true', 'pageSize' => 2]);
            $items = $this->circle->request('/transactions?'.$query)['transactions'] ?? null;
            abort_unless(is_array($items) && count($items) <= 1, 409, 'La solicitud necesita conciliación manual en Circle.');
            if ($items === []) {
                return;
            }
            $transaction = $items[0];
        }
        $this->validateProvider($transaction, $row);
        DB::transaction(function () use ($row, $transaction): void {
            DB::table('circle_mainnet_transfers')->where('id', $row->id)->update([
                'circle_id' => $transaction['id'], 'state' => $transaction['state'], 'tx_hash' => $transaction['txHash'] ?? null,
                'actual_fee' => $transaction['networkFee'] ?? null, 'updated_at' => now(),
            ]);
            $this->closeReservation($row->id, $transaction['state']);
        });
    }

    public function discard(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $changed = DB::table('circle_mainnet_transfers')->where('id', $id)->where('state', 'DRAFT')->whereNull('submitted_at')->update(['state' => 'DISCARDED', 'updated_at' => now()]);
            abort_unless($changed === 1, 409, 'Solo se puede descartar un borrador no enviado.');
            $this->closeReservation($id, 'DISCARDED');
        });
    }

    private function expireDrafts(): void
    {
        DB::transaction(function (): void {
            $ids = DB::table('feria_fee_reservations')->where('network', 'BASE')->where('state', 'HELD')->where('expires_at', '<=', now())->pluck('transfer_id');
            foreach ($ids as $id) {
                $changed = DB::table('circle_mainnet_transfers')->where('id', $id)->where('state', 'DRAFT')->whereNull('submitted_at')->update(['state' => 'DISCARDED', 'updated_at' => now()]);
                if ($changed === 1) {
                    $this->closeReservation($id, 'DISCARDED');
                }
            }
        });
    }

    private function closeReservation(string $id, string $state): void
    {
        $reservation = $state === 'COMPLETE' ? 'SETTLED' : (in_array($state, ['FAILED', 'DENIED', 'CANCELLED', 'DISCARDED'], true) ? 'RELEASED' : 'IN_FLIGHT');
        DB::table('feria_fee_reservations')->where('network', 'BASE')->where('transfer_id', $id)->update(['state' => $reservation, 'closed_at' => in_array($reservation, ['SETTLED', 'RELEASED'], true) ? now() : null]);
    }

    private function validateProvider(mixed $transaction, object $row): void
    {
        abort_unless(is_array($transaction) && Str::isUuid($transaction['id'] ?? null) && ($transaction['walletId'] ?? null) === $row->source && ($transaction['blockchain'] ?? null) === 'BASE' && ($transaction['operation'] ?? null) === 'TRANSFER' && ($transaction['transactionType'] ?? null) === 'OUTBOUND' && strtolower($transaction['sourceAddress'] ?? '') === $row->source_address && strtolower($transaction['destinationAddress'] ?? '') === $row->destination && ($transaction['tokenId'] ?? null) === $row->token_id && ($transaction['refId'] ?? null) === $row->id && isset($transaction['amounts'][0]) && $this->amount($transaction['amounts'][0]) === $this->amount((string) $row->amount), 502, 'Circle devolvió una operación que no coincide con la solicitud guardada.');
        abort_unless(in_array($transaction['state'] ?? null, ['INITIATED', 'QUEUED', 'PENDING_RISK_SCREENING', 'SENT', 'CONFIRMED', 'COMPLETE', 'FAILED', 'DENIED', 'CANCELLED'], true), 502, 'Circle devolvió un estado de envío no reconocido.');
        abort_if(isset($transaction['txHash']) && ! preg_match('/^0x[a-fA-F0-9]{64}$/D', $transaction['txHash']), 502, 'El hash recibido no es válido.');
    }

    private function amount(mixed $value): string
    {
        abort_unless(is_string($value) && preg_match('/^(0|[1-9][0-9]{0,29})([.][0-9]{1,6})?$/D', $value), 422, 'Usa un importe USDC exacto con hasta 6 decimales.');
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $fraction = rtrim($fraction, '0');

        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }

    private function compare(string $left, string $right): int
    {
        $units = static function (string $value): string {
            [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

            return ltrim($whole.str_pad($fraction, 6, '0'), '0') ?: '0';
        };
        $a = $units($left);
        $b = $units($right);

        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }
}
