<?php

namespace App\Console\Commands;

use App\Services\MxDollarAdministration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('feria:mx-dollar-sync {--cycles=1 : Ciclos de cinco rangos (200 bloques Sepolia, 5000 Mainnet; máximo 200 ciclos)}')]
#[Description('Sincroniza eventos confirmados de MX$ en la red configurada sin firmar ni enviar transacciones')]
class SyncMxDollarAdministration extends Command
{
    public function handle(MxDollarAdministration $administration): int
    {
        $cycles = filter_var($this->option('cycles'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
        if ($cycles === false) {
            $this->error('cycles debe estar entre 1 y 200.');

            return self::FAILURE;
        }
        for ($cycle = 0; $cycle < $cycles; $cycle++) {
            $result = $administration->synchronize();
            $index = $result['indexing'];
            if (! $result['chain']['available'] || ! $index['configured'] || $result['syncError']) {
                $this->error($result['syncError'] ?? $result['chain']['error'] ?? 'Falta configurar el bloque de despliegue.');

                return self::FAILURE;
            }
            $this->line('Siguiente bloque: '.$index['nextBlock'].' · Objetivo confirmado: '.$index['confirmedBlock']);
            if ($index['complete']) {
                $this->info('Historial MX$ actualizado. Emitido: '.$index['issued'].' · Retirado: '.$index['burned']);

                return self::SUCCESS;
            }
        }
        $this->info('Progreso guardado. Ejecuta nuevamente el comando para continuar.');

        return self::SUCCESS;
    }
}
