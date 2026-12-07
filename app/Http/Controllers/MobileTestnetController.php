<?php

namespace App\Http\Controllers;

use App\Services\CircleTestnet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MobileTestnetController extends Controller
{
    public function show(Request $request, CircleTestnet $testnet): JsonResponse
    {
        return response()->json($testnet->snapshot($request->user()->id))->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, CircleTestnet $testnet): JsonResponse
    {
        $action = $request->validate(['action' => ['required', Rule::in(['provision', 'refresh'])]])['action'];
        abort_unless($testnet->configured(), 409, 'La conexión de Circle Testnet todavía debe configurarse en Laravel antes de crear esta billetera.');
        $action === 'provision' ? $testnet->provision($request->user()->id) : $testnet->refresh($request->user()->id);

        return $this->show($request, $testnet);
    }
}
