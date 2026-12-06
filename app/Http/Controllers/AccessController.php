<?php

namespace App\Http\Controllers;

use App\Services\AccountAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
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

    public function store(Request $request, AccountAccess $access): JsonResponse|RedirectResponse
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
        $account = $access->authenticate($request->only(['username', 'password', 'name', 'policyAccepted', 'policyVersion']), $request->input('action') === 'register');
        Auth::login($account);
        $request->session()->regenerate();
        $request->session()->put('account_version', $account->session_version);
        $destination = $request->input('returnTo') === '/seguridad' ? '/seguridad' : $account->destination();

        return $request->expectsJson()
            ? response()->json(['name' => $account->name, 'username' => $account->username, 'role' => $account->role, 'destination' => $destination])
            : redirect($destination);
    }
}
