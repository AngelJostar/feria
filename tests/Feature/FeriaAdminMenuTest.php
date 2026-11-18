<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class FeriaAdminMenuTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_administration_menu_matches_the_original_application(): void
    {
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $response = $this->actingAs($admin)->withSession(['account_version' => 1])->get('/administracion');

        $response->assertOk()
            ->assertSeeInOrder([
                'Cambiar cuenta', 'Pruebas de envío', 'Billetera · Mainnet', 'Negocios', 'Activos y redes',
                'Costos operativos', 'Seguridad operativa', 'Tesorería de comisiones', 'Laboratorio de pruebas', 'Cerrar sesión',
            ])
            ->assertDontSee('>Usuarios<', false)
            ->assertDontSee('>Multired<', false)
            ->assertDontSee('>Reservas<', false)
            ->assertDontSee('Seguridad de mi cuenta');
    }
}
