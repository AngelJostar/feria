<?php

namespace App\Http\Controllers;

use App\Services\CircleProvisioning;
use App\Services\CustomerWallets;
use App\Services\GasTreasuries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MobileAdminController extends Controller
{
    public function overview(CircleProvisioning $circle): JsonResponse
    {
        $connection = DB::table('circle_mainnet_config')->where('id', 'mainnet')->first(['created_at', 'verified_at']);
        $treasury = $circle->status();

        return response()->json([
            'connection' => $connection,
            'treasury' => $treasury,
            'counts' => [
                'accounts' => DB::table('demo_accounts')->count(),
                'businesses' => DB::table('merchant_profiles')->count(),
                'assets' => DB::table('feria_assets')->count(),
                'networks' => DB::table('feria_networks')->count(),
                'enabledPairs' => DB::table('feria_asset_networks')->where('state', 'enabled')->count(),
                'pendingCosts' => DB::table('feria_operating_costs')->where('fee_status', 'PENDING')->count(),
                'pendingTransfers' => DB::table('customer_usdt_transfers')->whereNotIn('state', ['COMPLETE', 'FAILED', 'CANCELLED', 'DENIED', 'DISCARDED'])->count(),
            ],
            'accounts' => DB::table('demo_accounts')->select('id', 'name', 'username', 'role', 'created_at')->orderByDesc('created_at')->limit(25)->get(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function gas(GasTreasuries $treasuries, CircleProvisioning $circle): JsonResponse
    {
        return response()->json(['treasuries' => $treasuries->all($circle)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function accounts(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $search = trim($data['search'] ?? '');
        $query = DB::table('demo_accounts')
            ->select('id', 'name', 'username', 'role', 'session_version', 'created_at')
            ->when($search !== '', fn ($builder) => $builder->where(function ($nested) use ($search): void {
                $nested->where('name', 'like', '%'.$search.'%')->orWhere('username', 'like', '%'.$search.'%');
            }))
            ->orderByDesc('created_at');
        $page = $query->paginate(25);
        $ids = collect($page->items())->pluck('id');
        $businesses = DB::table('merchant_profiles')->whereIn('account_id', $ids)->pluck('account_id')->flip();
        $tokens = DB::table('personal_access_tokens')->where('tokenable_type', 'App\\Models\\FeriaAccount')
            ->whereIn('tokenable_id', $ids)->selectRaw('tokenable_id, COUNT(*) as total')->groupBy('tokenable_id')->pluck('total', 'tokenable_id');

        return response()->json([
            'accounts' => collect($page->items())->map(fn ($account) => (array) $account + [
                'is_business' => $businesses->has($account->id),
                'mobile_sessions' => (int) ($tokens[$account->id] ?? 0),
            ])->values(),
            'pagination' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function multired(): JsonResponse
    {
        $networks = collect(CustomerWallets::NETWORKS)->map(function (array $definition, string $id): array {
            $pair = DB::table('feria_asset_networks')->where('id', $definition['pair'])->first(['state', 'notes']);
            $accounts = DB::table('customer_'.$definition['table'].'_accounts')->count();
            $withBalance = DB::table('customer_wallet_balances')->where('network', $id)->count();
            $freshBalance = DB::table('customer_wallet_balances')->where('network', $id)->where('checked_at', '>', now()->subMinutes(15))->count();
            $gas = DB::table('circle_wallet_registry')->where('purpose', 'gas:'.$definition['code'].':wallet')->first(['address', 'amount', 'balance_at', 'verified_at']);
            $policy = DB::table('feria_gas_treasuries')->where('network', $definition['code'])->first();
            $pending = DB::table('circle_wallet_operations')->where('network', $id)->whereNull('result_json')->count();

            return compact('id', 'definition', 'pair', 'accounts', 'withBalance', 'freshBalance', 'gas', 'policy', 'pending');
        })->values();

        return response()->json(['networks' => $networks])
            ->header('Cache-Control', 'no-store, private');
    }
}
