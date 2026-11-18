<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class FeriaBusinessesScreenParityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_businesses_matches_the_original_empty_screen(): void
    {
        $admin = FeriaAccount::factory()->create(['role' => 'ADMIN']);

        $this->actingAs($admin)->withSession(['account_version' => 1])->get('/administracion/negocios')
            ->assertOk()
            ->assertSeeInOrder(['Negocios', 'Administración', 'Mis negocios', 'Una cuenta y una billetera propia para cada negocio.', 'Al entrar usarás la cuenta del negocio.'])
            ->assertDontSee('Cambiar cuenta')
            ->assertDontSee('Pruebas de envío')
            ->assertDontSee('Aún no tienes negocios')
            ->assertDontSee('Crear cuenta de negocio');
    }
}
