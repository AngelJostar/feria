<?php

namespace App\Http\Controllers;

use App\Services\CircleProvisioning;
use App\Services\CustomerWalletProvisioning;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\View\View;

class AdministrationController extends Controller
{
    public function index(CircleProvisioning $circle): View
    {
        $connection = DB::table('circle_mainnet_config')->where('id', 'mainnet')->first(['created_at', 'verified_at']);

        return view('admin.treasury', ['connection' => $connection, 'treasury' => $circle->status()]);
    }

    public function configure(Request $request, CustomerWalletProvisioning $walletProvisioning): RedirectResponse
    {
        $data = $request->validate([
            'apiKey' => ['required', 'string', 'max:1024', 'starts_with:LIVE_API_KEY:'],
            'entitySecret' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/D'],
        ], ['apiKey.starts_with' => 'Usa la API Key de Mainnet completa.', 'entitySecret.regex' => 'Usa el Entity Secret original de 64 caracteres hexadecimales.']);
        $this->verify($data['apiKey']);
        DB::transaction(function () use ($data): void {
            DB::table('circle_mainnet_config')->where('id', 'mainnet')->lockForUpdate()->first();
            abort_if(DB::table('circle_wallet_operations')->exists(), 409, 'La creación de Mainnet ya comenzó. Conserva las credenciales y revisa las solicitudes antes de cambiarlas.');
            DB::table('circle_mainnet_config')->updateOrInsert(['id' => 'mainnet'], [
                'encrypted' => Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)),
                'created_at' => now(), 'verified_at' => now(),
            ]);

        });

        $walletProvisioning->dispatchMissing();

        return redirect()->route('admin')->with('notice', 'API Key verificada y credenciales guardadas. La preparación automática de las billeteras de clientes está en curso; el Entity Secret se comprobará durante la creación.');
    }

    public function check(): RedirectResponse
    {
        $row = DB::table('circle_mainnet_config')->where('id', 'mainnet')->first();
        abort_unless($row, 422, 'Primero guarda las credenciales de Mainnet.');
        $data = json_decode(Crypt::decryptString($row->encrypted), true, 512, JSON_THROW_ON_ERROR);
        $this->verify($data['apiKey']);
        DB::table('circle_mainnet_config')->where('id', 'mainnet')->update(['verified_at' => now()]);

        return redirect()->route('admin')->with('notice', 'Conexión de Mainnet verificada.');
    }

    private function verify(#[\SensitiveParameter] string $apiKey): void
    {
        try {
            foreach (['/config/entity/publicKey', '/wallets'] as $path) {
                $response = Http::withToken($apiKey)->acceptJson()->connectTimeout(5)->timeout(20)
                    ->withoutRedirecting()->get('https://api.circle.com/v1/w3s'.$path);
                abort_unless($response->successful(), 422, 'Circle no pudo verificar las credenciales. Revisa la API Key y sus permisos.');
                abort_unless(is_array($response->json('data')), 502, 'Circle devolvió una respuesta inesperada.');
                if ($path === '/config/entity/publicKey') {
                    abort_unless(is_string($response->json('data.publicKey')), 502, 'Circle no devolvió la clave pública.');
                }
            }
        } catch (ConnectionException) {
            abort(503, 'No se pudo contactar a Circle. Vuelve a intentarlo.');
        }
    }

    public function accounts(): View
    {
        return view('admin.accounts', ['accounts' => DB::table('demo_accounts')->select('id', 'name', 'username', 'role', 'created_at')->orderByDesc('created_at')->paginate(25)]);
    }
}
