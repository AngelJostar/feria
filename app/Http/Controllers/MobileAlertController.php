<?php

namespace App\Http\Controllers;

use App\Services\CustomerWallets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MobileAlertController extends Controller
{
    public function index(Request $request, CustomerWallets $wallets): JsonResponse
    {
        $account = $request->user();
        $alerts = collect();
        foreach (array_keys(CustomerWallets::NETWORKS) as $network) {
            $snapshot = $wallets->snapshot($account->id, $network);
            if (! $snapshot['linked']) {
                $alerts->push($this->alert('wallet:'.$network, 'wallet', 'Billetera pendiente', 'Activa tu billetera de '.$snapshot['networkName'].' para recibir y operar '.$snapshot['asset'].'.', '/(tabs)/wallet', 'orange'));
            } elseif (! $snapshot['balance'] || now()->diffInMinutes($snapshot['balance']->checked_at, true) > 15) {
                $alerts->push($this->alert('balance:'.$network, 'balance', 'Saldo por actualizar', 'El saldo de '.$snapshot['networkName'].' no se ha verificado recientemente.', '/(tabs)/wallet', 'lavender'));
            }
        }

        $pendingTransfers = DB::table('customer_usdt_transfers')->where('account_id', $account->id)
            ->whereNotIn('state', ['COMPLETE', 'FAILED', 'CANCELLED', 'DENIED', 'DISCARDED'])->count();
        if ($pendingTransfers) {
            $alerts->push($this->alert('transfers', 'transfer', 'Envíos en seguimiento', $pendingTransfers.' envío(s) requieren consultar su estado.', '/(tabs)/movements', 'orange'));
        }

        if (DB::table('merchant_profiles')->where('account_id', $account->id)->exists()) {
            $openOrders = DB::table('merchant_orders')->where('merchant_id', $account->id)->whereIn('state', ['OPEN', 'PENDING'])->count();
            if ($openOrders) {
                $alerts->push($this->alert('orders', 'business', 'Cobros activos', $openOrders.' cobro(s) siguen abiertos o en proceso.', '/business', 'lavender'));
            }
        }

        if ($account->role === 'ADMIN') {
            $pendingCosts = DB::table('feria_operating_costs')->where('fee_status', 'PENDING')->count();
            if ($pendingCosts) {
                $alerts->push($this->alert('admin:costs', 'admin', 'Costos por conciliar', $pendingCosts.' registro(s) necesitan evidencia o conciliación.', '/admin/costs', 'orange'));
            }
            $pendingWallets = DB::table('circle_wallet_operations')->whereNull('result_json')->count();
            if ($pendingWallets) {
                $alerts->push($this->alert('admin:wallets', 'admin', 'Billeteras en proceso', $pendingWallets.' operación(es) de billetera aún no tienen resultado.', '/admin/multired', 'orange'));
            }
        }

        return response()->json(['alerts' => $alerts->values(), 'count' => $alerts->count()])
            ->header('Cache-Control', 'no-store, private');
    }

    private function alert(string $id, string $type, string $title, string $message, string $route, string $tone): array
    {
        return compact('id', 'type', 'title', 'message', 'route', 'tone');
    }
}
