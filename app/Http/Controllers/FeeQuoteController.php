<?php

namespace App\Http\Controllers;

use App\Services\CustomerUsdtTransfers;
use App\Services\CustomerWallets;
use App\Services\FeeQuotes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class FeeQuoteController extends Controller
{
    public function index(Request $request, FeeQuotes $quotes): View
    {
        return view('quotes', ['quotes' => $quotes->list($request->user()->id)]);
    }

    public function store(Request $request, FeeQuotes $quotes, CustomerUsdtTransfers $transfers): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'uuid'], 'network' => ['required', Rule::in(array_keys(CustomerWallets::NETWORKS))],
            'destination' => ['required', 'regex:/^0x[a-fA-F0-9]{40}$/D'], 'amount' => ['required', 'string', 'max:40'],
        ]);
        $quotes->create($request->user()->id, $data);

        if ($request->expectsJson()) {
            return response()->json($transfers->state($request->user()->id, $data['network']) + ['quotes' => array_values(array_filter($quotes->list($request->user()->id), fn (object $quote): bool => $quote->network === $data['network']))])
                ->header('Cache-Control', 'no-store, private');
        }

        return back()->with('notice', 'Cotización guardada por dos minutos. No se reservaron ni enviaron fondos.');
    }
}
