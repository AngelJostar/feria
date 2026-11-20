<?php

namespace App\Http\Controllers;

use App\Services\CircleProvisioning;
use App\Services\CustomerWallets;
use App\Services\MainnetTransfers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MobileTreasuryController extends Controller
{
    public function show(CircleProvisioning $circle, MainnetTransfers $transfers): JsonResponse
    {
        return $this->response($circle, $transfers);
    }

    public function wallet(Request $request, CircleProvisioning $circle, CustomerWallets $wallets, MainnetTransfers $transfers): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['setup', 'balance'])],
            'confirmNetwork' => ['required_if:action,setup', Rule::in(['BASE'])],
            'confirmRealWallet' => ['required_if:action,setup', 'accepted'],
        ]);
        if ($data['action'] === 'setup') {
            $circle->setup();
        } else {
            $wallet = $circle->inspectTreasury();
            $balance = $wallets->providerBalances($wallet['id'], 'base-mainnet');
            DB::table('circle_wallet_registry')->where('purpose', 'treasury')->where('wallet_id', $wallet['id'])->update([
                'amount' => $balance['amount'], 'eth_amount' => $balance['eth_amount'], 'token_id' => $balance['token_id'], 'balance_at' => now(),
            ]);
        }

        return $this->response($circle, $transfers);
    }

    public function transfer(Request $request, CircleProvisioning $circle, MainnetTransfers $transfers): JsonResponse
    {
        $action = $request->validate([
            'action' => ['required', Rule::in(['prepare', 'submit', 'refresh', 'discard'])],
        ])['action'];
        if ($action === 'prepare') {
            $data = $request->validate([
                'destination' => ['required', 'regex:/^0x[a-fA-F0-9]{40}$/D'],
                'amount' => ['required', 'string', 'max:40'],
            ]);
            $transfers->prepare($data + ['id' => (string) Str::uuid()]);
        } elseif ($action === 'submit') {
            $data = $request->validate([
                'id' => ['required', 'uuid'], 'confirmNetwork' => ['required', Rule::in(['BASE'])],
                'confirmDestination' => ['required', 'regex:/^0x[a-fA-F0-9]{40}$/D'], 'confirmAmount' => ['required', 'string', 'max:40'],
                'confirmRealTransfer' => ['required', 'accepted'],
            ]);
            $transfers->submit($data);
        } else {
            $id = $request->validate(['id' => ['required', 'uuid']])['id'];
            $action === 'refresh' ? $transfers->refresh($id) : $transfers->discard($id);
        }

        return $this->response($circle, $transfers);
    }

    private function response(CircleProvisioning $circle, MainnetTransfers $transfers): JsonResponse
    {
        $reservations = DB::table('feria_fee_reservations as r')->leftJoin('demo_accounts as a', 'a.id', '=', 'r.account_id')
            ->select('r.*', 'a.username')->orderByDesc('r.created_at')->limit(50)->get();

        return response()->json([
            'connection' => DB::table('circle_mainnet_config')->where('id', 'mainnet')->first(['created_at', 'verified_at']),
            'treasury' => $circle->status(),
            'transfers' => $transfers->state(),
            'reservations' => $reservations,
        ])->header('Cache-Control', 'no-store, private');
    }
}
