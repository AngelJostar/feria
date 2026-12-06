<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Process\Process;

class CustomerMxDollarWallets
{
    public const NETWORK = 'base-sepolia';

    public const CHAIN_ID = 84532;

    public const LEGACY_CONTRACT_ADDRESS = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';

    public static function contractAddress(): ?string
    {
        $address = config('mx-dollar.contract_address');
        if (! is_string($address) || ! preg_match('/^0x[0-9a-fA-F]{40}$/D', $address)
            || strtolower($address) === '0x'.str_repeat('0', 40)
            || (config('mx-dollar.chain_id') === 84532 && strtolower($address) === self::LEGACY_CONTRACT_ADDRESS)
            || ! in_array(config('mx-dollar.chain_id'), [8453, 84532], true)) {
            return null;
        }

        return strtolower($address);
    }

    public function provision(string $accountId): string
    {
        if (! $this->networkConfigured()) {
            throw new RuntimeException('La billetera MX$ solo puede prepararse para el contrato de prueba en Base Sepolia.');
        }

        return DB::transaction(function () use ($accountId): string {
            $account = DB::table('demo_accounts')->where('id', $accountId)->lockForUpdate()->first(['id', 'role']);
            if (! $account || $account->role !== 'USER') {
                throw new RuntimeException('La cuenta debe ser un cliente registrado de Feria.');
            }

            $existing = DB::table('customer_mx_dollar_wallets')->where('account_id', $accountId)->where('network', self::NETWORK)->first(['address', 'chain_id']);
            if ($existing) {
                if ((int) $existing->chain_id !== self::CHAIN_ID || ! $this->validAddress($existing->address)) {
                    throw new RuntimeException('La billetera registrada requiere revisión. No se reemplazó su clave.');
                }

                return $existing->address;
            }

            $keyOptions = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp256k1'];
            if (config('mx-dollar.openssl_config')) {
                $keyOptions['config'] = config('mx-dollar.openssl_config');
            }
            $key = openssl_pkey_new($keyOptions);
            $details = $key ? openssl_pkey_get_details($key) : false;
            if (! $details || ! isset($details['ec']['d'], $details['ec']['x'], $details['ec']['y'])) {
                throw new RuntimeException('No se pudo generar la billetera de prueba de forma segura.');
            }

            $publicKey = '04'.bin2hex(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)).bin2hex(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT));
            $address = $this->addressFromPublicKey($publicKey);
            $privateKey = bin2hex(str_pad($details['ec']['d'], 32, "\0", STR_PAD_LEFT));

            DB::table('customer_mx_dollar_wallets')->insert([
                'account_id' => $accountId,
                'network' => self::NETWORK,
                'chain_id' => self::CHAIN_ID,
                'address' => $address,
                'encrypted_private_key' => Crypt::encryptString($privateKey),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $address;
        });
    }

    /**
     * @return array{network: string, networkName: string, asset: string, chainId: int, contractAddress: ?string, linked: bool, address: ?string, amount: ?string, checkedAt: ?string, testnet: bool, capabilities: array{receive: bool, send: bool}}
     */
    public function snapshot(string $accountId, bool $refresh = false): array
    {
        $result = [
            'network' => config('mx-dollar.network'), 'networkName' => config('mx-dollar.network_name'), 'asset' => 'MX$',
            'chainId' => config('mx-dollar.chain_id'), 'contractAddress' => self::contractAddress(),
            'linked' => false, 'address' => null, 'amount' => null, 'checkedAt' => null,
            'testnet' => config('mx-dollar.chain_id') === 84532, 'capabilities' => ['receive' => false, 'send' => false],
        ];
        if (! $this->configured()) {
            return $result;
        }

        $wallet = DB::table('customer_mx_dollar_wallets')
            ->where('account_id', $accountId)->where('network', self::NETWORK)->where('chain_id', self::CHAIN_ID)
            ->first(['address', 'amount', 'checked_at', 'balance_contract_address']);
        if (! $wallet || ! $this->validAddress($wallet->address)) {
            return $result;
        }

        $result['linked'] = true;
        $result['address'] = $wallet->address;
        $checkedAt = $wallet->checked_at ? CarbonImmutable::parse($wallet->checked_at) : null;
        if (! $refresh && $wallet->balance_contract_address === self::contractAddress() && $wallet->amount !== null && $checkedAt && $checkedAt->betweenIncluded(now()->subSeconds(10), now())) {
            $result['amount'] = $wallet->amount;
            $result['checkedAt'] = $checkedAt->toISOString();
            $result['capabilities']['receive'] = true;

            return $result;
        }

        $amount = $this->readAmount($wallet->address);
        $checkedAt = $amount !== null ? now() : null;
        DB::table('customer_mx_dollar_wallets')->where('account_id', $accountId)->where('network', self::NETWORK)
            ->where('address', $wallet->address)->update(['amount' => $amount, 'checked_at' => $checkedAt, 'balance_contract_address' => self::contractAddress(), 'updated_at' => now()]);
        $result['amount'] = $amount;
        $result['checkedAt'] = $checkedAt?->toISOString();
        $result['capabilities']['receive'] = $amount !== null;

        return $result;
    }

    private function configured(): bool
    {
        return $this->networkConfigured() && self::contractAddress() !== null;
    }

    private function networkConfigured(): bool
    {
        return config('mx-dollar.network') === self::NETWORK
            && config('mx-dollar.chain_id') === self::CHAIN_ID
            && config('mx-dollar.decimals') === 6
            && config('mx-dollar.rpc_url') === 'https://sepolia.base.org';
    }

    private function validAddress(string $address): bool
    {
        return preg_match('/^0x[0-9a-fA-F]{40}$/D', $address) === 1 && $address !== '0x'.str_repeat('0', 40);
    }

    private function addressFromPublicKey(string $publicKey): string
    {
        $process = new Process([config('feria.node_binary', 'node'), resource_path('contracts/scripts/public-key-address.mjs')], base_path(), null, $publicKey, 10);
        try {
            $process->run();
        } catch (\Throwable) {
            throw new RuntimeException('No se pudo derivar la dirección pública. Revisa Node.js en el servidor.');
        }

        $address = trim($process->getOutput());
        if (! $process->isSuccessful() || ! $this->validAddress($address)) {
            throw new RuntimeException('No se pudo derivar una dirección válida para la billetera de prueba.');
        }

        return $address;
    }

    private function readAmount(string $address): ?string
    {
        $calls = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'eth_chainId', 'params' => []],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'eth_getCode', 'params' => [self::contractAddress(), 'latest']],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'eth_call', 'params' => [['to' => self::contractAddress(), 'data' => '0x313ce567'], 'latest']],
            ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'eth_call', 'params' => [['to' => self::contractAddress(), 'data' => '0x70a08231'.str_pad(substr(strtolower($address), 2), 64, '0', STR_PAD_LEFT)], 'latest']],
        ];
        try {
            $response = Http::acceptJson()->connectTimeout(3)->timeout(6)->post(config('mx-dollar.rpc_url'), $calls);
        } catch (ConnectionException) {
            return null;
        }
        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || ! array_is_list($body) || count($body) !== count($calls)) {
            return null;
        }

        $results = [];
        foreach ($body as $item) {
            if (! is_array($item) || ($item['jsonrpc'] ?? null) !== '2.0' || ! isset($item['id'], $item['result'])
                || ! is_int($item['id']) || $item['id'] < 1 || $item['id'] > 4 || isset($item['error'])
                || isset($results[$item['id']]) || ! is_string($item['result'])) {
                return null;
            }
            $results[$item['id']] = strtolower($item['result']);
        }

        $artifactPath = resource_path('contracts/artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json');
        $artifact = is_file($artifactPath) ? json_decode(file_get_contents($artifactPath), true) : null;
        $runtime = is_array($artifact) ? ($artifact['deployedBytecode'] ?? null) : null;
        if ($results[1] !== '0x14a34' || ! is_string($runtime) || strlen($runtime) < 4 || $results[2] !== strtolower($runtime)
            || $results[3] !== '0x'.str_pad('6', 64, '0', STR_PAD_LEFT)
            || ! preg_match('/^0x[0-9a-f]{64}$/D', $results[4])) {
            return null;
        }

        return $this->formatAmount(substr($results[4], 2));
    }

    private function formatAmount(string $hex): string
    {
        $decimal = '0';
        foreach (str_split($hex) as $digit) {
            $carry = hexdec($digit);
            $next = '';
            for ($index = strlen($decimal) - 1; $index >= 0; $index--) {
                $value = ((int) $decimal[$index]) * 16 + $carry;
                $next = ($value % 10).$next;
                $carry = intdiv($value, 10);
            }
            $decimal = ($carry > 0 ? (string) $carry : '').$next;
        }
        $decimal = str_pad($decimal, 7, '0', STR_PAD_LEFT);
        $amount = substr($decimal, 0, -6).'.'.substr($decimal, -6);

        return rtrim(rtrim($amount, '0'), '.');
    }
}
