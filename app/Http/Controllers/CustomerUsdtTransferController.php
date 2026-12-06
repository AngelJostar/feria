<?php

namespace App\Http\Controllers;

use App\Services\CustomerUsdtTransfers;
use App\Services\CustomerWallets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CustomerUsdtTransferController extends Controller
{
    public function index(Request $r, CustomerUsdtTransfers $s): View|JsonResponse
    {
        $network = $this->network($r);
        $data = $s->state($r->user()->id, $network) + ['quotes' => DB::table('feria_fee_quotes')->where('account_id', $r->user()->id)->where('network', $network)->where('state', 'READY')->where('expires_at', '>', now())->orderByDesc('observed_at')->get()];

        return $r->expectsJson()
            ? response()->json($data)->header('Cache-Control', 'no-store, private')
            : view('usdt-transfers', $data);
    }

    public function store(Request $r, CustomerUsdtTransfers $s): RedirectResponse|JsonResponse
    {
        $a = $r->validate(['action' => ['required', Rule::in(['prepare', 'submit', 'refresh', 'discard'])]])['action'];
        $id = $r->user()->id;
        $network = $this->network($r);
        if ($a === 'prepare') {
            $d = $r->validate(['id' => ['required', 'uuid'], 'quoteId' => ['required', 'uuid']]);
            $d['network'] = $network;
            $s->prepare($id, $d);

            return $this->result($r, $s, 'Borrador preparado. Todavía no se enviaron fondos.');
        }if ($a === 'submit') {
            $d = $r->validate(['id' => ['required', 'uuid'], 'confirmedMainnet' => ['required', 'accepted'], 'confirmNetwork' => ['required', Rule::in(['BASE', 'ETH'])], 'confirmDestination' => ['required', 'regex:/^0x[a-fA-F0-9]{40}$/D'], 'confirmAmount' => ['required', 'string']]);
            $d['confirmedMainnet'] = true;
            $d['network'] = $network;
            $s->submit($id, $d);

            return $this->result($r, $s, 'Solicitud enviada una sola vez.');
        }$transfer = $r->validate(['id' => ['required', 'uuid']])['id'];
        $a === 'refresh' ? $s->refresh($id, $transfer, $network) : $s->discard($id, $transfer, $network);

        return $this->result($r, $s, $a === 'refresh' ? 'Estado consultado sin reenviar.' : 'Borrador descartado y reserva liberada.');
    }

    private function result(Request $request, CustomerUsdtTransfers $transfers, string $notice): RedirectResponse|JsonResponse
    {
        return $request->expectsJson() ? $this->index($request, $transfers) : back()->with('notice', $notice);
    }

    private function network(Request $request): string
    {
        return $request->validate(['network' => ['sometimes', Rule::in(array_keys(CustomerWallets::NETWORKS))]])['network'] ?? 'ethereum-mainnet';
    }
}
