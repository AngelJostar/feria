<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class FeriaWalletMainnetScreenParityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_mainnet_wallet_matches_the_original_screen_structure(): void
    {
        $account = FeriaAccount::factory()->create(['role' => 'ADMIN', 'username' => 'seedy@sites.test']);

        $this->actingAs($account)->withSession(['account_version' => 1])->get('/mi-wallet/mainnet')
            ->assertOk()
            ->assertSeeInOrder([
                'Billetera', 'Tesorería', 'Testnet', 'Cerrar sesión',
                'MAINNET · FONDOS REALES', 'Mi billetera', 'seedy@sites.test', 'Base · USDC',
                'Esta billetera recibe USDC y ETH por la red Base Mainnet.',
                'Bitcoin Mainnet · BTC', 'Conexión de Bitcoin pendiente',
                'Continuar las pruebas', 'Preparación automática',
            ])
            ->assertDontSee('Cotizar comisión')
            ->assertDontSee('Crear mi billetera')
            ->assertDontSee('mainnet-consent')
            ->assertDontSee('Enviar USDT')
            ->assertDontSee('Seguridad de mi cuenta')
            ->assertDontSee('@seedy@sites.test')
            ->assertDontSee('Red<select', false);
    }
}
