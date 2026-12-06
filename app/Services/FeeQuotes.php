<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class FeeQuotes
{
    public function __construct(private CircleProvisioning $circle, private CustomerWallets $wallets) {}

    public function create(string $accountId, array $data): object
    {
        $network = $this->wallets->network($data['network']);
        $amount = $this->amount($data['amount']);
        $destination = strtolower($data['destination']);
        $existing = $this->existingQuote($data['id'], $accountId, $data['network'], $destination, $amount);
        if ($existing) {
            return $existing;
        }
        abort_if($destination === $network['contract'] || preg_match('/^0x0{40}$/', $destination), 422, 'La dirección de destino no es válida.');
        $wallet = $this->wallets->verify($accountId, $data['network']);
        abort_if(strtolower($wallet->address) === $destination, 422, 'El destino debe ser diferente de tu billetera.');
        $balance = DB::table('customer_wallet_balances')->where('account_id', $accountId)->where('network', $data['network'])->where('wallet_id', $wallet->wallet_id)->first();
        abort_unless($balance && $balance->checked_at && CarbonImmutable::parse($balance->checked_at)->isAfter(now()->subMinutes(15)) && $balance->token_id, 409, 'Actualiza el saldo antes de cotizar.');
        abort_unless($balance->amount !== null && $this->compare((string) $balance->amount, $amount) >= 0, 409, 'Saldo insuficiente para este importe.');
        abort_unless(is_string($balance->eth_amount) && ! preg_match('/^0(?:[.]0+)?$/D', $balance->eth_amount), 409, 'Necesitas ETH en esta red para pagar la comisión.');
        abort_unless(DB::table('feria_asset_networks')->where('id', $network['pair'])->where('state', 'enabled')->exists(), 409, 'Esta combinación todavía no está habilitada para envíos.');

        $valid = $this->circle->request('/transactions/validateAddress', ['address' => $destination, 'blockchain' => $network['code']]);
        abort_unless(($valid['isValid'] ?? false) === true, 422, 'Circle no reconoce el destino para la red seleccionada.');
        $estimate = $this->circle->request('/transactions/transfer/estimateFee', [
            'walletId' => $wallet->wallet_id, 'destinationAddress' => $destination, 'tokenId' => $balance->token_id, 'amounts' => [$amount],
        ]);
        $fee = $this->eth($estimate['medium']['networkFee'] ?? null);
        $observed = now();
        $evidence = ['provider' => 'Circle', 'level' => 'MEDIUM', 'balanceCheckedAt' => (string) $balance->checked_at, 'policy' => 'INDICATIVE_V1'];
        try {
            DB::table('feria_fee_quotes')->insert([
                'id' => $data['id'], 'account_id' => $accountId, 'network' => $data['network'], 'wallet_id' => $wallet->wallet_id,
                'destination' => $destination, 'amount' => $amount, 'network_fee_eth' => $fee, 'buffered_fee_eth' => $fee,
                'state' => 'READY', 'automatic_advances' => false, 'observed_at' => $observed, 'expires_at' => $observed->copy()->addMinutes(2),
                'evidence_json' => json_encode($evidence, JSON_THROW_ON_ERROR),
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            return $this->existingQuote($data['id'], $accountId, $data['network'], $destination, $amount) ?? throw $exception;
        }

        return DB::table('feria_fee_quotes')->where('id', $data['id'])->first();
    }

    public function list(string $accountId): array
    {
        return DB::table('feria_fee_quotes')->where('account_id', $accountId)->orderByDesc('observed_at')->limit(20)->get()->map(function ($row): object {
            if ($row->state === 'READY' && CarbonImmutable::parse($row->expires_at)->isPast()) {
                $row->state = 'EXPIRED';
            }

            return $row;
        })->all();
    }

    private function existingQuote(string $id, string $accountId, string $network, string $destination, string $amount): ?object
    {
        $quote = DB::table('feria_fee_quotes')->where('id', $id)->first();
        if ($quote) {
            abort_unless($quote->account_id === $accountId && $quote->network === $network && $quote->destination === $destination && $this->amount((string) $quote->amount) === $amount, 409, 'La referencia corresponde a otra cotización.');
        }

        return $quote;
    }

    private function amount(mixed $value): string
    {
        abort_unless(is_string($value) && preg_match('/^(0|[1-9][0-9]{0,29})([.][0-9]{1,6})?$/D', $value), 422, 'Usa hasta 6 decimales.');
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $fraction = rtrim($fraction, '0');
        $result = $fraction === '' ? $whole : $whole.'.'.$fraction;
        abort_if($this->compare($result, '0.00001') < 0 || $this->compare($result, '2000') > 0, 422, 'Usa entre 0.00001 y 2,000 unidades.');

        return $result;
    }

    private function eth(mixed $value): string
    {
        abort_unless(is_string($value) && preg_match('/^(0|[1-9][0-9]{0,29})([.][0-9]{1,18})?$/D', $value), 502, 'El proveedor no devolvió una comisión válida.');

        return $value;
    }

    private function compare(string $a, string $b): int
    {
        return $this->units($a, 6) <=> $this->units($b, 6);
    }

    private function units(string $value, int $decimals): int
    {
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $raw = ltrim($whole.str_pad($fraction, $decimals, '0'), '0') ?: '0';
        abort_if(strlen($raw) > 18, 422, 'El importe supera el rango permitido.');

        return (int) $raw;
    }
}
