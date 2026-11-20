<?php

namespace App\Http\Controllers;

use App\Services\CircleProvisioning;
use App\Services\CustomerWallets;
use App\Services\GasTreasuries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MobileGasController extends Controller
{
    public function store(Request $request, GasTreasuries $treasuries, CircleProvisioning $circle, CustomerWallets $wallets): JsonResponse
    {
        $base = $request->validate([
            'action' => ['required', Rule::in(['setup', 'balance', 'policy'])],
            'network' => ['required', Rule::in(array_keys(GasTreasuries::NETWORKS))],
        ]);
        $network = $base['network'];

        if ($base['action'] === 'setup') {
            $request->validate([
                'confirmedNetwork' => ['required', Rule::in([$network])],
                'confirmRealWallet' => ['required', 'accepted'],
            ]);
            $circle->setupGasTreasury($network);
        } elseif ($base['action'] === 'balance') {
            $live = $circle->inspectGasTreasury($network);
            $balance = $wallets->providerBalances($live['id'], GasTreasuries::NETWORKS[$network]['walletNetwork']);
            DB::table('circle_wallet_registry')->where('purpose', 'gas:'.$network.':wallet')->where('wallet_id', $live['id'])->update([
                'amount' => $balance['eth_amount'], 'balance_at' => now(),
            ]);
        } else {
            $data = $request->validate([
                'requestId' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:0'], 'paused' => ['required', 'boolean'],
                'minReserveEth' => ['required', 'string', 'max:60'], 'lowBalanceEth' => ['required', 'string', 'max:60'],
                'maxAdvanceEth' => ['required', 'string', 'max:60'], 'dailyBudgetEth' => ['required', 'string', 'max:60'],
                'evidence' => ['required', 'string', 'min:12', 'max:2000'],
            ]) + $base;
            $treasuries->savePolicy($data, $request->user()->id);
        }

        return response()->json(['treasuries' => $treasuries->all($circle)])
            ->header('Cache-Control', 'no-store, private');
    }
}
