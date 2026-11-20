<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MobileCheckoutController extends Controller
{
    public function show(Request $request, string $id): JsonResponse
    {
        $order = DB::table('merchant_orders')->where('id', $id)->first();
        abort_unless($order, 404);
        $profile = DB::table('merchant_profiles')->where('account_id', $order->merchant_id)->first();
        abort_unless($profile, 404);
        $state = $order->state === 'OPEN' && CarbonImmutable::parse($order->expires_at)->isPast() ? 'EXPIRED' : $order->state;

        return response()->json([
            'business' => $profile->name,
            'order' => [
                'id' => $order->id,
                'concept' => $order->concept,
                'network' => $order->network,
                'networkName' => $order->network === 'base-mainnet' ? 'Base Mainnet' : 'Ethereum Mainnet',
                'asset' => $order->asset,
                'amount' => $order->amount,
                'state' => $state,
                'expiresAt' => $order->expires_at,
                'txHash' => $order->tx_hash,
                'mine' => $order->merchant_id === $request->user()->id,
            ],
            'paymentEnabled' => false,
        ])->header('Cache-Control', 'no-store, private');
    }
}
