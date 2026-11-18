<?php

namespace App\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CatalogController extends Controller
{
    public function index(): View
    {
        return view('admin.catalog', ['catalog' => $this->snapshot()]);
    }

    public function show(): JsonResponse
    {
        return response()->json($this->snapshot());
    }

    private function snapshot(): array
    {
        return DB::transaction(function (): array {
            $control = DB::table('feria_catalog_control')->where('id', 'catalog')->sharedLock()->first();
            abort_unless($control, 503, 'Inicializa el catálogo antes de continuar.');

            return [
                'version' => $control->version,
                'assets' => DB::table('feria_assets')->orderBy('symbol')->get(),
                'networks' => DB::table('feria_networks')->orderBy('environment')->orderBy('name')->get(),
                'pairs' => DB::table('feria_asset_networks')->orderBy('network_id')->orderBy('asset_id')->get(),
                'audit' => DB::table('feria_catalog_audit')->orderByDesc('version')->limit(50)->get(),
            ];
        });
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['create-asset', 'create-network', 'create-pair', 'update-pair'])],
            'key' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:0'], 'data' => ['required', 'array'],
        ]);
        $fingerprint = hash('sha256', json_encode([$input['action'], $input['version'], $input['data']], JSON_THROW_ON_ERROR));
        try {
            $replayed = DB::transaction(function () use ($input, $fingerprint, $request): bool {
                $control = DB::table('feria_catalog_control')->where('id', 'catalog')->lockForUpdate()->first();
                abort_unless($control, 503, 'Inicializa el catálogo.');
                $prior = DB::table('feria_catalog_audit')->where('request_id', $input['key'])->first();
                if ($prior) {
                    abort_unless(hash_equals($prior->fingerprint, $fingerprint), 409, 'Esta referencia pertenece a otro cambio.');

                    return true;
                }
                abort_unless($control->version === $input['version'], 409, 'El catálogo cambió en otra sesión. Actualiza antes de guardar.');
                [$table,$row,$before] = $this->validateMutation($input['action'], $input['data']);
                if ($before) {
                    DB::table($table)->where('id', $row['id'])->update($row);
                } else {
                    DB::table($table)->insert($row);
                }
                DB::table('feria_catalog_control')->where('id', 'catalog')->update(['version' => $control->version + 1, 'updated_at' => now()]);
                DB::table('feria_catalog_audit')->insert([
                    'request_id' => $input['key'], 'fingerprint' => $fingerprint, 'version' => $control->version + 1,
                    'actor' => $request->user()->username, 'action' => $input['action'], 'entity_id' => $row['id'],
                    'before_json' => $before ? json_encode($before, JSON_THROW_ON_ERROR) : null,
                    'after_json' => json_encode($row, JSON_THROW_ON_ERROR), 'created_at' => now(),
                ]);

                return false;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Ese identificador, activo o contrato ya está registrado.');
        }

        return response()->json($this->snapshot() + ['replayed' => $replayed]);
    }

    private function validateMutation(string $action, array $data): array
    {
        $id = ['required', 'string', 'regex:/^[a-z][a-z0-9-]{1,63}$/D'];
        if ($action === 'create-asset') {
            $row = Validator::make($data, ['id' => $id, 'name' => ['required', 'string', 'max:80'], 'symbol' => ['required', 'string', 'regex:/^[A-Z0-9]{1,12}$/D']])->validate();

            return ['feria_assets', $row, null];
        }
        if ($action === 'create-network') {
            $row = Validator::make($data, [
                'id' => $id, 'name' => ['required', 'string', 'max:80'], 'family' => ['required', Rule::in(['evm', 'solana', 'bitcoin', 'tron', 'other'])],
                'environment' => ['required', Rule::in(['mainnet', 'testnet'])], 'chain_ref' => ['required', 'string', 'max:120'],
                'provider' => ['required', Rule::in(['circle', 'unassigned'])], 'provider_code' => ['nullable', 'string', 'max:32'],
                'gas_asset' => ['required', 'exists:feria_assets,id'],
            ])->validate();
            $row['provider_code'] = $row['provider_code'] ?? '';
            abort_if($row['provider'] === 'circle' && $row['provider_code'] === '', 422, 'Indica el código de red de Circle.');

            return ['feria_networks', $row, null];
        }
        $before = null;
        if ($action === 'update-pair') {
            Validator::make($data, ['id' => ['required', 'string', 'exists:feria_asset_networks,id']])->validate();
            $before = (array) DB::table('feria_asset_networks')->where('id', $data['id'])->first();
            $row = $before;
        } else {
            $row = Validator::make($data, [
                'asset_id' => ['required', 'exists:feria_assets,id'], 'network_id' => ['required', 'exists:feria_networks,id'],
                'identifier' => ['required', 'string', 'max:160'], 'decimals' => ['required', 'integer', 'between:0,18'],
            ])->validate();
            $row['id'] = $row['asset_id'].'-'.$row['network_id'];
        }
        $fields = Validator::make($data, [
            'state' => ['required', Rule::in(['draft', 'testing', 'enabled', 'paused'])],
            'notes' => ['nullable', 'string', 'max:600', 'not_regex:/[\x00-\x1f]/'],
        ])->validate();
        $network = DB::table('feria_networks')->where('id', $row['network_id'])->first();
        if (! $before) {
            if ($row['identifier'] === 'native') {
                abort_unless($network->gas_asset === $row['asset_id'], 422, 'El activo nativo debe coincidir con la moneda de comisión.');
                abort_if($network->family === 'bitcoin' && ($row['asset_id'] !== 'btc' || $row['decimals'] !== 8), 422, 'Bitcoin utiliza BTC nativo con 8 decimales.');
            } elseif ($network->family === 'evm') {
                abort_unless(preg_match('/^0x[a-f0-9]{40}$/iD', $row['identifier']) && ! preg_match('/^0x0{40}$/iD', $row['identifier']), 422, 'Revisa el contrato EVM.');
                $row['identifier'] = strtolower($row['identifier']);
            } elseif ($network->family === 'bitcoin') {
                abort(422, 'Bitcoin solo admite el activo nativo.');
            } elseif ($network->family === 'solana') {
                abort_unless(preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/D', $row['identifier']), 422, 'Revisa el mint de Solana.');
            } elseif ($network->family === 'tron') {
                abort_unless(preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/D', $row['identifier']), 422, 'Revisa el contrato de Tron.');
            }
        }
        abort_if($fields['state'] === 'enabled', 422, 'El conector de esta instalación todavía no está habilitado para operar.');
        abort_if($network->environment === 'mainnet' && $fields['state'] === 'testing', 422, 'Las pruebas de tokens sin valor se realizan en Testnet.');
        $row['state'] = $fields['state'];
        $row['notes'] = $fields['notes'] ?? '';

        return ['feria_asset_networks', $row, $before];
    }
}
