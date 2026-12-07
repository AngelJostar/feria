<?php

namespace App\Http\Controllers;

use App\Models\FeriaAccount;
use App\Services\CircleProvisioning;
use App\Services\CustomerUsdtTransfers;
use App\Services\CustomerWallets;
use App\Services\MainnetTransfers;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MobileAdminController extends Controller
{
    public function overview(Request $request, CircleProvisioning $circle): JsonResponse
    {
        return response()->json([
            'connection' => DB::table('circle_mainnet_config')->where('id', 'mainnet')->first(['created_at', 'verified_at']),
            'treasury' => $circle->status(),
            'counts' => [
                'accounts' => DB::table('demo_accounts')->count(),
                'businesses' => DB::table('merchant_profiles')->where('owner_admin_id', $request->user()->id)->count(),
                'assets' => DB::table('feria_assets')->count(),
                'networks' => DB::table('feria_networks')->count(),
                'enabledPairs' => DB::table('feria_asset_networks')->where('state', 'enabled')->count(),
                'pendingCosts' => DB::table('feria_operating_costs')->where('fee_status', 'PENDING')->count(),
                'pendingTransfers' => DB::table('circle_mainnet_transfers')->whereNotIn('state', MainnetTransfers::TERMINAL)->count()
                    + DB::table('customer_usdt_transfers')->whereNotIn('state', CustomerUsdtTransfers::TERMINAL)->count(),
            ],
            'accounts' => DB::table('demo_accounts')->select('id', 'name', 'username', 'role', 'created_at')->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function accounts(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'max:60'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $search = ltrim(trim($data['search'] ?? ''), '@');
        $query = DB::table('demo_accounts as a')->leftJoin('merchant_profiles as p', 'p.account_id', '=', 'a.id')
            ->select('a.id', 'a.name', 'a.username', 'a.role', 'a.created_at', 'p.account_id as business_account_id')
            ->selectSub(DB::table('personal_access_tokens')->selectRaw('count(*)')
                ->where('tokenable_type', (new FeriaAccount)->getMorphClass())->whereColumn('tokenable_id', 'a.id')
                ->when(config('sanctum.expiration'), fn (Builder $tokens, int $minutes) => $tokens->where('created_at', '>', now()->subMinutes($minutes)))
                ->where(fn (Builder $tokens) => $tokens->whereNull('expires_at')->orWhere('expires_at', '>', now())), 'mobile_sessions');
        if ($search !== '') {
            $query->where(function (Builder $accounts) use ($search): void {
                $accounts->where('a.name', 'like', '%'.$search.'%')->orWhere('a.username', 'like', '%'.$search.'%');
            });
        }
        $page = $query->orderByDesc('a.created_at')->orderByDesc('a.id')->paginate(25);
        $accounts = $page->getCollection()->map(function (object $account): array {
            return [
                'id' => $account->id, 'name' => $account->name, 'username' => $account->username,
                'role' => $account->role, 'created_at' => $account->created_at,
                'is_business' => $account->business_account_id !== null, 'mobile_sessions' => (int) $account->mobile_sessions,
            ];
        });

        return response()->json([
            'accounts' => $accounts,
            'pagination' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function treasury(CircleProvisioning $circle, MainnetTransfers $transfers): JsonResponse
    {
        return response()->json([
            'connection' => DB::table('circle_mainnet_config')->where('id', 'mainnet')->first(['created_at', 'verified_at']),
            'treasury' => $circle->status(),
            'transfers' => $transfers->state(),
            'reservations' => DB::table('feria_fee_reservations as r')
                ->leftJoin('demo_accounts as a', 'a.id', '=', 'r.account_id')
                ->select('r.*', 'a.username')->orderByDesc('r.created_at')->limit(50)->get(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function treasuryWallet(Request $request, TreasuryWalletController $controller, CircleProvisioning $circle, CustomerWallets $wallets, MainnetTransfers $transfers): JsonResponse
    {
        if ($request->input('action') === 'setup') {
            $request->validate(['confirmRealWallet' => ['required', 'accepted']]);
        }
        $controller->store($request, $circle, $wallets);

        return $this->treasury($circle, $transfers);
    }

    public function treasuryTransfer(Request $request, MainnetTransferController $controller, CircleProvisioning $circle, MainnetTransfers $transfers): JsonResponse
    {
        $controller->store($request, $transfers);

        return $this->treasury($circle, $transfers);
    }
}
