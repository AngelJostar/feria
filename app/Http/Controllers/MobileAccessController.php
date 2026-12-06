<?php

namespace App\Http\Controllers;

use App\Models\FeriaAccount;
use App\Services\AccountAccess;
use App\Services\AccountPasswordPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class MobileAccessController extends Controller
{
    public function policy(): JsonResponse
    {
        return response()->json(config('feria.policy') + ['passwordPolicy' => AccountPasswordPolicy::toArray()]);
    }

    public function login(Request $request, AccountAccess $access): JsonResponse
    {
        $data = $request->validate(['device_name' => ['required', 'string', 'max:100']]);
        $account = $access->authenticate($request->only(['username', 'password']), false);

        return $this->issueToken($account, $data['device_name']);
    }

    public function register(Request $request, AccountAccess $access): JsonResponse
    {
        $data = $request->validate([
            'device_name' => ['required', 'string', 'max:100'],
            'confirm_password' => ['required', 'string', 'same:password'],
        ], ['confirm_password.same' => 'Las contraseñas no coinciden.']);
        $account = $access->authenticate($request->only(['username', 'password', 'name']) + [
            'policyAccepted' => $request->input('policy_accepted'),
            'policyVersion' => $request->input('policy_version'),
        ], true);

        return $this->issueToken($account, $data['device_name']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['account' => $request->user()->only(['id', 'name', 'username', 'role'])]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    public function sessions(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken()->getKey();
        $sessions = $request->user()->tokens()
            ->when(config('sanctum.expiration'), fn (Builder $tokens, int $minutes): Builder => $tokens->where('created_at', '>', now()->subMinutes($minutes)))
            ->where(fn (Builder $tokens): Builder => $tokens->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('created_at')->get()
            ->map(fn (PersonalAccessToken $token): array => $token->only(['id', 'name', 'last_used_at', 'created_at', 'expires_at']) + ['current' => $token->getKey() === $current]);

        return response()->json(['sessions' => $sessions]);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $request->user()->tokens()->findOrFail($id)->delete();

        return $this->sessions($request);
    }

    public function enterBusiness(Request $request, string $account): JsonResponse
    {
        $business = FeriaAccount::query()->where('role', 'USER')->findOrFail($account);
        abort_unless(DB::table('merchant_profiles')->where('account_id', $business->id)->where('owner_admin_id', $request->user()->id)->exists(), 404);

        return $this->issueToken($business, 'Negocio · '.$request->user()->username);
    }

    private function issueToken(FeriaAccount $account, string $device): JsonResponse
    {
        return response()->json([
            'token' => $account->createToken($device, ['*'], now()->addDays(30))->plainTextToken,
            'account' => $account->only(['id', 'name', 'username', 'role']),
        ]);
    }
}
