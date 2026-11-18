<?php

namespace App\Http\Controllers;

use App\Services\CustomerUsdtTransfers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CustomerUsdtTransferController extends Controller
{
    public function index(Request $r, CustomerUsdtTransfers $s): View
    {
        return view('usdt-transfers', $s->state($r->user()->id) + ['quotes' => DB::table('feria_fee_quotes')->where('account_id', $r->user()->id)->where('network', 'ethereum-mainnet')->where('state', 'READY')->where('expires_at', '>', now())->orderByDesc('observed_at')->get()]);
    }

    public function store(Request $r, CustomerUsdtTransfers $s): RedirectResponse
    {
        $a = $r->validate(['action' => ['required', Rule::in(['prepare', 'submit', 'refresh', 'discard'])]])['action'];
        $id = $r->user()->id;
        if ($a === 'prepare') {
            $d = $r->validate(['id' => ['required', 'uuid'], 'quoteId' => ['required', 'uuid']]);
            $s->prepare($id, $d);

            return back()->with('notice', 'Borrador preparado. Todavía no se enviaron fondos.');
        }if ($a === 'submit') {
            $d = $r->validate(['id' => ['required', 'uuid'], 'confirmedMainnet' => ['required', 'accepted'], 'confirmNetwork' => ['required', Rule::in(['ETH'])], 'confirmDestination' => ['required', 'regex:/^0x[a-fA-F0-9]{40}$/D'], 'confirmAmount' => ['required', 'string']]);
            $d['confirmedMainnet'] = true;
            $s->submit($id, $d);

            return back()->with('notice', 'Solicitud enviada una sola vez.');
        }$transfer = $r->validate(['id' => ['required', 'uuid']])['id'];
        $a === 'refresh' ? $s->refresh($id, $transfer) : $s->discard($id, $transfer);

        return back()->with('notice', $a === 'refresh' ? 'Estado consultado sin reenviar.' : 'Borrador descartado y reserva liberada.');
    }
}
