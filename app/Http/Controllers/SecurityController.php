<?php

namespace App\Http\Controllers;

use App\Models\FeriaAccount;
use App\Services\AccountPasswordPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SecurityController extends Controller
{
    public function update(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'currentPassword' => ['required', 'string', 'max:128'],
            'newPassword' => ['required', 'string', 'min:'.AccountPasswordPolicy::changeMinimum(), 'max:128', Rule::when(! AccountPasswordPolicy::isDemo(), ['different:currentPassword'])],
            'confirmPassword' => ['required', 'same:newPassword'],
        ], [
            'newPassword.min' => 'Usa una contraseña de '.AccountPasswordPolicy::changeMinimum().' a 128 caracteres.',
            'newPassword.different' => 'Elige una contraseña diferente de la actual.',
            'confirmPassword.same' => 'Las contraseñas nuevas no coinciden.',
        ]);
        $account = DB::transaction(function () use ($request, $data): FeriaAccount {
            $account = FeriaAccount::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (! Hash::check($data['currentPassword'], $account->password)) {
                throw ValidationException::withMessages(['currentPassword' => 'La contraseña actual no es correcta.']);
            }
            $account->password = $data['newPassword'];
            $account->session_version++;
            $account->remember_token = Str::random(60);
            $account->save();
            DB::table('feria_sessions')->where('user_id', $account->id)->delete();
            $account->tokens()->delete();

            return $account;
        });
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Contraseña actualizada. Entra de nuevo.']);
        }
        Auth::login($account);
        $request->session()->regenerate();
        $request->session()->put('account_version', $account->session_version);

        return redirect()->route('security')->with('passwordChanged', true);
    }
}
