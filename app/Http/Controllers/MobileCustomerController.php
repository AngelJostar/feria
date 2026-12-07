<?php

namespace App\Http\Controllers;

use App\Services\CustomerMxDollarWallets;
use App\Services\CustomerUsdtTransfers;
use App\Services\CustomerWallets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MobileCustomerController extends Controller
{
    public function overview(Request $request, CustomerWallets $wallets, CustomerMxDollarWallets $mxDollarWallets): JsonResponse
    {
        $account = $request->user();
        $summaries = [];
        foreach (array_keys(CustomerWallets::NETWORKS) as $network) {
            $snapshot = $wallets->snapshot($account->id, $network);
            $summaries[] = [
                'network' => $snapshot['network'], 'networkName' => $snapshot['networkName'],
                'asset' => $snapshot['asset'], 'linked' => $snapshot['linked'],
                'onboarding' => $snapshot['onboarding'], 'onboardingMessage' => $snapshot['onboardingMessage'],
                'capabilities' => $snapshot['capabilities'], 'address' => $snapshot['wallet']['address'] ?? null,
                'amount' => $snapshot['balance']->amount ?? null,
                'ethAmount' => $snapshot['balance']->eth_amount ?? null,
                'checkedAt' => $snapshot['balance']->checked_at ?? null,
            ];
        }

        return response()->json([
            'account' => $account->only(['name', 'username', 'role']),
            'wallets' => $summaries,
            'mxDollar' => $mxDollarWallets->snapshot($account->id),
            'recent' => $this->movementRows($account->id)->take(5)->values(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function movements(Request $request): JsonResponse
    {
        return response()->json(['movements' => $this->movementRows($request->user()->id)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function mxDollar(Request $request, CustomerMxDollarWallets $wallets): JsonResponse
    {
        abort_unless($request->user()->role === 'USER', 403, 'Esta billetera corresponde al perfil cliente.');

        return response()->json(['mxDollar' => $wallets->snapshot($request->user()->id)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function movement(Request $request, string $reference): JsonResponse
    {
        $movement = $this->movementRows($request->user()->id, $reference)->first();
        abort_unless($movement, 404, 'Movimiento no encontrado.');

        return response()->json(['movement' => $movement])->header('Cache-Control', 'no-store, private');
    }

    public function alerts(Request $request, CustomerWallets $wallets): JsonResponse
    {
        $account = $request->user();
        $alerts = [];
        foreach (array_keys(CustomerWallets::NETWORKS) as $network) {
            $snapshot = $wallets->snapshot($account->id, $network);
            if (! $snapshot['linked']) {
                $alerts[] = [
                    'id' => 'wallet:'.$network, 'type' => 'Billetera',
                    'title' => $snapshot['networkName'].' · preparación automática',
                    'message' => $snapshot['onboardingMessage'],
                    'route' => '/(tabs)/wallet', 'tone' => 'orange',
                ];
            }
        }
        if (DB::table('customer_usdt_transfers')->where('account_id', $account->id)->whereNotIn('state', CustomerUsdtTransfers::TERMINAL)->exists()) {
            $alerts[] = [
                'id' => 'pending-transfers', 'type' => 'Envíos', 'title' => 'Hay envíos pendientes',
                'message' => 'Consulta el estado de tus solicitudes antes de preparar otro envío.',
                'route' => '/(tabs)/movements', 'tone' => 'orange',
            ];
        }
        if ($account->role === 'USER' && DB::table('merchant_orders')->where('merchant_id', $account->id)->where('state', 'PENDING')->exists()) {
            $alerts[] = [
                'id' => 'pending-orders', 'type' => 'Negocio', 'title' => 'Hay cobros en proceso',
                'message' => 'Consulta tus cobros para conocer el resultado registrado.',
                'route' => '/business', 'tone' => 'lavender',
            ];
        }

        return response()->json(['alerts' => $alerts, 'count' => count($alerts)])->header('Cache-Control', 'no-store, private');
    }

    public function testnet(): JsonResponse
    {
        return response()->json([
            'connected' => false, 'network' => 'base-sepolia', 'networkName' => 'Base Sepolia',
            'asset' => 'USDC', 'onboarding' => 'new', 'wallet' => null, 'balance' => null,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function testnetUpdate(Request $request): JsonResponse
    {
        $request->validate(['action' => ['required', Rule::in(['provision', 'refresh'])]]);

        return response()->json(['message' => 'La conexión de Circle Testnet todavía debe configurarse en Laravel antes de crear esta billetera.'], 409);
    }

    /** @return Collection<int, object> */
    private function movementRows(string $accountId, ?string $reference = null): Collection
    {
        $movements = collect();
        foreach (CustomerWallets::NETWORKS as $network => $definition) {
            $query = DB::table('customer_'.$definition['table'].'_history')->where('account_id', $accountId);
            if ($reference !== null) {
                $query->where('circle_id', $reference);
            }
            $rows = $query->orderByDesc('created_at')->orderByDesc('circle_id')->limit(50)
                ->get(['circle_id', 'asset', 'direction', 'amount', 'state', 'tx_hash', 'created_at']);
            foreach ($rows as $row) {
                $row->network = $network;
                $movements->push($row);
            }
        }

        return $movements->sortByDesc('created_at')->take(50)->values();
    }
}
