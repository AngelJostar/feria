<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MobileMovementController extends Controller
{
    public function show(Request $request, string $reference): JsonResponse
    {
        abort_unless(Str::isUuid($reference), 404);
        $accountId = $request->user()->id;

        foreach ([
            'base-mainnet' => 'customer_mainnet_history',
            'ethereum-mainnet' => 'customer_usdt_history',
        ] as $network => $table) {
            $row = DB::table($table)->where('account_id', $accountId)->where('circle_id', $reference)->first();
            if ($row) {
                return response()->json([
                    'movement' => (array) $row + ['network' => $network],
                ])->header('Cache-Control', 'no-store, private');
            }
        }

        abort(404, 'Movimiento no encontrado.');
    }
}
