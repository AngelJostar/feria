<?php

namespace App\Http\Controllers;

use App\Models\FeriaAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MobileAuthController extends Controller
{
    public function policy(): JsonResponse
    {
        $policy = config('feria.policy');

        return response()->json([
            'title' => $policy['title'],
            'version' => $policy['version'],
            'date' => $policy['date'],
            'sections' => $policy['sections'],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function register(Request $request): JsonResponse
    {
        $username = $request->input('username');
        if (is_string($username)) {
            $request->merge(['username' => strtolower(ltrim(trim($username), '@'))]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'username' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{2,23}$/D'],
            'password' => ['required', 'string', 'min:12', 'max:128'],
            'confirm_password' => ['required', 'same:password'],
            'policy_accepted' => ['required', 'accepted'],
            'policy_version' => ['required', 'in:'.config('feria.policy.version')],
            'device_name' => ['required', 'string', 'min:2', 'max:100'],
        ], [
            'username.regex' => 'Usa de 3 a 24 letras, números o guion bajo. Empieza con una letra.',
            'password.min' => 'Usa una contraseña de al menos 12 caracteres.',
            'confirm_password.same' => 'Las contraseñas no coinciden.',
            'policy_accepted.accepted' => 'Lee y acepta las condiciones para continuar.',
            'policy_version.in' => 'Las condiciones cambiaron. Actualiza y vuelve a leerlas.',
        ]);

        try {
            $account = DB::transaction(function () use ($data): FeriaAccount {
                $account = FeriaAccount::create([
                    'username' => $data['username'], 'name' => trim($data['name']), 'password' => $data['password'],
                ]);
                $document = config('feria.policy_document');
                DB::table('feria_customer_consents')->insert([
                    'id' => (string) Str::uuid(), 'account_id' => $account->id,
                    'policy_version' => config('feria.policy.version'),
                    'document_hash' => hash('sha256', $document), 'document' => $document,
                    'accepted_at' => now(),
                ]);

                return $account;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username' => 'Ese usuario no está disponible. Elige otro o inicia sesión.']);
        }

        $token = $account->createToken('Feria Mobile · '.trim($data['device_name']), ['mobile'], now()->addDays(30));

        return response()->json(['token' => $token->plainTextToken, 'account' => $this->account($account)], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string', 'max:128'],
            'device_name' => ['required', 'string', 'min:2', 'max:100'],
        ]);
        $username = strtolower(ltrim(trim($data['username']), '@'));
        $account = FeriaAccount::query()->where('username', $username)->first();
        if (! $account || ! Hash::check($data['password'], $account->password)) {
            throw ValidationException::withMessages([
                'username' => 'El usuario o la contraseña no son correctos para este acceso.',
            ]);
        }

        $tokenName = 'Feria Mobile · '.trim($data['device_name']);
        $account->tokens()->where('name', $tokenName)->delete();
        $token = $account->createToken($tokenName, ['mobile'], now()->addDays(30));

        return response()->json([
            'token' => $token->plainTextToken,
            'account' => $this->account($account),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['account' => $this->account($request->user())])
            ->header('Cache-Control', 'no-store, private');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store, private');
    }

    public function sessions(Request $request): JsonResponse
    {
        $currentId = $request->user()->currentAccessToken()?->id;
        $sessions = $request->user()->tokens()->orderByDesc('last_used_at')->orderByDesc('created_at')->get()
            ->map(fn ($token) => [
                'id' => $token->id,
                'name' => $token->name,
                'current' => $token->id === $currentId,
                'last_used_at' => $token->last_used_at?->toISOString(),
                'created_at' => $token->created_at?->toISOString(),
                'expires_at' => $token->expires_at?->toISOString(),
            ])->values();

        return response()->json(['sessions' => $sessions])
            ->header('Cache-Control', 'no-store, private');
    }

    public function revokeSession(Request $request, int $token): JsonResponse
    {
        $currentId = $request->user()->currentAccessToken()?->id;
        abort_if($token === $currentId, 409, 'Cierra la sesión actual desde el botón Cerrar sesión.');
        $deleted = $request->user()->tokens()->whereKey($token)->delete();
        abort_unless($deleted === 1, 404);

        return $this->sessions($request);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currentPassword' => ['required', 'string', 'max:128'],
            'newPassword' => ['required', 'string', 'min:12', 'max:128', 'different:currentPassword'],
            'confirmPassword' => ['required', 'same:newPassword'],
        ], [
            'newPassword.min' => 'Usa una contraseña nueva de 12 a 128 caracteres.',
            'newPassword.different' => 'Elige una contraseña diferente de la actual.',
            'confirmPassword.same' => 'Las contraseñas nuevas no coinciden.',
        ]);

        DB::transaction(function () use ($request, $data): void {
            $account = FeriaAccount::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (! Hash::check($data['currentPassword'], $account->password)) {
                throw ValidationException::withMessages([
                    'currentPassword' => 'La contraseña actual no es correcta.',
                ]);
            }
            $account->password = $data['newPassword'];
            $account->session_version++;
            $account->remember_token = Str::random(60);
            $account->save();
            $account->tokens()->delete();
            DB::table('feria_sessions')->where('user_id', $account->id)->delete();
        }, 3);

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store, private');
    }

    private function account(FeriaAccount $account): array
    {
        return [
            'id' => $account->id,
            'name' => $account->name,
            'username' => $account->username,
            'role' => $account->role,
        ];
    }
}
