<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeriaLandingTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guests_see_the_landing_and_can_access_the_local_wallet_login(): void
    {
        $this->withoutVite();

        $response = $this->get('/');

        $response->assertOk()
            ->assertSeeText('Tu feria.')
            ->assertSeeText('Así de simple.')
            ->assertSee('href="'.route('login').'" target="_blank"', false)
            ->assertSee('data-wallet-url="'.route('login').'"', false)
            ->assertDontSee('wallet-lab-usdc.guillermogherzig.chatgpt.site');
    }

    /** @return array<string, array{string, string}> */
    public static function accountDestinations(): array
    {
        return [
            'customer opens wallet' => ['USER', '/wallet'],
            'administrator opens administration' => ['ADMIN', '/administracion'],
        ];
    }

    #[DataProvider('accountDestinations')]
    public function test_signed_in_accounts_keep_their_home_destination(string $role, string $destination): void
    {
        $account = FeriaAccount::factory()->create(['role' => $role]);

        $response = $this->actingAs($account)
            ->withSession(['account_version' => $account->session_version])
            ->get('/');

        $response->assertRedirect($destination);
    }
}
