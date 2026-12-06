<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class CustomerWallets
{
    public const NETWORKS = [
        'base-mainnet' => ['table' => 'mainnet', 'code' => 'BASE', 'asset' => 'USDC', 'name' => 'Base Mainnet', 'contract' => '0x833589fcd6edb6e08f4c7c32d4f71b54bda02913', 'pair' => 'usdc-base-mainnet'],
        'ethereum-mainnet' => ['table' => 'usdt', 'code' => 'ETH', 'asset' => 'USDT', 'name' => 'Ethereum Mainnet', 'contract' => '0xdac17f958d2ee523a2206206994597c13d831ec7', 'pair' => 'usdt-ethereum-mainnet'],
    ];

    public function network(string $network): array
    {
        abort_unless(isset(self::NETWORKS[$network]), 422, 'Red no admitida.');

        return self::NETWORKS[$network];
    }

    public function grant(string $accountId, string $network): ?object
    {
        $n = $this->network($network);

        return DB::table('customer_'.$n['table'].'_accounts')->where('account_id', $accountId)->first();
    }

    public function __construct(private CircleProvisioning $circle, private CustomerWalletProvisioning $provisioning) {}

    private function api(string $path): array
    {
        return $this->circle->request($path);
    }

    public function verify(string $accountId, string $network): object
    {
        $n = $this->network($network);
        $grant = $this->grant($accountId, $network);
        abort_unless($grant, 409, 'Tu billetera todavía no está disponible. Feria se encarga de prepararla automáticamente.');
        $w = $this->api('/wallets/'.$grant->wallet_id)['wallet'] ?? null;
        abort_unless(is_array($w) && ($w['id'] ?? null) === $grant->wallet_id && ($w['blockchain'] ?? null) === $n['code'] && ($w['state'] ?? null) === 'LIVE' && ($w['custodyType'] ?? null) === 'DEVELOPER' && ($w['accountType'] ?? null) === 'EOA' && ($w['walletSetId'] ?? null) === $grant->wallet_set_id && ($w['refId'] ?? null) === $grant->ref_id && is_string($w['address'] ?? null) && preg_match('/^0x[a-fA-F0-9]{40}$/D', $w['address']) && strtolower($w['address']) === strtolower($grant->address), 502, 'La billetera no coincide con la cuenta y red registradas.');

        return $grant;
    }

    public function providerBalances(string $walletId, string $network): array
    {
        $n = $this->network($network);
        $data = $this->api('/wallets/'.$walletId.'/balances');
        $balances = $data['tokenBalances'] ?? null;
        abort_unless(is_array($balances), 502, 'No se pudieron verificar los saldos.');
        $amount = null;
        $eth = null;
        $tokenId = null;
        foreach ($balances as $item) {
            $t = $item['token'] ?? [];
            $raw = $item['amount'] ?? null;
            if (($t['blockchain'] ?? null) !== $n['code']) {
                continue;
            }
            $native = ($t['isNative'] ?? null) === true && ($t['decimals'] ?? null) === 18;
            $stable = ($t['isNative'] ?? null) === false && ($t['decimals'] ?? null) === 6 && ($t['standard'] ?? null) === 'ERC20' && strtolower($t['tokenAddress'] ?? '') === $n['contract'];
            if (! $native && ! $stable) {
                continue;
            }
            abort_unless(is_string($raw) && preg_match('/^(0|[1-9][0-9]{0,29})([.][0-9]{1,18})?$/D', $raw), 502, 'El proveedor devolvió un importe no válido.');
            if ($native) {
                abort_unless($eth === null, 502, 'Saldo duplicado en la respuesta del proveedor.');
                $eth = $raw;
            }
            if ($stable) {
                abort_unless($amount === null, 502, 'Saldo duplicado en la respuesta del proveedor.');
                $amount = $raw;
                $tokenId = is_string($t['id'] ?? null) ? $t['id'] : null;
            }
        }

        return ['amount' => $amount, 'eth_amount' => $eth, 'token_id' => $tokenId];
    }

    public function refresh(string $accountId, string $network): void
    {
        $grant = $this->verify($accountId, $network);
        $balance = $this->providerBalances($grant->wallet_id, $network);
        DB::table('customer_wallet_balances')->updateOrInsert(['account_id' => $accountId, 'network' => $network], ['wallet_id' => $grant->wallet_id, 'amount' => $balance['amount'], 'eth_amount' => $balance['eth_amount'], 'token_id' => $balance['token_id'], 'checked_at' => now()]);
    }

    public function snapshot(string $accountId, string $network): array
    {
        $n = $this->network($network);
        $w = $this->grant($accountId, $network);
        $balance = $w ? DB::table('customer_wallet_balances')->where('account_id', $accountId)->where('network', $network)->where('wallet_id', $w->wallet_id)->first(['amount', 'eth_amount', 'checked_at']) : null;
        $history = $w ? DB::table('customer_'.$n['table'].'_history')->where('account_id', $accountId)->orderByDesc('created_at')->orderByDesc('circle_id')->limit(50)->get(['circle_id', 'asset', 'direction', 'amount', 'state', 'tx_hash', 'created_at']) : [];

        $configured = $this->provisioning->configured();
        $state = 'ready';
        if (! $w) {
            $state = $this->provisioning->reviewRequired($accountId, $network)
                ? 'review'
                : ($configured ? 'pending' : 'unavailable');
        }
        $message = match ($state) {
            'pending' => 'Estamos preparando tu billetera automáticamente. No necesitas activarla.',
            'review' => 'Estamos revisando la preparación de tu billetera. No necesitas activarla ni repetir la solicitud.',
            'unavailable' => 'El servicio de billeteras todavía no está disponible. Feria la preparará automáticamente cuando esté listo.',
            default => null,
        };
        $sendEnabled = $w && $configured && DB::table('feria_asset_networks')->where('id', $n['pair'])->where('state', 'enabled')->exists();

        return [
            'onboarding' => $state, 'onboardingMessage' => $message,
            'capabilities' => ['receive' => (bool) $w, 'send' => $sendEnabled],
            'network' => $network, 'networkName' => $n['name'], 'asset' => $n['asset'],
            'linked' => (bool) $w, 'wallet' => $w ? ['address' => $w->address] : null,
            'balance' => $balance, 'history' => $history,
        ];
    }
}
