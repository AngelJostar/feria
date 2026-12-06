<?php

namespace App\Http\Controllers;

use App\Models\FeriaAccount;
use App\Services\CustomerWalletProvisioning;
use App\Services\CustomerWallets;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class BusinessController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->role === 'USER', 403, 'Entra con una cuenta de negocio.');

        return view('business');
    }

    public function admin(Request $request): View|JsonResponse
    {
        $businesses = DB::table('merchant_profiles as p')->join('demo_accounts as a', 'a.id', '=', 'p.account_id')->leftJoin('customer_mainnet_accounts as w', 'w.account_id', '=', 'p.account_id')->where('p.owner_admin_id', $request->user()->id)->where('a.role', 'USER')->select('p.account_id', 'p.name', 'a.username', 'w.address')->orderBy('p.name')->get();

        return $request->expectsJson()
            ? response()->json(['businesses' => $businesses->map(fn (object $business): array => ['id' => $business->account_id, 'name' => $business->name, 'username' => $business->username, 'address' => $business->address])])->header('Cache-Control', 'no-store, private')
            : view('admin.businesses', compact('businesses'));
    }

    public function createManaged(Request $request, CustomerWalletProvisioning $provisioning): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:60'], 'username' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{2,23}$/D', 'unique:demo_accounts,username']]);
        try {
            DB::transaction(function () use ($data, $request, $provisioning): void {
                $account = FeriaAccount::create(['name' => $data['name'], 'username' => $data['username'], 'password' => Str::random(64)]);
                DB::table('merchant_profiles')->insert(['account_id' => $account->id, 'owner_admin_id' => $request->user()->id, 'name' => $data['name'], 'created_at' => now()]);
                $provisioning->dispatchFor($account);
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Ese usuario ya existe. Elige otro.');
        }

        return $request->expectsJson()
            ? $this->admin($request)
            : redirect()->route('admin.businesses')->with('notice', 'Cuenta de negocio creada. Usa Entrar al negocio para administrarla.');
    }

    public function enter(Request $request, string $account): RedirectResponse
    {
        $profile = DB::table('merchant_profiles')->where('account_id', $account)->where('owner_admin_id', $request->user()->id)->first();
        abort_unless($profile, 404);
        $user = FeriaAccount::whereKey($account)->where('role', 'USER')->firstOrFail();
        $request->session()->invalidate();
        Auth::login($user);
        $request->session()->regenerateToken();
        $request->session()->put('account_version', $user->session_version);

        return redirect()->route('business');
    }

    public function show(Request $request, CustomerWallets $wallets): JsonResponse
    {
        abort_unless($request->user()->role === 'USER', 403, 'Entra con una cuenta de negocio.');

        return response()->json($this->snapshot($request, $wallets))->header('Cache-Control', 'no-store, private');
    }

    private function snapshot(Request $request, CustomerWallets $wallets): array
    {
        $account = $request->user();
        $p = DB::table('merchant_profiles')->where('account_id', $account->id)->first();

        return ['name' => $account->name, 'handle' => $account->username, 'profile' => $p ? ['name' => $p->name, 'createdAt' => $p->created_at] : null, 'wallets' => collect(CustomerWallets::NETWORKS)->map(fn ($n, $id) => ['network' => $id, 'linked' => (bool) $wallets->grant($account->id, $id)])->values()->all(), 'orders' => $p ? DB::table('merchant_orders')->where('merchant_id', $account->id)->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()->map(fn ($o) => $this->order($o, $account->id))->all() : []];
    }

    private function order(object $o, string $accountId): array
    {
        $state = $o->state === 'OPEN' && CarbonImmutable::parse($o->expires_at)->isPast() ? 'EXPIRED' : $o->state;

        return ['id' => $o->id, 'concept' => $o->concept, 'network' => $o->network, 'asset' => $o->asset, 'amount' => $o->amount, 'state' => $state, 'createdAt' => $o->created_at, 'expiresAt' => $o->expires_at, 'paidAt' => $o->paid_at, 'txHash' => $o->tx_hash, 'mine' => $o->merchant_id === $accountId];
    }

    public function store(Request $request, CustomerWallets $wallets): JsonResponse
    {
        abort_unless($request->user()->role === 'USER', 403, 'Entra con una cuenta de negocio.');
        $account = $request->user()->id;
        $request->validate(['action' => ['required', Rule::in(['profile', 'create', 'cancel'])]]);
        if ($request->input('action') === 'profile') {
            $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:60']]);
            DB::transaction(function () use ($account, $data): void {
                DB::table('demo_accounts')->where('id', $account)->lockForUpdate()->first();
                $p = DB::table('merchant_profiles')->where('account_id', $account)->first();
                if ($p) {
                    abort_unless($p->name === $data['name'], 409, 'Esta cuenta ya tiene otro perfil de negocio.');

                    return;
                }
                DB::table('merchant_profiles')->insert(['account_id' => $account, 'name' => $data['name'], 'created_at' => now()]);
            });

            return response()->json($this->snapshot($request, $wallets));
        }
        if ($request->input('action') === 'cancel') {
            $data = $request->validate(['id' => ['required', 'uuid']]);
            DB::transaction(function () use ($account, $data): void {
                $o = DB::table('merchant_orders')->where('id', $data['id'])->where('merchant_id', $account)->lockForUpdate()->first();
                abort_unless($o, 404);
                if ($o->state === 'CANCELLED') {
                    return;
                }
                abort_unless($o->state === 'OPEN' && $o->payer_id === null && CarbonImmutable::parse($o->expires_at)->isFuture(), 409, 'El cobro ya está en proceso o venció.');
                DB::table('merchant_orders')->where('id', $o->id)->update(['state' => 'CANCELLED', 'updated_at' => now()]);
            });

            return response()->json($this->snapshot($request, $wallets));
        }
        $data = $request->validate(['key' => ['required', 'uuid'], 'concept' => ['required', 'string', 'min:2', 'max:100'], 'network' => ['required', Rule::in(array_keys(CustomerWallets::NETWORKS))], 'asset' => ['required', Rule::in(['USDC', 'USDT'])], 'amount' => ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,3})([.][0-9]{1,6})?$/D']]);
        $n = $wallets->network($data['network']);
        abort_unless($data['asset'] === $n['asset'] && bccomp($data['amount'], '0.00001', 6) >= 0 && bccomp($data['amount'], '2000', 6) <= 0, 422, 'Usa un importe de 0.00001 a 2,000 en la moneda de la red seleccionada.');
        $amount = rtrim(rtrim(bcadd($data['amount'], '0', 6), '0'), '.');
        $existing = DB::table('merchant_orders')->where('merchant_id', $account)->where('request_key', $data['key'])->first();
        if ($existing) {
            return $this->replay($existing, $data, $amount, $account);
        }
        abort_unless(DB::table('merchant_profiles')->where('account_id', $account)->exists(), 409, 'Primero abre el perfil de tu negocio.');
        $pair = DB::table('feria_asset_networks')->where('id', $n['pair'])->first();
        abort_unless($pair && $pair->state === 'enabled', 409, 'Los cobros en esta red todavía no están habilitados.');
        $grant = $wallets->verify($account, $data['network']);
        $order = DB::transaction(function () use ($account, $data, $amount, $grant, $n): object {
            DB::table('merchant_profiles')->where('account_id', $account)->lockForUpdate()->first();
            $old = DB::table('merchant_orders')->where('merchant_id', $account)->where('request_key', $data['key'])->first();
            if ($old) {
                return $old;
            }
            $pair = DB::table('feria_asset_networks')->where('id', $n['pair'])->sharedLock()->first();
            abort_unless($pair && $pair->state === 'enabled', 409, 'La red dejó de estar habilitada.');
            $current = DB::table('customer_'.$n['table'].'_accounts')->where('account_id', $account)->sharedLock()->first();
            abort_unless($current && $current->wallet_id === $grant->wallet_id && $current->address === $grant->address, 409, 'La billetera cambió. Actualiza antes de continuar.');
            $id = (string) Str::uuid();
            DB::table('merchant_orders')->insert(['id' => $id, 'merchant_id' => $account, 'request_key' => $data['key'], 'concept' => $data['concept'], 'network' => $data['network'], 'asset' => $data['asset'], 'amount' => $amount, 'merchant_wallet_id' => $grant->wallet_id, 'destination_address' => $grant->address, 'state' => 'OPEN', 'transfer_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addDay()]);

            return DB::table('merchant_orders')->where('id', $id)->first();
        }, 3);

        return $this->replay($order, $data, $amount, $account);
    }

    private function replay(object $order, array $data, string $amount, string $account): JsonResponse
    {
        abort_unless($order->concept === $data['concept'] && $order->network === $data['network'] && $order->asset === $data['asset'] && $order->amount === $amount, 409, 'La referencia de cobro corresponde a otros datos.');

        return response()->json(['order' => $this->order($order, $account)]);
    }

    public function checkout(Request $request, string $id): View|JsonResponse
    {
        $o = DB::table('merchant_orders')->where('id', $id)->first();
        abort_unless($o, 404);
        $p = DB::table('merchant_profiles')->where('account_id', $o->merchant_id)->first();
        abort_unless($p, 404);

        $data = ['order' => $this->order($o, $request->user()->id), 'business' => $p->name];
        if ($request->expectsJson()) {
            $data['order']['networkName'] = CustomerWallets::NETWORKS[$o->network]['name'];

            return response()->json($data + ['paymentEnabled' => false])->header('Cache-Control', 'no-store, private');
        }

        return view('checkout', $data);
    }
}
