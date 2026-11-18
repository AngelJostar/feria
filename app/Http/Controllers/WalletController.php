<?php

namespace App\Http\Controllers;

use App\Services\CircleProvisioning;
use App\Services\CustomerWallets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WalletController extends Controller
{
    public function index(): View
    {
        return view('wallet');
    }

    public function show(Request $request, CustomerWallets $wallets): JsonResponse
    {
        $data = $request->validate(['network' => ['sometimes', Rule::in(array_keys(CustomerWallets::NETWORKS))]]);

        return response()->json($wallets->snapshot($request->user()->id, $data['network'] ?? 'base-mainnet'))->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, CustomerWallets $wallets, CircleProvisioning $circle): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['balance', 'provision'])], 'confirmedMainnet' => ['exclude_unless:action,provision', 'required', 'accepted'], 'network' => ['required', Rule::in(array_keys(CustomerWallets::NETWORKS))]]);
        if ($data['action'] === 'provision') {
            $circle->provision($request->user()->id, $data['network']);
        } else {
            $wallets->refresh($request->user()->id, $data['network']);
        }

        return response()->json($wallets->snapshot($request->user()->id, $data['network']))->header('Cache-Control', 'no-store, private');
    }
}
