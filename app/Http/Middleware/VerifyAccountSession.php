<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class VerifyAccountSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->user();
        if ($account && $request->session()->get('account_version') !== $account->session_version) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            if ($request->expectsJson()) {
                return response()->json(['error' => 'Tu sesión terminó. Entra de nuevo.'], 401);
            }

            return redirect()->route('login');
        }

        return $next($request);
    }
}
