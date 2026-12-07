<?php

namespace App\Http\Controllers;

use App\Models\FeriaAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MobileBusinessController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['businesses' => $this->businesses($request->user()->id)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'username' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{2,23}$/D', 'unique:demo_accounts,username'],
        ]);
        try {
            DB::transaction(function () use ($data, $request): void {
                $account = FeriaAccount::create([
                    'name' => $data['name'],
                    'username' => $data['username'],
                    'password' => Str::random(64),
                ]);
                DB::table('merchant_profiles')->insert([
                    'account_id' => $account->id,
                    'owner_admin_id' => $request->user()->id,
                    'name' => $data['name'],
                    'created_at' => now(),
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Ese usuario ya existe. Elige otro.');
        }

        return response()->json(['businesses' => $this->businesses($request->user()->id)], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function enter(Request $request, string $account): JsonResponse
    {
        $profile = DB::table('merchant_profiles')->where('account_id', $account)
            ->where('owner_admin_id', $request->user()->id)->first();
        abort_unless($profile, 404);
        $business = FeriaAccount::whereKey($account)->where('role', 'USER')->firstOrFail();
        $name = 'Feria Mobile · negocio · '.$request->user()->id;
        $business->tokens()->where('name', $name)->delete();
        $token = $business->createToken($name, ['mobile', 'managed-business'], now()->addHours(8));

        return response()->json([
            'token' => $token->plainTextToken,
            'account' => [
                'id' => $business->id,
                'name' => $business->name,
                'username' => $business->username,
                'role' => $business->role,
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    private function businesses(string $adminId): array
    {
        return DB::table('merchant_profiles as p')
            ->join('demo_accounts as a', 'a.id', '=', 'p.account_id')
            ->leftJoin('customer_mainnet_accounts as w', 'w.account_id', '=', 'p.account_id')
            ->where('p.owner_admin_id', $adminId)->where('a.role', 'USER')
            ->select('p.account_id as id', 'p.name', 'a.username', 'w.address')
            ->orderBy('p.name')->get()->map(fn (object $row): array => [
                'id' => $row->id,
                'name' => $row->name,
                'username' => $row->username,
                'address' => $row->address,
            ])->all();
    }
}
