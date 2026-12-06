<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerUsdtTransfers
{
    public const TERMINAL = ['COMPLETE', 'FAILED', 'CANCELLED', 'DENIED', 'DISCARDED'];

    public function __construct(private CircleProvisioning $circle, private CustomerWallets $wallets) {}

    public function state(string $accountId, string $network = 'ethereum-mainnet'): array
    {
        $this->wallets->network($network);
        $this->expire($accountId);

        return ['transfers' => DB::table('customer_usdt_transfers')->where('account_id', $accountId)->where('network', $network)->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()];
    }

    public function prepare(string $accountId, array $data): void
    {
        $network = $data['network'] ?? 'ethereum-mainnet';
        $definition = $this->wallets->network($network);
        $this->expire($accountId);
        DB::transaction(function () use ($accountId, $data, $network, $definition): void {
            $quote = DB::table('feria_fee_quotes')->where('id', $data['quoteId'])->where('account_id', $accountId)->lockForUpdate()->first();
            abort_unless($quote && $quote->network === $network && $quote->state === 'READY' && CarbonImmutable::parse($quote->expires_at)->isFuture(), 409, 'La cotización venció o no corresponde a la red seleccionada.');
            $wallet = DB::table('customer_'.$definition['table'].'_accounts')->where('account_id', $accountId)->lockForUpdate()->first();
            abort_unless($wallet && $wallet->wallet_id === $quote->wallet_id, 409, 'La billetera cambió desde la cotización.');
            $old = DB::table('customer_usdt_transfers')->where('id', $data['id'])->first();
            if ($old) {
                abort_unless($old->account_id === $accountId && $old->quote_id === $quote->id && $old->network === $network, 409, 'La referencia pertenece a otro envío.');

                return;
            }
            abort_if(DB::table('customer_usdt_transfers')->where('account_id', $accountId)->where('network', $network)->whereNotIn('state', self::TERMINAL)->exists(), 409, 'Ya existe un envío pendiente en esta red.');
            $this->requireEnabledPair($definition['pair']);
            $balance = $this->availableBalance($accountId, $network, $wallet->wallet_id, (string) $quote->amount);
            $now = now();
            DB::table('customer_usdt_transfers')->insert(['id' => $data['id'], 'account_id' => $accountId, 'network' => $network, 'asset' => $definition['asset'], 'quote_id' => $quote->id, 'wallet_id' => $wallet->wallet_id, 'source_address' => strtolower($wallet->address), 'destination' => $quote->destination, 'amount' => $quote->amount, 'token_id' => $balance->token_id, 'state' => 'DRAFT', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('customer_transfer_reservations')->insert(['network' => $definition['code'], 'transfer_id' => $data['id'], 'account_id' => $accountId, 'asset' => $definition['asset'], 'amount' => $quote->amount, 'state' => 'HELD', 'created_at' => $now, 'expires_at' => $now->copy()->addMinutes(5)]);
        }, 3);
    }

    public function submit(string $accountId, array $data): void
    {
        $network = $data['network'] ?? 'ethereum-mainnet';
        $definition = $this->wallets->network($network);
        $row = DB::transaction(function () use ($accountId, $data, $network, $definition): object {
            $row = DB::table('customer_usdt_transfers')->where('id', $data['id'])->where('account_id', $accountId)->where('network', $network)->lockForUpdate()->first();
            abort_unless($row, 404, 'Envío no encontrado.');
            if ($row->state !== 'DRAFT') {
                abort_if($row->state === 'SUBMITTING' && ! $row->circle_id, 409, 'El resultado está pendiente. Actualiza; no vuelvas a enviar.');

                return $row;
            }
            abort_if(CarbonImmutable::parse($row->created_at)->lte(now()->subMinutes(5)), 409, 'El borrador venció.');
            abort_unless($data['confirmedMainnet'] === true && $data['confirmNetwork'] === $definition['code'] && strtolower($data['confirmDestination']) === $row->destination && $this->amount($data['confirmAmount']) === $this->amount((string) $row->amount), 422, 'Confirma la red, el destino y el importe exactos.');
            $quote = DB::table('feria_fee_quotes')->where('id', $row->quote_id)->where('account_id', $accountId)->where('network', $network)->lockForUpdate()->first();
            abort_unless($quote && $quote->state === 'READY' && CarbonImmutable::parse($quote->expires_at)->isFuture(), 409, 'La cotización venció. Descarta el borrador y solicita una nueva cotización.');
            $wallet = DB::table('customer_'.$definition['table'].'_accounts')->where('account_id', $accountId)->lockForUpdate()->first();
            abort_unless($wallet && $wallet->wallet_id === $row->wallet_id && strtolower($wallet->address) === $row->source_address, 409, 'La billetera de origen cambió.');
            $this->requireEnabledPair($definition['pair']);
            $balance = $this->availableBalance($accountId, $network, $row->wallet_id, (string) $row->amount, $row->id);
            abort_unless($balance->token_id === $row->token_id, 409, 'El activo cambió desde la cotización.');
            DB::table('customer_usdt_transfers')->where('id', $row->id)->update(['state' => 'SUBMITTING', 'submitted_at' => now(), 'updated_at' => now()]);
            DB::table('customer_transfer_reservations')->where('transfer_id', $row->id)->update(['state' => 'IN_FLIGHT']);

            return DB::table('customer_usdt_transfers')->where('id', $row->id)->first();
        }, 3);
        if ($row->state !== 'SUBMITTING' || $row->circle_id) {
            return;
        }
        $result = $this->circle->authorizedPost('/developer/transactions/transfer', ['walletId' => $row->wallet_id, 'tokenId' => $row->token_id, 'destinationAddress' => $row->destination, 'amounts' => [$this->amount((string) $row->amount)], 'feeLevel' => 'MEDIUM', 'refId' => $row->id], $row->id);
        $tx = $result['transaction'] ?? null;
        $this->validate($tx, $row);
        DB::transaction(function () use ($row, $tx): void {
            DB::table('customer_usdt_transfers')->where('id', $row->id)->whereNull('circle_id')->update(['circle_id' => $tx['id'], 'state' => $tx['state'], 'tx_hash' => $tx['txHash'] ?? null, 'actual_fee' => $tx['networkFee'] ?? null, 'updated_at' => now()]);
            $this->close($row->id, $tx['state']);
        });
    }

    public function refresh(string $accountId, string $id, string $network = 'ethereum-mainnet'): void
    {
        $definition = $this->wallets->network($network);
        $row = DB::table('customer_usdt_transfers')->where('id', $id)->where('account_id', $accountId)->where('network', $network)->first();
        abort_unless($row, 404);
        if ($row->state === 'DRAFT' || ($row->circle_id && in_array($row->state, self::TERMINAL, true))) {
            return;
        }
        if ($row->circle_id) {
            $tx = $this->circle->request('/transactions/'.$row->circle_id.'?txType=OUTBOUND')['transaction'] ?? null;
        } else {
            $q = http_build_query(['walletIds' => $row->wallet_id, 'blockchain' => $definition['code'], 'refId' => $row->id, 'txType' => 'OUTBOUND', 'includeAll' => 'true', 'pageSize' => 2]);
            $items = $this->circle->request('/transactions?'.$q)['transactions'] ?? null;
            abort_unless(is_array($items) && count($items) <= 1, 409, 'Requiere conciliación manual.');
            if (! $items) {
                return;
            }$tx = $items[0];
        }
        $this->validate($tx, $row);
        DB::transaction(function () use ($row, $tx): void {
            DB::table('customer_usdt_transfers')->where('id', $row->id)->update(['circle_id' => $tx['id'], 'state' => $tx['state'], 'tx_hash' => $tx['txHash'] ?? null, 'actual_fee' => $tx['networkFee'] ?? null, 'updated_at' => now()]);
            $this->close($row->id, $tx['state']);
        });
    }

    public function discard(string $accountId, string $id, string $network = 'ethereum-mainnet'): void
    {
        $this->wallets->network($network);
        DB::transaction(function () use ($accountId, $id, $network): void {
            $n = DB::table('customer_usdt_transfers')->where('id', $id)->where('account_id', $accountId)->where('network', $network)->where('state', 'DRAFT')->whereNull('submitted_at')->update(['state' => 'DISCARDED', 'updated_at' => now()]);
            abort_unless($n === 1, 409, 'Solo se puede descartar un borrador.');
            $this->close($id, 'DISCARDED');
        });
    }

    private function close(string $id, string $state): void
    {
        $s = $state === 'COMPLETE' ? 'SETTLED' : (in_array($state, ['FAILED', 'DENIED', 'CANCELLED', 'DISCARDED'], true) ? 'RELEASED' : 'IN_FLIGHT');
        DB::table('customer_transfer_reservations')->where('transfer_id', $id)->update(['state' => $s, 'closed_at' => in_array($s, ['SETTLED', 'RELEASED'], true) ? now() : null]);
        if ($state === 'COMPLETE') {
            $transfer = DB::table('customer_usdt_transfers')->where('id', $id)->first();
            DB::table('customer_wallet_balances')->where('account_id', $transfer->account_id)->where('network', $transfer->network)->where('wallet_id', $transfer->wallet_id)->delete();
        }
    }

    private function expire(string $accountId): void
    {
        DB::transaction(function () use ($accountId): void {
            $ids = DB::table('customer_transfer_reservations')->where('account_id', $accountId)->where('state', 'HELD')->where('expires_at', '<=', now())->pluck('transfer_id');
            foreach ($ids as $id) {
                if (DB::table('customer_usdt_transfers')->where('id', $id)->where('state', 'DRAFT')->whereNull('submitted_at')->update(['state' => 'DISCARDED', 'updated_at' => now()]) === 1) {
                    $this->close($id, 'DISCARDED');
                }
            }
        });
    }

    private function validate(mixed $tx, object $row): void
    {
        $definition = $this->wallets->network($row->network);
        abort_unless(is_array($tx) && Str::isUuid($tx['id'] ?? null) && ($tx['walletId'] ?? null) === $row->wallet_id && ($tx['blockchain'] ?? null) === $definition['code'] && ($tx['operation'] ?? null) === 'TRANSFER' && ($tx['transactionType'] ?? null) === 'OUTBOUND' && strtolower($tx['sourceAddress'] ?? '') === $row->source_address && strtolower($tx['destinationAddress'] ?? '') === $row->destination && ($tx['tokenId'] ?? null) === $row->token_id && ($tx['refId'] ?? null) === $row->id && $this->amount($tx['amounts'][0] ?? null) === $this->amount((string) $row->amount), 502, 'Circle devolvió una operación distinta.');
        abort_unless(in_array($tx['state'] ?? null, ['INITIATED', 'QUEUED', 'PENDING_RISK_SCREENING', 'SENT', 'CONFIRMED', 'COMPLETE', 'FAILED', 'DENIED', 'CANCELLED'], true), 502);
    }

    private function availableBalance(string $accountId, string $network, string $walletId, string $amount, ?string $excludedTransferId = null): object
    {
        $definition = $this->wallets->network($network);
        $balance = DB::table('customer_wallet_balances')->where('account_id', $accountId)->where('network', $network)->where('wallet_id', $walletId)->lockForUpdate()->first();
        abort_unless($balance && $balance->token_id && $balance->checked_at && CarbonImmutable::parse($balance->checked_at)->isAfter(now()->subMinutes(15)), 409, 'Actualiza saldo y cotización antes de continuar.');
        abort_unless($balance->amount !== null, 409, 'No se pudo verificar el saldo disponible.');
        $available = $this->units((string) $balance->amount);
        $reservations = DB::table('customer_transfer_reservations')->where('account_id', $accountId)->where('network', $definition['code'])->whereIn('state', ['HELD', 'IN_FLIGHT'])
            ->when($excludedTransferId, fn (Builder $query): Builder => $query->where('transfer_id', '!=', $excludedTransferId))->pluck('amount');
        foreach ($reservations as $reserved) {
            $available -= $this->units((string) $reserved);
        }
        abort_unless($available >= $this->units($amount) + 1000000, 409, 'El saldo disponible debe conservar al menos 1 '.$definition['asset'].' después del envío.');
        abort_unless(is_string($balance->eth_amount) && ! preg_match('/^0(?:[.]0+)?$/D', $balance->eth_amount), 409, 'Necesitas ETH en esta red para pagar la comisión.');

        return $balance;
    }

    private function requireEnabledPair(string $pair): void
    {
        abort_unless(DB::table('feria_asset_networks')->where('id', $pair)->where('state', 'enabled')->lockForUpdate()->first(), 409, 'Los envíos de este activo en esta red están pausados.');
    }

    private function units(string $value): int
    {
        [$whole, $fraction] = array_pad(explode('.', $this->amount($value), 2), 2, '');
        $units = ltrim($whole.str_pad($fraction, 6, '0'), '0') ?: '0';
        abort_if(strlen($units) > 18, 422, 'El importe supera el rango permitido.');

        return (int) $units;
    }

    private function amount(mixed $v): string
    {
        abort_unless(is_string($v) && preg_match('/^(0|[1-9][0-9]{0,29})([.][0-9]{1,6})?$/D', $v), 422, 'Importe inválido.');
        [$a,$b] = array_pad(explode('.', $v, 2), 2, '');
        $b = rtrim($b, '0');

        return $b === '' ? $a : $a.'.'.$b;
    }
}
