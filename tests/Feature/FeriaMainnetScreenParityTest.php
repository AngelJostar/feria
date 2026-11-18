<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FeriaMainnetScreenParityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_transfer_trial_matches_the_original_screen_structure(): void
    {
        $account = FeriaAccount::factory()->create(['role' => 'ADMIN']);
        Http::preventStrayRequests();

        $response = $this->actingAs($account)->withSession(['account_version' => 1])->get('/mainnet/pruebas');

        $response->assertOk()->assertSeeInOrder([
            'Tesorería',
            'MAINNET · FONDOS REALES',
            'Pruebas de transferencias',
            'Continúa las pruebas desde la tesorería que utilizaste para enviar a Bitso.',
            'Base Mainnet · USDC real.',
            'Una nueva prueba desde Tesorería',
            'Origen: Tesorería.',
            'Ir al formulario de envío',
            'Circle · Base Mainnet',
            '1. Conectar Mainnet',
        ])->assertDontSee('Controles del piloto')
            ->assertDontSee('Envía hasta 1 USDC desde la tesorería');

        Http::assertNothingSent();
    }
}
