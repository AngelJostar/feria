<?php

namespace App\Console\Commands;

use App\Models\FeriaAccount;
use App\Services\CustomerMxDollarWallets;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('feria:mx-dollar-wallet {username : Usuario cliente de Feria} {--create : Preparar su billetera de prueba si todavía no existe} {--refresh : Consultar nuevamente el saldo en la red configurada}')]
#[Description('Consulta o prepara una billetera MX$ de prueba; nunca exporta claves ni envía fondos')]
class ProvisionMxDollarWallet extends Command
{
    public function handle(CustomerMxDollarWallets $wallets): int
    {
        $account = FeriaAccount::query()->where('username', $this->argument('username'))->where('role', 'USER')->first(['id', 'name', 'username']);
        if (! $account) {
            $this->error('No encontramos ese usuario cliente.');

            return self::FAILURE;
        }

        if ($this->option('create')) {
            try {
                $wallets->provision($account->id);
            } catch (RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
        }

        $snapshot = $wallets->snapshot($account->id, (bool) $this->option('refresh'));
        $this->table(['Dato', 'Valor'], [
            ['Usuario', $account->username], ['Nombre', $account->name],
            ['Red', $snapshot['networkName'].' ('.$snapshot['chainId'].')'.($snapshot['testnet'] ? ' · Pruebas' : '')], ['Contrato MX$', $snapshot['contractAddress']],
            ['Dirección', $snapshot['address'] ?? 'Sin preparar'], ['Saldo MX$', $snapshot['amount'] ?? 'Sin verificar'],
        ]);

        return self::SUCCESS;
    }
}
