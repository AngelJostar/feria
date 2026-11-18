<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class FeriaGasTreasuryScreenParityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_gas_treasury_matches_the_original_screen_structure(): void
    {
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);

        $this->actingAs($admin)->withSession(['account_version' => 1])->get('/administracion/tesoreria-comisiones')
            ->assertOk()
            ->assertSeeInOrder([
                'Administración', 'Reservas de envíos', 'Costos operativos', 'Cerrar sesión',
                'OPERACIÓN DE FERIA', 'Tesorería de comisiones',
                'Prepara el ETH de Feria para cubrir comisiones en Ethereum y Base.',
                'Actualizar registros',
                'Preparación de tesorería · adelantos automáticos desactivados.',
                'Ethereum Mainnet', 'ETH operativo · red 1', 'Por preparar',
                'Prepara la billetera de esta red', 'Crear tesorería de Ethereum',
                'Límites operativos', 'En pausa', 'Sin definir',
                'Base Mainnet', 'ETH operativo · red 8453',
                'Crear tesorería de Base',
                'Aún no hay eventos registrados',
            ])
            ->assertDontSee('Cambiar cuenta')
            ->assertDontSee('Pruebas de envío')
            ->assertDontSee('Adelantos deshabilitados');
    }
}
