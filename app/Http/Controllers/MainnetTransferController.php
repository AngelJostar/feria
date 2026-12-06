<?php

namespace App\Http\Controllers;

use App\Services\CircleProvisioning;
use App\Services\MainnetTransfers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MainnetTransferController extends Controller
{
    public function index(MainnetTransfers $transfers, CircleProvisioning $circle): View
    {
        return view('admin.mainnet-transfers', array_merge($transfers->state(), [
            'connection' => DB::table('circle_mainnet_config')->where('id', 'mainnet')->first(['created_at', 'verified_at']),
            'treasury' => $circle->status(),
        ]));
    }

    public function reservations(): View
    {
        $rows = DB::table('feria_fee_reservations as r')
            ->leftJoin('demo_accounts as a', 'a.id', '=', 'r.account_id')
            ->select('r.*', 'a.username')->orderByDesc('r.created_at')->limit(50)->get();

        return view('admin.reservations', compact('rows'));
    }

    public function store(Request $request, MainnetTransfers $transfers): RedirectResponse|JsonResponse
    {
        $action = $request->validate(['action' => ['required', Rule::in(['balance', 'prepare', 'submit', 'refresh', 'discard'])]])['action'];
        if ($action === 'balance') {
            $transfers->refreshBalance();

            return $this->respond($request, 'Saldo USDC y ETH actualizado desde Circle.');
        }
        if ($action === 'prepare') {
            $data = $request->validate([
                'id' => ['required', 'uuid'], 'destination' => ['required', 'regex:/^0x[a-fA-F0-9]{40}$/D'],
                'amount' => ['required', 'string', 'max:40'],
            ]);
            $transfers->prepare($data);

            return $this->respond($request, 'Borrador preparado. Todavía no se enviaron fondos.');
        }
        if ($action === 'submit') {
            $data = $request->validate([
                'id' => ['required', 'uuid'], 'confirmNetwork' => ['required', Rule::in(['BASE'])],
                'confirmDestination' => ['required', 'regex:/^0x[a-fA-F0-9]{40}$/D'], 'confirmAmount' => ['required', 'string', 'max:40'],
                'confirmRealTransfer' => ['required', 'accepted'],
            ]);
            $transfers->submit($data);

            return $this->respond($request, 'Solicitud enviada una sola vez. Actualiza el resultado hasta obtener confirmación final.');
        }
        $id = $request->validate(['id' => ['required', 'uuid']])['id'];
        if ($action === 'refresh') {
            $transfers->refresh($id);

            return $this->respond($request, 'Estado consultado sin repetir el envío.');
        }
        $transfers->discard($id);

        return $this->respond($request, 'Borrador descartado y reserva liberada.');
    }

    private function respond(Request $request, string $notice): RedirectResponse|JsonResponse
    {
        return $request->expectsJson() ? response()->json(compact('notice')) : back()->with('notice', $notice);
    }
}
