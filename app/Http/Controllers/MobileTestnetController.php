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
        $action === 'provision' ? $testnet->provision($request->user()->id) : $testnet->refresh($request->user()->id);

        return $this->show($request, $testnet);
    }
}
