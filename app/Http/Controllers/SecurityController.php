<?php

namespace App\Http\Controllers;

use App\Models\FeriaAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SecurityController extends Controller
{
    public function update(Request $request): RedirectResponse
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
        $account = DB::transaction(function () use ($request, $data): FeriaAccount {
            $account = FeriaAccount::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (! Hash::check($data['currentPassword'], $account->password)) {
                throw ValidationException::withMessages(['currentPassword' => 'La contraseña actual no es correcta.']);
            }
            $account->password = $data['newPassword'];
            $account->session_version++;
            $account->remember_token = Str::random(60);
            $account->save();
            $account->tokens()->delete();
            DB::table('feria_sessions')->where('user_id', $account->id)->delete();

            return $account;
        });
        Auth::login($account);
        $request->session()->regenerate();
        $request->session()->put('account_version', $account->session_version);

        return redirect()->route('security')->with('passwordChanged', true);
    }
}
