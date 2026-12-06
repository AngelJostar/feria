<?php

namespace App\Console\Commands;

use App\Services\CustomerMxDollarWallets;
use App\Services\MxDollarChain;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

#[Signature('feria:mx-dollar-verify-deployment {contract : Dirección pública del nuevo contrato MX$} {--deployment-block= : Bloque de creación confirmado en la red configurada}')]
#[Description('Verifica el contrato MX$ y muestra su configuración; no modifica el entorno ni envía transacciones')]
class VerifyMxDollarDeployment extends Command
{
    public function handle(MxDollarChain $chain): int
    {
        $original = config('mx-dollar.contract_address');
        $block = filter_var($this->option('deployment-block'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($block === false) {
            $this->error('Indica un bloque de despliegue válido.');

            return self::FAILURE;
        }

        try {
            config(['mx-dollar.contract_address' => $this->argument('contract')]);
            $contract = CustomerMxDollarWallets::contractAddress();
            if ($contract === null) {
                throw new RuntimeException('Indica la dirección de MX$; el contrato anterior MXNT no es válido.');
            }
            $snapshot = $chain->snapshot();
            if (! $snapshot['available'] || $snapshot['blockNumber'] < $block || $snapshot['adminAddress'] !== MxDollarChain::TREASURY) {
                throw new RuntimeException('No se confirmó el contrato MX$ con la cuenta administradora de Feria y 12 bloques de confirmación.');
            }
            [$code, $previousCode, $symbol] = $chain->rpc([
                ['eth_getCode', [$contract, '0x'.dechex($block)]],
                ['eth_getCode', [$contract, '0x'.dechex($block - 1)]],
                ['eth_call', [['to' => $contract, 'data' => '0x95d89b41'], '0x'.dechex($snapshot['blockNumber'])]],
            ]);
            $encodedSymbol = '0x'.str_pad('20', 64, '0', STR_PAD_LEFT).str_pad('3', 64, '0', STR_PAD_LEFT).str_pad(bin2hex('MX$'), 64, '0');
            if (! is_string($code) || strtolower($code) !== strtolower($chain->artifact()['deployedBytecode']) || $previousCode !== '0x' || ! is_string($symbol) || strtolower($symbol) !== $encodedSymbol) {
                throw new RuntimeException('El símbolo, el contrato o el bloque de creación no coinciden con MX$.');
            }

            $this->info('MX$ verificado en '.config('mx-dollar.network_name').'. Configuración para esta instalación:');
            $this->line('MX_DOLLAR_CHAIN_ID='.config('mx-dollar.chain_id'));
            $this->line('MX_DOLLAR_CONTRACT_ADDRESS='.$contract);
            $this->line('MX_DOLLAR_DEPLOYMENT_BLOCK='.$block);
            $this->comment('No se modificó .env ni se enviaron transacciones.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception instanceof RuntimeException ? $exception->getMessage() : 'No se pudo verificar el despliegue de MX$. Intenta nuevamente.');

            return self::FAILURE;
        } finally {
            config(['mx-dollar.contract_address' => $original]);
        }
    }
}
