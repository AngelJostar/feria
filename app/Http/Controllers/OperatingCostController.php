<?php

namespace App\Http\Controllers;

use App\Services\OperatingCosts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OperatingCostController extends Controller
{
    public function index(): View
    {
        return view('admin.costs');
    }

    public function show(Request $request, OperatingCosts $costs): JsonResponse|StreamedResponse
    {
        $data = $request->validate(['id' => ['nullable', 'uuid'], 'q' => ['nullable', 'string', 'max:120'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')], 'network' => ['nullable', Rule::in(['BASE', 'ETH'])], 'stage' => ['nullable', Rule::in(['WALLET_CREATION', 'INITIAL_RECEIPT'])], 'status' => ['nullable', Rule::in(['PENDING', 'CONFIRMED', 'NOT_CHARGED'])], 'payer' => ['nullable', Rule::in(['FERIA', 'EXTERNAL'])], 'page' => ['nullable', 'integer', 'min:1', 'max:100000'], 'pageSize' => ['nullable', 'integer', 'min:1', 'max:100'], 'format' => ['nullable', Rule::in(['csv'])]]);
        if (! empty($data['id'])) {
            return response()->json($costs->detail($data['id']))->header('Cache-Control', 'no-store, private');
        }
        $query = $this->query($data);
        if (($data['format'] ?? null) === 'csv') {
            return response()->streamDownload(function () use ($query): void {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                $columns = ['id' => 'ID', 'event_at' => 'Fecha UTC', 'user_handle' => 'Usuario', 'user_name' => 'Nombre', 'wallet_id' => 'Wallet ID', 'wallet_address' => 'Dirección wallet', 'network' => 'Red', 'asset' => 'Activo', 'stage' => 'Etapa', 'component' => 'Componente', 'concept' => 'Concepto', 'received_amount' => 'Monto recibido', 'provider_reference' => 'Referencia', 'tx_hash' => 'Hash', 'payer' => 'Pagador', 'fee_status' => 'Estado', 'cost_currency' => 'Moneda', 'cost_amount' => 'Importe', 'usd_amount' => 'Equivalente USD', 'fx_rate' => 'Tipo de cambio', 'fx_source' => 'Fuente', 'fx_at' => 'Fecha conversión', 'evidence' => 'Evidencia', 'version' => 'Versión'];
                fputcsv($out, array_values($columns), ',', '"', '');
                foreach ($query->orderByDesc('event_at')->orderByDesc('id')->cursor() as $row) {
                    $cells = [];
                    foreach (array_keys($columns) as $column) {
                        $value = (string) ($row->$column ?? '');
                        if (preg_match('/^[\s]*[=+@\-\t\r]/u', $value)) {
                            $value = "'".$value;
                        }$cells[] = $value;
                    }
                    fputcsv($out, $cells, ',', '"', '');
                } fclose($out);
            }, 'feria-costos-operativos.csv', ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'no-store, private']);
        }
        $summary = ['confirmedByCurrency' => [], 'confirmedUsd' => '0', 'confirmedWithoutUsd' => 0, 'pendingCount' => 0, 'notChargedCount' => 0];
        $totals = [];
        foreach ((clone $query)->where('payer', 'FERIA')->cursor() as $row) {
            if ($row->fee_status === 'PENDING') {
                $summary['pendingCount']++;
            } elseif ($row->fee_status === 'NOT_CHARGED') {
                $summary['notChargedCount']++;
            } elseif ($row->cost_amount !== null && $row->cost_currency) {
                $totals[$row->cost_currency] = $costs->add($totals[$row->cost_currency] ?? '0', $row->cost_amount);
                if ($row->usd_amount === null) {
                    $summary['confirmedWithoutUsd']++;
                } else {
                    $summary['confirmedUsd'] = $costs->add($summary['confirmedUsd'], $row->usd_amount);
                }
            }
        }
        ksort($totals);
        foreach ($totals as $currency => $amount) {
            $summary['confirmedByCurrency'][] = compact('currency', 'amount');
        }
        $total = (clone $query)->count();
        $page = (int) ($data['page'] ?? 1);
        $pageSize = (int) ($data['pageSize'] ?? 50);
        $rows = $query->orderByDesc('event_at')->orderByDesc('id')->forPage($page, $pageSize)->get()->map(fn ($row) => $costs->view($row))->all();

        return response()->json(compact('rows', 'total', 'page', 'pageSize', 'summary') + ['notice' => OperatingCosts::NOTICE])->header('Cache-Control', 'no-store, private');
    }

    private function query(array $data): Builder
    {
        $query = DB::table('feria_operating_costs');
        foreach (['network' => 'network', 'stage' => 'stage', 'status' => 'fee_status', 'payer' => 'payer'] as $key => $column) {
            if (! empty($data[$key])) {
                $query->where($column, $data[$key]);
            }
        }
        if (! empty($data['from'])) {
            $query->where('event_at', '>=', CarbonImmutable::parse($data['from'], 'America/Mexico_City')->utc()->toDateTimeString());
        }
        if (! empty($data['to'])) {
            $query->where('event_at', '<', CarbonImmutable::parse($data['to'], 'America/Mexico_City')->addDay()->utc()->toDateTimeString());
        }
        if (! empty($data['q'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $data['q']).'%';
            $query->where(function (Builder $q) use ($pattern): void {
                foreach (['user_name', 'user_handle', 'account_id', 'wallet_address', 'wallet_id', 'tx_hash', 'provider_reference'] as $column) {
                    $q->orWhereRaw("$column LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        }

        return $query;
    }

    public function store(Request $request, OperatingCosts $costs): JsonResponse
    {
        $request->validate(['action' => ['required', Rule::in(['sync', 'reconcile'])]]);
        if ($request->input('action') === 'sync') {
            return response()->json(['created' => $costs->sync($request->user()->id)]);
        }
        $data = $request->validate(['id' => ['required', 'uuid'], 'requestId' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1'], 'payer' => ['required', Rule::in(['FERIA', 'EXTERNAL'])], 'status' => ['required', Rule::in(['PENDING', 'CONFIRMED', 'NOT_CHARGED'])], 'currency' => ['nullable', 'string', 'regex:/^[A-Z][A-Z0-9]{1,11}$/D'], 'amount' => ['nullable', 'string', 'max:60'], 'evidence' => ['required', 'string', 'min:12', 'max:3000'], 'fxRate' => ['nullable', 'string', 'max:60'], 'fxSource' => ['nullable', 'string', 'min:3', 'max:300'], 'fxAt' => ['nullable', 'date', 'before_or_equal:now']]);

        return response()->json($costs->reconcile($data, $request->user()->id));
    }
}
