<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class FeriaCostsScreenParityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_operating_costs_matches_the_original_screen_structure(): void
    {
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);

        $this->actingAs($admin)->withSession(['account_version' => 1])->get('/administracion/costos')
            ->assertOk()
            ->assertSeeInOrder([
                'Administración', 'Reservas de envíos', 'Tesorería de comisiones', 'Cerrar sesión',
                'OPERACIÓN DE FERIA', 'Costos operativos', 'Exportar CSV', 'Actualizar',
                'Feria asume sus costos de creación y recepción inicial.',
                'Absorbido por Feria · confirmado', 'Equivalente documentado en USD',
                'Solo incluye importes USD o conversiones con fuente y fecha.',
                'Por conciliar', 'Sin cargo', 'Usuario o referencia',
            ])
            ->assertDontSee('Seguridad operativa');
    }
}
