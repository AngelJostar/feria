<?php

namespace App\Http\Controllers;

use App\Services\CustomerUsdtTransfers;
use App\Services\FeeQuotes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MobileTransferController extends Controller
{
    public function index(Request $request, FeeQuotes $quotes, CustomerUsdtTransfers $transfers): JsonResponse
    {
        return $this->state($request, $quotes, $transfers);
    }

    public function quote(Request $request, FeeQuotes $quotes, CustomerUsdtTransfers $transfers): JsonResponse
    {
        $data = $request->validate([
            'network' => ['required', Rule::in(['ethereum-mainnet'])],
            'destination' => ['required', 'regex:/^0x[a-fA-F0-9]{40}$/D'],
            'amount' => ['required', 'string', 'max:40'],
        ]);
        $data['id'] = (string) Str::uuid();
        $quotes->create($request->user()->id, $data);

        return $this->state($request, $quotes, $transfers, 201);
    }

    public function action(Request $request, FeeQuotes $quotes, CustomerUsdtTransfers $transfers): JsonResponse
    {
        $action = $request->validate([
            'action' => ['required', Rule::in(['prepare', 'submit', 'refresh', 'discard'])],
        ])['action'];
        $accountId = $request->user()->id;

        if ($action === 'prepare') {
            $data = $request->validate(['quoteId' => ['required', 'uuid']]);
            $transfers->prepare($accountId, ['id' => (string) Str::uuid(), 'quoteId' => $data['quoteId']]);
        } elseif ($action === 'submit') {
            $data = $request->validate([
                'id' => ['required', 'uuid'],
                'confirmedMainnet' => ['required', 'accepted'],
                'confirmNetwork' => ['required', Rule::in(['ETH'])],
                'confirmDestination' => ['required', 'regex:/^0x[a-fA-F0-9]{40}$/D'],
                'confirmAmount' => ['required', 'string', 'max:40'],
            ]);
            $data['confirmedMainnet'] = true;
            $transfers->submit($accountId, $data);
        } else {
            $id = $request->validate(['id' => ['required', 'uuid']])['id'];
            $action === 'refresh'
                ? $transfers->refresh($accountId, $id)
                : $transfers->discard($accountId, $id);
        }

        return $this->state($request, $quotes, $transfers);
    }

    private function state(Request $request, FeeQuotes $quotes, CustomerUsdtTransfers $transfers, int $status = 200): JsonResponse
    {
        return response()->json([
            'quotes' => $quotes->list($request->user()->id),
            'transfers' => $transfers->state($request->user()->id)['transfers'],
        ], $status)->header('Cache-Control', 'no-store, private');
    }
}
