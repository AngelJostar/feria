<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Database\Seeders\FeriaCatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FeriaCatalogScreenParityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_catalog_matches_original_navigation_and_enabled_summary(): void
    {
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        $this->seed(FeriaCatalogSeeder::class);
        $response = $this->actingAs($admin)->withSession(['account_version' => 1])->get('/administracion/catalogo');

        $response->assertOk()->assertSeeInOrder([
            'Catálogo', 'Probar redes', 'Administración', 'Cerrar sesión',
            'COBERTURA DE FERIA', 'Activos y redes', 'Actualizar',
            'Redes registradas', 'Activos en catálogo', 'Combinaciones habilitadas',
            'En el piloto real', 'Cobertura', 'Redes', 'Activos', 'Cambios',
        ])->assertDontSee('Cambiar cuenta')->assertDontSee('Costos operativos');

        $this->assertSame(4, DB::table('feria_asset_networks')->where('state', 'enabled')->count());
    }
}
