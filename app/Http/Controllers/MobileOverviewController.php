<?php

namespace App\Http\Controllers;

use App\Services\CustomerWallets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MobileOverviewController extends Controller
{
    public function overview(Request $request, CustomerWallets $wallets): JsonResponse
    {
        $base = $wallets->snapshot($request->user()->id, 'base-mainnet');
        $ethereum = $wallets->snapshot($request->user()->id, 'ethereum-mainnet');

        return $this->privateJson([
            'account' => [
                'name' => $request->user()->name,
                'username' => $request->user()->username,
                'role' => $request->user()->role,
            ],
            'wallets' => [
                $this->summary($base),
                $this->summary($ethereum),
            ],
            'recent' => collect([$base, $ethereum])->flatMap(fn (array $item) => $item['history'])
                ->sortByDesc('created_at')->take(5)->values(),
        ]);
    }

    public function wallet(Request $request, CustomerWallets $wallets): JsonResponse
    {
        $data = $request->validate([
            'network' => ['sometimes', Rule::in(array_keys(CustomerWallets::NETWORKS))],
        ]);

        return $this->privateJson($wallets->snapshot(
            $request->user()->id,
            $data['network'] ?? 'base-mainnet',
        ));
    }

    public function movements(Request $request, CustomerWallets $wallets): JsonResponse
    {
        $base = $wallets->snapshot($request->user()->id, 'base-mainnet');
        $ethereum = $wallets->snapshot($request->user()->id, 'ethereum-mainnet');
        $items = collect($base['history'])
            ->map(fn ($item) => (array) $item + ['network' => 'base-mainnet'])
            ->concat(collect($ethereum['history'])->map(
                fn ($item) => (array) $item + ['network' => 'ethereum-mainnet'],
            ))
            ->sortByDesc('created_at')->values();

        return $this->privateJson(['movements' => $items]);
    }

    private function summary(array $wallet): array
    {
        return [
            'network' => $wallet['network'],
            'networkName' => $wallet['networkName'],
            'asset' => $wallet['asset'],
            'linked' => $wallet['linked'],
            'onboarding' => $wallet['onboarding'],
            'address' => $wallet['wallet']['address'] ?? null,
            'amount' => $wallet['balance']->amount ?? null,
            'ethAmount' => $wallet['balance']->eth_amount ?? null,
            'checkedAt' => $wallet['balance']->checked_at ?? null,
        ];
    }

    private function privateJson(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'no-store, private');
    }
}
