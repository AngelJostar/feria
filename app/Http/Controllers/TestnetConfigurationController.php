<?php

namespace App\Http\Controllers;

use App\Services\CircleTestnet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TestnetConfigurationController extends Controller
{
    public function index(CircleTestnet $testnet): View
    {
        return view('admin.testnet', ['connection' => $testnet->connection()]);
    }

    public function store(Request $request, CircleTestnet $testnet): RedirectResponse
    {
        $data = $request->validate([
            'apiKey' => ['required', 'string', 'max:1024', 'starts_with:TEST_API_KEY:'],
            'entitySecret' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/D'],
        ], ['apiKey.starts_with' => 'Usa la API Key completa de Testnet.', 'entitySecret.regex' => 'Usa el Entity Secret Testnet original de 64 caracteres hexadecimales.']);
        $testnet->verifyApiKey($data['apiKey']);
        DB::transaction(function () use ($data): void {
            $existing = DB::table('circle_testnet_config')->where('id', 'testnet')->lockForUpdate()->first();
            abort_if($existing && DB::table('circle_testnet_operations')->exists(), 409, 'La creación Testnet ya comenzó; conserva estas credenciales.');
            DB::table('circle_testnet_config')->updateOrInsert(['id' => 'testnet'], [
                'encrypted' => Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)), 'created_at' => now(), 'verified_at' => now(),
            ]);
        });

        return redirect()->route('admin.testnet')->with('notice', 'Conexión Circle Testnet verificada y guardada.');
    }

    public function check(CircleTestnet $testnet): RedirectResponse
    {
        $row = DB::table('circle_testnet_config')->where('id', 'testnet')->first();
        abort_unless($row, 422, 'Primero configura Testnet.');
        $credentials = json_decode(Crypt::decryptString($row->encrypted), true, 512, JSON_THROW_ON_ERROR);
        $testnet->verifyApiKey($credentials['apiKey']);
        DB::table('circle_testnet_config')->where('id', 'testnet')->update(['verified_at' => now()]);

        return redirect()->route('admin.testnet')->with('notice', 'Conexión Testnet comprobada.');
    }
}
