<?php

namespace App\Http\Controllers;

use App\Services\CircleProvisioning;
use App\Services\CustomerWallets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TreasuryWalletController extends Controller
{
    public function store(Request $request, CircleProvisioning $circle, CustomerWallets $wallets): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['setup', 'balance'])], 'confirmNetwork' => ['required_if:action,setup', Rule::in(['BASE'])]]);
        if ($data['action'] === 'setup') {
            $circle->setup();

            return $request->expectsJson()
                ? response()->json(['notice' => 'Tesorería creada y verificada en Base Mainnet.'])
                : redirect()->route('admin')->with('notice', 'Tesorería creada y verificada en Base Mainnet.');
        }
        $wallet = $circle->inspectTreasury();
        $balance = $wallets->providerBalances($wallet['id'], 'base-mainnet');
        DB::table('circle_wallet_registry')->where('purpose', 'treasury')->where('wallet_id', $wallet['id'])->update(['amount' => $balance['amount'], 'eth_amount' => $balance['eth_amount'],
            'token_id' => $balance['token_id'], 'balance_at' => now()]);

        return $request->expectsJson()
            ? response()->json(['notice' => 'Dirección verificada y saldo consultado.'])
            : redirect()->route('admin')->with('notice', 'Dirección verificada y saldo consultado.');
    }
}
