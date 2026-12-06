<?php

namespace App\Http\Controllers;

use App\Services\CustomerWallets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class MultiredController extends Controller
{
    public function index(Request $request): View|JsonResponse
    {
        $networks = collect(CustomerWallets::NETWORKS)->map(function (array $definition, string $id): array {
            $pair = DB::table('feria_asset_networks')->where('id', $definition['pair'])->first(['state', 'notes']);
            $table = 'customer_'.$definition['table'].'_accounts';
            $accounts = DB::table($table)->count();
            $withBalance = DB::table('customer_wallet_balances')->where('network', $id)->count();
            $freshBalance = DB::table('customer_wallet_balances')->where('network', $id)->where('checked_at', '>', now()->subMinutes(15))->count();
            $gas = DB::table('circle_wallet_registry')->where('purpose', 'gas:'.$definition['code'].':wallet')->first(['address', 'amount', 'balance_at', 'verified_at']);
            $policy = DB::table('feria_gas_treasuries')->where('network', $definition['code'])->first();
            $pending = DB::table('circle_wallet_operations')->where('network', $id)->whereNull('result_json')->count();

            return compact('id', 'definition', 'pair', 'accounts', 'withBalance', 'freshBalance', 'gas', 'policy', 'pending');
        })->values();

        return $request->expectsJson() ? response()->json(compact('networks')) : view('admin.multired', compact('networks'));
    }
}
