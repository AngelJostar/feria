<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class FeriaSecurityScreenParityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_operational_security_matches_the_original_controls(): void
    {
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $this->actingAs($admin)->withSession(['account_version' => 1]);

        $this->get('/administracion/seguridad')->assertOk()->assertSeeInOrder([
            'Seguridad', 'Administración', 'Seguridad de mi cuenta', 'Cerrar sesión',
            'ADMINISTRACIÓN DE FERIA', 'Seguridad operativa', 'Actualizar señales',
            'Controles incorporados', 'Implementaciones pendientes', 'Alcance de la consulta',
        ])->assertDontSee('Sesiones vigentes')->assertDontSee('Cuentas administradoras');

        $this->getJson('/api/admin/security')->assertOk()->assertJsonCount(5, 'observations')
            ->assertJsonPath('observations.0.id', 'access-budget')->assertJsonPath('observations.0.label', 'Presupuestos de acceso agotados')
            ->assertJsonPath('observations.2.label', 'Envíos sin resultado por revisar')->assertJsonPath('observations.4.id', 'invalid-dates');
    }
}
