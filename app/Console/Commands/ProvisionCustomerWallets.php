<?php

namespace App\Console\Commands;

use App\Services\CustomerWalletProvisioning;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('feria:provision-wallets')]
#[Description('Encola las billeteras pendientes de las cuentas cliente de Feria')]
class ProvisionCustomerWallets extends Command
{
    public function handle(CustomerWalletProvisioning $provisioning): int
    {
        if (! $provisioning->configured()) {
            $this->warn('Circle Mainnet todavía no está configurado. No se crearon billeteras.');

            return self::SUCCESS;
        }

        $count = $provisioning->dispatchMissing();
        $this->info($count.' cuentas con billeteras pendientes revisadas para preparación automática.');

        return self::SUCCESS;
    }
}
