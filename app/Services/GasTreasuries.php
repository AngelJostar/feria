<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class GasTreasuries
{
    public const NETWORKS = [
        'ETH' => ['label' => 'Ethereum Mainnet', 'walletNetwork' => 'ethereum-mainnet', 'refId' => 'feria-gas-treasury-eth'],
        'BASE' => ['label' => 'Base Mainnet', 'walletNetwork' => 'base-mainnet', 'refId' => 'feria-gas-treasury-base'],
    ];

    public function all(CircleProvisioning $circle): array
    {
        return collect(self::NETWORKS)->map(function (array $definition, string $network) use ($circle): array {
            $row = DB::table('feria_gas_treasuries')->where('network', $network)->first();
            $audit = DB::table('feria_gas_treasury_audit')->where('network', $network)->orderByDesc('created_at')->limit(20)->get();

            return compact('network', 'definition', 'row', 'audit') + $circle->gasStatus($network);
        })->values()->all();
    }

    public function savePolicy(array $data, string $actor): void
    {
        $values = [];
        foreach (['minReserveEth', 'lowBalanceEth', 'maxAdvanceEth', 'dailyBudgetEth'] as $key) {
            $values[$key] = $this->decimal($data[$key]);
        }
        abort_if($this->compare($values['lowBalanceEth'], $values['minReserveEth']) < 0, 422, 'El aviso de saldo bajo debe cubrir la reserva mínima.');
        abort_if($this->compare($values['maxAdvanceEth'], '0') <= 0, 422, 'El máximo por adelanto debe ser positivo.');
        abort_if($this->compare($values['dailyBudgetEth'], $values['maxAdvanceEth']) < 0, 422, 'El presupuesto diario debe cubrir el máximo por adelanto.');

        $payload = json_encode($data + $values, JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($data, $values, $actor, $payload): void {
            $replay = DB::table('feria_gas_treasury_audit')->where('request_id', $data['requestId'])->first();
            if ($replay) {
                abort_unless($replay->payload_json === $payload && $replay->actor_account_id === $actor, 409, 'La referencia ya pertenece a otra solicitud.');

                return;
            }
            DB::table('feria_gas_treasuries')->insertOrIgnore([
                'network' => $data['network'], 'paused' => true, 'policy_version' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $before = DB::table('feria_gas_treasuries')->where('network', $data['network'])->lockForUpdate()->first();
            if ((int) $before->policy_version !== (int) $data['version']) {
                throw new ConflictHttpException('La política cambió. Actualiza antes de guardar.');
            }
            $version = (int) $before->policy_version + 1;
            $after = ['version' => $version, 'paused' => (bool) $data['paused']] + $values + ['evidence' => trim($data['evidence'])];
            $changed = DB::table('feria_gas_treasuries')->where('network', $data['network'])->where('policy_version', $data['version'])->update([
                'paused' => $data['paused'], 'min_reserve_eth' => $values['minReserveEth'], 'low_balance_eth' => $values['lowBalanceEth'],
                'max_advance_eth' => $values['maxAdvanceEth'], 'daily_budget_eth' => $values['dailyBudgetEth'], 'policy_version' => $version,
                'policy_request_id' => $data['requestId'], 'updated_at' => now(),
            ]);
            abort_unless($changed === 1, 409, 'La política cambió. Actualiza antes de guardar.');
            DB::table('feria_gas_treasury_audit')->insert([
                'id' => (string) Str::uuid(), 'request_id' => $data['requestId'], 'network' => $data['network'], 'actor_account_id' => $actor,
                'action' => 'POLICY', 'policy_version' => $version, 'payload_json' => $payload,
                'before_json' => json_encode($this->policy($before), JSON_THROW_ON_ERROR), 'after_json' => json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }, 3);
    }

    public function policy(?object $row): array
    {
        return [
            'version' => (int) ($row->policy_version ?? 0), 'paused' => (bool) ($row->paused ?? true),
            'minReserveEth' => $row->min_reserve_eth ?? null, 'lowBalanceEth' => $row->low_balance_eth ?? null,
            'maxAdvanceEth' => $row->max_advance_eth ?? null, 'dailyBudgetEth' => $row->daily_budget_eth ?? null,
        ];
    }

    private function decimal(mixed $value): string
    {
        abort_unless(is_string($value) && preg_match('/^(0|[1-9][0-9]{0,29})([.][0-9]{1,18})?$/D', $value), 422, 'Usa importes ETH exactos, sin comas ni exponentes.');
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $fraction = rtrim($fraction, '0');

        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }

    private function compare(string $left, string $right): int
    {
        $units = static function (string $value): string {
            [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

            return ltrim($whole.str_pad($fraction, 18, '0'), '0') ?: '0';
        };
        $a = $units($left);
        $b = $units($right);

        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }
}
