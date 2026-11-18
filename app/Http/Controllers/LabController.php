<?php

namespace App\Http\Controllers;

use App\Services\LabEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class LabController extends Controller
{
    public function __construct(private LabEngine $engine) {}

    private function state(): object
    {
        $row = DB::table('wallet_lab_state')->where('id', 'lab')->first();
        abort_unless($row, 503, 'Inicializa el laboratorio antes de continuar.');

        return $row;
    }

    public function index(): View
    {
        $row = $this->state();

        return view('admin.lab', ['snapshot' => $this->engine->snapshot(json_decode($row->state_json, true, 512, JSON_THROW_ON_ERROR), $row->version)]);
    }

    public function show(): JsonResponse
    {
        $row = $this->state();

        return response()->json($this->engine->snapshot(json_decode($row->state_json, true, 512, JSON_THROW_ON_ERROR), $row->version));
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate(['action' => ['required', 'string'], 'key' => ['required', 'string', 'max:100'], 'data' => ['present', 'array']]);
        $result = DB::transaction(function () use ($input): array {
            $row = DB::table('wallet_lab_state')->where('id', 'lab')->lockForUpdate()->first();
            abort_unless($row, 503, 'Inicializa el laboratorio.');
            $result = $this->engine->apply($input, json_decode($row->state_json, true, 512, JSON_THROW_ON_ERROR));
            $version = $row->version;
            if (! $result['replayed']) {
                $version++;
                DB::table('wallet_lab_state')->where('id', 'lab')->update(['version' => $version, 'state_json' => json_encode($result['state'], JSON_THROW_ON_ERROR)]);
            }

            return ['snapshot' => $this->engine->snapshot($result['state'], $version), 'eventId' => $result['eventId'], 'replayed' => $result['replayed']];
        });

        return response()->json($result);
    }
}
