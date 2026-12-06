<?php

namespace App\Services;

use Brick\Math\BigInteger;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

class MxDollarChain
{
    public const TREASURY = '0x51b2f492dd67862b6a206e71c0b787feea4cb933';

    public const TRANSFER = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    public const ZERO = '0x0000000000000000000000000000000000000000';

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        $configured = CustomerMxDollarWallets::contractAddress() !== null;
        $unknown = ['configured' => $configured, 'available' => false, 'error' => $configured ? 'No se pudo verificar '.config('mx-dollar.network_name').'. Intenta actualizar.' : 'El contrato MX$ está pendiente de despliegue y configuración.', 'blockNumber' => null, 'blockHash' => null, 'supply' => null, 'treasuryBalance' => null, 'circulating' => null, 'paused' => null, 'adminAddress' => null];
        try {
            $this->assertConfiguration();
            [$chain, $head] = $this->rpc([['eth_chainId', []], ['eth_blockNumber', []]]);
            if ($chain !== '0x'.dechex(config('mx-dollar.chain_id'))) {
                throw new RuntimeException('Red inesperada.');
            }
            $block = max(0, $this->number($head) - 12);
            $tag = '0x'.dechex($block);
            $contract = CustomerMxDollarWallets::contractAddress();
            $calls = [['eth_getCode', [$contract, $tag]], ['eth_getBlockByNumber', [$tag, false]]];
            foreach (['0x313ce567', '0x18160ddd', '0x70a08231'.str_pad(substr(self::TREASURY, 2), 64, '0', STR_PAD_LEFT), '0x5c975abb', '0x84ef8ffc'] as $data) {
                $calls[] = ['eth_call', [['to' => $contract, 'data' => $data], $tag]];
            }
            [$runtime, $header, $decimals, $supplyHex, $balanceHex, $paused, $admin] = $this->rpc($calls);
            $artifact = $this->artifact();
            if (! is_string($runtime) || strtolower($runtime) !== strtolower($artifact['deployedBytecode']) || $this->word($decimals) !== '6') {
                throw new RuntimeException('Contrato inesperado.');
            }
            $hash = $this->blockHash($header, $block);
            $supply = $this->word($supplyHex);
            $balance = $this->word($balanceHex);
            $outside = BigInteger::of($supply)->minus($balance);
            if ($outside->isNegative() || ! in_array($this->word($paused), ['0', '1'], true) || ! is_string($admin) || ! preg_match('/^0x0{24}[a-fA-F0-9]{40}$/D', $admin)) {
                throw new RuntimeException('Estado de contrato inválido.');
            }

            return ['configured' => true, 'available' => true, 'error' => null, 'blockNumber' => $block, 'blockHash' => $hash, 'supply' => self::amount($supply), 'treasuryBalance' => self::amount($balance), 'circulating' => self::amount((string) $outside), 'paused' => $this->word($paused) === '1', 'adminAddress' => '0x'.strtolower(substr($admin, -40))];
        } catch (Throwable) {
            return $unknown;
        }
    }

    /** @return array{contractName: string, sourceName: string, bytecode: string, abi: array, deployedBytecode: string, linkReferences: object, deployedLinkReferences: object} */
    public function artifact(): array
    {
        $name = match (config('mx-dollar.chain_id')) {
            8453 => 'MXDollar',
            84532 => 'MXDollarTestnet',
            default => throw new RuntimeException('La red de MX$ no está admitida.'),
        };
        $path = resource_path('contracts/artifacts/src/'.$name.'.sol/'.$name.'.json');
        $artifact = is_file($path) ? json_decode(file_get_contents($path), true) : null;
        if (! is_array($artifact) || ($artifact['contractName'] ?? null) !== $name || ($artifact['sourceName'] ?? null) !== 'src/'.$name.'.sol' || ! is_string($artifact['bytecode'] ?? null) || ! is_array($artifact['abi'] ?? null) || ! is_string($artifact['deployedBytecode'] ?? null) || strlen($artifact['deployedBytecode']) < 4) {
            throw new RuntimeException('No está disponible el contrato compilado de MX$.');
        }

        if (($artifact['linkReferences'] ?? null) !== [] || ($artifact['deployedLinkReferences'] ?? null) !== []) {
            throw new RuntimeException('El contrato MX$ contiene bibliotecas sin enlazar.');
        }

        return array_intersect_key($artifact, array_flip(['contractName', 'sourceName', 'bytecode', 'abi', 'deployedBytecode']))
            + ['linkReferences' => (object) [], 'deployedLinkReferences' => (object) []];
    }

    /** @param array<int, array{0: string, 1: array}> $calls
     * @return array<int, mixed>
     */
    public function rpc(array $calls): array
    {
        $this->assertConfiguration();
        foreach ($calls as [$method, $params]) {
            if (! in_array($method, ['eth_chainId', 'eth_blockNumber', 'eth_getCode', 'eth_call', 'eth_getLogs', 'eth_getBlockByNumber'], true)) {
                throw new RuntimeException('Solo se permiten consultas de blockchain.');
            }
        }
        if (config('mx-dollar.chain_id') === 8453 && array_filter($calls, fn (array $call): bool => $call[0] === 'eth_getLogs') !== []) {
            return $this->mainnetHistory($calls);
        }

        return $this->endpointRpc(config('mx-dollar.rpc_url'), $calls);
    }

    /** @param array<int, array{0: string, 1: array}> $calls
     * @return array<int, mixed>
     */
    private function endpointRpc(string $url, array $calls): array
    {
        $payload = [];
        foreach ($calls as $index => [$method, $params]) {
            if (! in_array($method, ['eth_chainId', 'eth_blockNumber', 'eth_getCode', 'eth_call', 'eth_getLogs', 'eth_getBlockByNumber'], true)) {
                throw new RuntimeException('Solo se permiten consultas de blockchain.');
            }
            $payload[] = ['jsonrpc' => '2.0', 'id' => $index + 1, 'method' => $method, 'params' => $params];
        }
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $httpResponse = Http::acceptJson()->connectTimeout(3)->timeout(8)->post($url, $payload);
            $response = $httpResponse->json();
            $rateLimited = $httpResponse->status() === 429;
            foreach (is_array($response) ? $response : [] as $item) {
                if (is_array($item) && ($item['error']['code'] ?? null) === -32007) {
                    $rateLimited = true;
                }
            }
            if (! $rateLimited || $attempt === 2) {
                $httpResponse->throw();
                break;
            }
            Sleep::for(1100)->milliseconds();
        }
        if (! is_array($response) || ! array_is_list($response) || count($response) !== count($payload)) {
            throw new RuntimeException('Respuesta incompleta de la red de MX$.');
        }
        $results = [];
        foreach ($response as $item) {
            $id = $item['id'] ?? null;
            if (! is_int($id) || $id < 1 || $id > count($payload) || ($item['jsonrpc'] ?? null) !== '2.0' || isset($item['error']) || ! array_key_exists('result', $item) || array_key_exists($id, $results)) {
                throw new RuntimeException('Respuesta inválida de la red de MX$.');
            }
            $results[$id] = $item['result'];
        }
        ksort($results);

        return array_values($results);
    }

    /** @param array<int, array{0: string, 1: array}> $calls
     * @return array<int, mixed>
     */
    private function mainnetHistory(array $calls): array
    {
        $logs = [];
        $reads = [];
        $blocks = [];
        foreach ($calls as $index => [$method, $params]) {
            if ($method !== 'eth_getLogs') {
                $reads[$index] = [$method, $params];

                continue;
            }
            $filter = $params[0] ?? [];
            $from = $this->number($filter['fromBlock'] ?? null);
            $to = $this->number($filter['toBlock'] ?? null);
            if ($from > $to || $to - $from > 4999 || ($filter['address'] ?? null) !== CustomerMxDollarWallets::contractAddress()
                || ($filter['topics'] ?? null) !== [self::TRANSFER] || isset($filter['blockHash'])) {
                throw new RuntimeException('Consulta de historial fuera del rango permitido.');
            }
            $logs[$index] = [$method, $params];
            $blocks[$to] = ['eth_getBlockByNumber', ['0x'.dechex($to), false]];
        }
        $checks = [['eth_chainId', []], ...array_values($blocks)];
        $publicResults = $this->endpointRpc('https://base-rpc.publicnode.com', [...$checks, ...array_values($logs)]);
        $primaryResults = $this->endpointRpc('https://mainnet.base.org', [...$checks, ...array_values($reads)]);
        if ($primaryResults[0] !== '0x2105' || $publicResults[0] !== '0x2105') {
            throw new RuntimeException('El proveedor del historial pertenece a otra red.');
        }
        foreach (array_keys($blocks) as $index => $block) {
            if ($this->blockHash($primaryResults[$index + 1], $block) !== $this->blockHash($publicResults[$index + 1], $block)) {
                throw new RuntimeException('Los proveedores no coinciden en el bloque del historial.');
            }
        }
        $results = [];
        foreach (array_keys($logs) as $index => $originalIndex) {
            $value = $publicResults[count($checks) + $index];
            if (! is_array($value) || ! array_is_list($value)) {
                throw new RuntimeException('El historial no contiene una lista de eventos.');
            }
            $results[$originalIndex] = $value;
        }
        foreach (array_keys($reads) as $index => $originalIndex) {
            $results[$originalIndex] = $primaryResults[count($checks) + $index];
        }
        ksort($results);

        return array_values($results);
    }

    public function number(mixed $hex): int
    {
        if (! is_string($hex) || ! preg_match('/^0x[0-9a-fA-F]{1,16}$/D', $hex)) {
            throw new RuntimeException('Número de bloque inválido.');
        }

        return BigInteger::fromBase(substr($hex, 2), 16)->toInt();
    }

    public function word(mixed $hex): string
    {
        if (! is_string($hex) || ! preg_match('/^0x[0-9a-fA-F]{64}$/D', $hex)) {
            throw new RuntimeException('Importe de blockchain inválido.');
        }

        return (string) BigInteger::fromBase(substr($hex, 2), 16);
    }

    public function blockHash(mixed $header, int $block): string
    {
        if (! is_array($header) || $this->number($header['number'] ?? null) !== $block || ! is_string($header['hash'] ?? null) || ! preg_match('/^0x[0-9a-fA-F]{64}$/D', $header['hash']) || $header['hash'] === '0x'.str_repeat('0', 64)) {
            throw new RuntimeException('Bloque no disponible.');
        }

        return strtolower($header['hash']);
    }

    public static function amount(string $units, int $decimals = 6): string
    {
        $digits = str_pad((string) BigInteger::of($units), $decimals + 1, '0', STR_PAD_LEFT);

        return rtrim(rtrim(substr($digits, 0, -$decimals).'.'.substr($digits, -$decimals), '0'), '.');
    }

    public static function units(string $amount, int $decimals = 6): string
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return (string) BigInteger::of($whole.str_pad($fraction, $decimals, '0'));
    }

    private function assertConfiguration(): void
    {
        $expected = match (config('mx-dollar.chain_id')) {
            8453 => ['base-mainnet', 'https://mainnet.base.org'],
            84532 => ['base-sepolia', 'https://sepolia.base.org'],
            default => null,
        };
        if ($expected === null || config('mx-dollar.network') !== $expected[0] || config('mx-dollar.rpc_url') !== $expected[1] || CustomerMxDollarWallets::contractAddress() === null || config('mx-dollar.decimals') !== 6) {
            throw new RuntimeException('La configuración de la red de MX$ no es válida.');
        }
    }
}
