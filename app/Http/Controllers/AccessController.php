<?php

namespace App\Http\Controllers;

use App\Models\FeriaAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AccessController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        if ($request->hasAny(['username', 'password'])) {
            return redirect()->route('login');
        }

        return view('access', [
            'creating' => $request->query('mode') === 'register',
            'walletLink' => $request->query('flow') === 'wallet',
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate(['action' => ['required', Rule::in(['login', 'register', 'logout'])]]);
        if ($request->input('action') === 'logout') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['destination' => '/acceso'])
                : redirect()->route('login');
        }
        $username = $request->input('username');
        if (is_string($username)) {
            $request->merge(['username' => strtolower(ltrim(trim($username), '@'))]);
        }
        $registering = $request->input('action') === 'register';
        $data = $request->validate([
            'username' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{2,23}$/D'],
            'password' => ['required', 'string', 'max:128', $registering ? 'min:8' : 'min:1'],
            'name' => $registering ? ['required', 'string', 'min:2', 'max:60'] : ['exclude'],
            'policyAccepted' => $registering ? ['accepted'] : ['exclude'],
            'policyVersion' => $registering ? ['required', Rule::in([config('feria.policy.version')])] : ['exclude'],
        ], [
            'username.regex' => 'Usa de 3 a 24 letras, números o guion bajo. Empieza con una letra.',
            'password.min' => 'Usa una contraseña de al menos 8 caracteres.',
            'policyAccepted.accepted' => 'Lee y acepta las condiciones de billetera y comisiones para continuar.',
            'policyVersion.in' => 'Las condiciones cambiaron. Actualiza la página y vuelve a leerlas.',
        ]);
        if ($registering) {
            try {
                $account = DB::transaction(function () use ($data): FeriaAccount {
                    $account = FeriaAccount::create([
                        'username' => $data['username'], 'name' => $data['name'], 'password' => $data['password'],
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
            Auth::login($account);
        } elseif (! Auth::attempt(['username' => $data['username'], 'password' => $data['password']])) {
            throw ValidationException::withMessages(['username' => 'El usuario o la contraseña no son correctos para este acceso.']);
        }
        $request->session()->regenerate();
        $account = $request->user();
        $request->session()->put('account_version', $account->session_version);
        $destination = $request->input('returnTo') === '/seguridad' ? '/seguridad' : $account->destination();

        return $request->expectsJson()
            ? response()->json(['name' => $account->name, 'username' => $account->username, 'role' => $account->role, 'destination' => $destination])
            : redirect($destination);
    }
}
