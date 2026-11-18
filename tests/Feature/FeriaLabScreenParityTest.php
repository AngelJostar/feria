<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Database\Seeders\FeriaCatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class FeriaLabScreenParityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_laboratory_matches_the_original_screen_structure(): void
    {
        $this->seed(FeriaCatalogSeeder::class);
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN', 'name' => 'Gerente General']);

        $this->actingAs($admin)->withSession(['account_version' => 1])->get('/administracion/laboratorio')
            ->assertOk()
            ->assertSeeInOrder([
                'Laboratorio de pruebas', 'Administración', 'GG', 'Cerrar sesión',
                'Billeteras, transferencias y control de saldos.',
                'Mis negocios', 'Activos y redes', 'Costos operativos', 'Tesorería de comisiones',
                'Bitcoin · conexión', 'Cambiar cuenta', 'Mainnet · tesorería', 'Billetera Mainnet',
                'Actualizar', 'Crear usuario', 'Operaciones', 'Usuarios y billeteras',
                'Movimientos', 'Conexión blockchain', 'Fondos ficticios · USDC_SIM.',
                'Tu primera prueba, lista en un minuto', 'Cargar escenario de prueba',
                'Saldo total de usuarios', 'Disponible para operar', 'Reservado en retiros',
                'Usuarios con billetera', 'Circle · Base Sepolia',
            ])
            ->assertDontSee('No se envían tokens a ninguna red.');
    }
}
