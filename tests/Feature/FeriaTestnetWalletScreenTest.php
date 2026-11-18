<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class FeriaTestnetWalletScreenTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_testnet_link_opens_the_original_wallet_screen_structure(): void
    {
        $account = FeriaAccount::factory()->create(['role' => 'ADMIN', 'username' => 'seedy@sites.test']);

        $this->actingAs($account)->withSession(['account_version' => 1])->get('/mi-wallet')
            ->assertOk()
            ->assertSeeInOrder([
                'Billetera · Testnet', 'Testnet', 'Administración', 'Cerrar sesión',
                'Activa tu billetera', 'seedy@sites.test', 'Actualizar',
                'Base Sepolia · tokens de prueba.', 'Registro de prueba',
                'Tu billetera quedará vinculada a la cuenta con la que iniciaste sesión.',
                'Nombre para tu cuenta', 'Crear mi billetera de prueba',
            ]);
    }

    public function test_testnet_wallet_requires_an_authenticated_account(): void
    {
        $this->get('/mi-wallet')->assertRedirectContains('/acceso');
    }
}
