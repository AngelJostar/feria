<?php

namespace App\Services;

use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class LabEngine
{
    private const UNIT = 1000000;

    public static function initial(): array
    {
        return ['users' => [], 'journals' => [], 'withdrawals' => [], 'events' => [], 'deposits' => [], 'requests' => []];
    }

    public function amount(mixed $value): int
    {
        abort_unless(is_string($value) && preg_match('/^\d{1,7}(\.\d{1,6})?$/D', $value), 422, 'Escribe un importe válido, con hasta 6 decimales y punto decimal.');
        $parts = explode('.', $value);
        $amount = (int) $parts[0] * self::UNIT + (int) str_pad($parts[1] ?? '', 6, '0');
        abort_unless($amount > 0 && $amount <= 1000000 * self::UNIT, 422, 'El importe debe ser mayor a cero y hasta 1,000,000 por operación simulada.');

        return $amount;
    }

    private function uid(string $type): string
    {
        return 'sim:'.$type.':'.Str::uuid();
    }

    private function text(mixed $value, int $max = 120): string
    {
        abort_unless(is_string($value) && trim($value) !== '' && mb_strlen(trim($value)) <= $max, 422, 'Revisa el texto de la operación.');

        return trim($value);
    }

    public function balances(array $state): array
    {
        $b = ['asset:hot' => 0];
        foreach ($state['users'] as $u) {
            $b['asset:'.$u['id']] = 0;
            $b['liab:'.$u['id'].':available'] = 0;
            $b['liab:'.$u['id'].':reserved'] = 0;
        }
        foreach ($state['journals'] as $j) {
            foreach ($j['lines'] as $line) {
                abort_unless(array_key_exists($line['account'], $b), 500, 'Cuenta contable desconocida.');
                $positive = str_starts_with($line['account'], 'asset:') ? $line['side'] === 'D' : $line['side'] === 'C';
                $b[$line['account']] += ($positive ? 1 : -1) * $line['amount'];
            }
        }

        return $b;
    }

    public function reconcile(array $state): array
    {
        $b = $this->balances($state);
        $assets = 0;
        $liabilities = 0;
        $reserved = 0;
        $committed = 0;
        $ok = true;
        foreach ($b as $key => $value) {
            if (str_starts_with($key, 'asset:')) {
                $assets += $value;
            } else {
                $liabilities += $value;
            }
            if (str_ends_with($key, ':reserved')) {
                $reserved += $value;
            }
            $ok = $ok && is_int($value) && $value >= 0;
        }
        foreach ($state['withdrawals'] as $w) {
            if (in_array($w['state'], ['SUBMITTED', 'UNKNOWN'], true)) {
                $committed += $w['amount'];
            }
        }
        foreach ($state['journals'] as $j) {
            $sum = 0;
            $ok = $ok && count($j['lines']) >= 2;
            foreach ($j['lines'] as $line) {
                $ok = $ok && is_int($line['amount']) && $line['amount'] > 0;
                $sum += ($line['side'] === 'D' ? 1 : -1) * $line['amount'];
            }
            $ok = $ok && $sum === 0;
        }
        foreach ($state['users'] as $u) {
            $held = 0;
            foreach ($state['withdrawals'] as $w) {
                if ($w['userId'] === $u['id'] && in_array($w['state'], ['RESERVED', 'APPROVED', 'SUBMITTED', 'UNKNOWN'], true)) {
                    $held += $w['amount'];
                }
            }
            $ok = $ok && $held === $b['liab:'.$u['id'].':reserved'];
        }

        return ['assets' => $assets, 'liabilities' => $liabilities, 'reserved' => $reserved, 'available' => $liabilities - $reserved,
            'hot' => $b['asset:hot'], 'deposits' => $assets - $b['asset:hot'], 'hotAvailable' => $b['asset:hot'] - $committed,
            'committed' => $committed, 'difference' => $assets - $liabilities, 'ok' => $ok && $assets === $liabilities && $b['asset:hot'] >= $committed];
    }

    public function snapshot(array $state, int $version): array
    {
        $b = $this->balances($state);

        return ['mode' => 'SIMULATED', 'asset' => 'USDC_SIM', 'version' => $version,
            'users' => array_map(fn ($u) => $u + ['available' => $b['liab:'.$u['id'].':available'], 'reserved' => $b['liab:'.$u['id'].':reserved'], 'onWallet' => $b['asset:'.$u['id']]], $state['users']),
            'withdrawals' => $state['withdrawals'], 'events' => array_reverse($state['events']),
            'journals' => $state['journals'], 'reconciliation' => $this->reconcile($state)];
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => $this->canonical($item), $value);
    }

    public function apply(array $input, array $state): array
    {
        $key = $this->text($input['key'], 100);
        abort_unless(preg_match('/^[A-Za-z0-9:_-]+$/D', $key), 422, 'Referencia inválida.');
        $fp = hash('sha256', json_encode($this->canonical(['action' => $input['action'], 'data' => $input['data']]), JSON_THROW_ON_ERROR));
        if (isset($state['requests'][$key])) {
            abort_unless(hash_equals($state['requests'][$key]['fingerprint'], $fp), 409, 'Esta referencia ya se usó con otra operación.');

            return ['state' => $state, 'eventId' => $state['requests'][$key]['eventId'], 'replayed' => true];
        }
        abort_if(count($state['requests']) >= 1000, 409, 'Este laboratorio alcanzó su límite de 1,000 solicitudes.');
        $action = $input['action'];
        $data = $input['data'];
        $eventId = '';
        $event = function (string $type, string $title, string $from, string $to, int $amount = 0, array $extra = []) use (&$state, &$eventId): string {
            $eventId = $this->uid('op');
            $state['events'][] = ['id' => $eventId, 'type' => $type, 'title' => $title, 'from' => $from, 'to' => $to, 'amount' => $amount, 'created' => now()->toISOString()] + $extra;

            return $eventId;
        };
        $post = function (string $op, string $debit, string $credit, int $amount) use (&$state): void {
            $state['journals'][] = ['id' => $this->uid('journal'), 'operationId' => $op, 'lines' => [
                ['account' => $debit, 'side' => 'D', 'amount' => $amount], ['account' => $credit, 'side' => 'C', 'amount' => $amount],
            ]];
        };
        $addUser = function (string $name) use (&$state, $event): array {
            abort_if(count($state['users']) >= 100, 422, 'Máximo de 100 usuarios de prueba.');
            $u = ['id' => 'U-'.Str::uuid(), 'name' => $name, 'wallet' => $this->uid('deposit'), 'created' => now()->toISOString()];
            $state['users'][] = $u;
            $event('create-user', 'Billetera creada', 'Plataforma', $name, 0, ['reference' => $u['wallet']]);

            return $u;
        };
        $user = function (mixed $id) use (&$state): array {
            foreach ($state['users'] as $u) {
                if ($u['id'] === $id) {
                    return $u;
                }
            }
            throw new HttpException(422, 'Selecciona un usuario existente.');
        };
        if ($action === 'create-user') {
            $addUser($this->text($data['name'] ?? null, 60));
        } elseif ($action === 'scenario') {
            abort_if(count($state['users']) > 0, 409, 'El escenario inicial sólo se carga en un laboratorio vacío.');
            $a = $addUser('Ana · demo');
            $addUser('Bruno · demo');
            $amount = 1000 * self::UNIT;
            $e = $event('deposit', 'Depósito simulado', 'Fondos ficticios', $a['name'], $amount, ['reference' => 'sim:scenario:deposit']);
            $post($e, 'asset:'.$a['id'], 'liab:'.$a['id'].':available', $amount);
            $state['deposits']['sim:scenario:deposit'] = ['userId' => $a['id'], 'amount' => $amount, 'eventId' => $e];
            $e = $event('sweep', 'Concentración de fondos', $a['name'], 'Concentradora', $amount);
            $post($e, 'asset:hot', 'asset:'.$a['id'], $amount);
        } elseif (in_array($action, ['deposit', 'transfer', 'sweep', 'withdraw'], true)) {
            $u = $user($data['userId'] ?? null);
            $amount = $this->amount($data['amount'] ?? null);
            $b = $this->balances($state);
            $available = 'liab:'.$u['id'].':available';
            $reserved = 'liab:'.$u['id'].':reserved';
            $asset = 'asset:'.$u['id'];
            if ($action === 'deposit') {
                $ref = $this->text($data['reference'] ?? null);
                abort_unless(preg_match('/^sim:[A-Za-z0-9:_-]+$/D', $ref), 422, 'La referencia del depósito debe comenzar con sim:.');
                if (isset($state['deposits'][$ref])) {
                    $prior = $state['deposits'][$ref];
                    abort_unless($prior['userId'] === $u['id'] && $prior['amount'] === $amount, 409, 'El depósito ya existe con datos distintos.');
                    $eventId = $prior['eventId'];
                } else {
                    $e = $event('deposit', 'Depósito simulado', 'Fondos ficticios', $u['name'], $amount, ['reference' => $ref]);
                    $post($e, $asset, $available, $amount);
                    $state['deposits'][$ref] = ['userId' => $u['id'], 'amount' => $amount, 'eventId' => $e];
                }
            } elseif ($action === 'sweep') {
                abort_if($b[$asset] < $amount, 422, 'La billetera de depósito no tiene suficientes fondos para concentrar.');
                $e = $event('sweep', 'Concentración de fondos', $u['name'], 'Concentradora', $amount);
                $post($e, 'asset:hot', $asset, $amount);
            } else {
                abort_if($b[$available] < $amount, 422, 'Saldo disponible insuficiente. Reduce el importe o simula un depósito.');
                if ($action === 'transfer') {
                    $target = $user($data['toUserId'] ?? null);
                    abort_if($target['id'] === $u['id'], 422, 'El origen y el destino deben ser diferentes.');
                    $e = $event('transfer', 'Transferencia interna', $u['name'], $target['name'], $amount);
                    $post($e, $available, 'liab:'.$target['id'].':available', $amount);
                } else {
                    $destination = $this->text($data['destination'] ?? null);
                    abort_unless(preg_match('/^sim:external:[A-Za-z0-9:_-]+$/D', $destination), 422, 'Usa un destino ficticio con formato sim:external:destino.');
                    $w = ['id' => $this->uid('withdrawal'), 'userId' => $u['id'], 'amount' => $amount, 'destination' => $destination, 'state' => 'RESERVED', 'txId' => null, 'created' => now()->toISOString()];
                    $state['withdrawals'][] = $w;
                    $e = $event('withdraw', 'Retiro solicitado', $u['name'], $destination, $amount, ['withdrawalId' => $w['id']]);
                    $post($e, $available, $reserved, $amount);
                }
            }
        } else {
            $transitions = [
                'approve' => [['RESERVED'], 'APPROVED', 'Retiro aprobado'],
                'broadcast' => [['APPROVED'], 'SUBMITTED', 'Envío simulado'],
                'unknown' => [['SUBMITTED'], 'UNKNOWN', 'Resultado por resolver'],
                'confirm' => [['SUBMITTED', 'UNKNOWN'], 'CONFIRMED', 'Retiro confirmado'],
                'fail' => [['SUBMITTED', 'UNKNOWN'], 'FAILED', 'Fallo definitivo simulado'],
                'cancel' => [['RESERVED', 'APPROVED'], 'CANCELED', 'Retiro cancelado'],
            ];
            abort_unless(isset($transitions[$action]), 422, 'Operación no disponible en este laboratorio.');
            $index = null;
            foreach ($state['withdrawals'] as $i => $w) {
                if ($w['id'] === ($data['withdrawalId'] ?? null)) {
                    $index = $i;
                    break;
                }
            }
            abort_if($index === null, 422, 'Retiro inexistente.');
            $w = $state['withdrawals'][$index];
            $u = $user($w['userId']);
            [$allowed,$next,$title] = $transitions[$action];
            abort_unless(in_array($w['state'], $allowed, true), 409, 'El estado del retiro cambió. Actualiza el panel antes de continuar.');
            if ($action === 'broadcast') {
                abort_if($this->reconcile($state)['hotAvailable'] < $w['amount'], 422, 'Falta liquidez en la concentradora. Concentra fondos.');
                $w['txId'] = $this->uid('tx');
            }
            $w['state'] = $next;
            $state['withdrawals'][$index] = $w;
            $e = $event($action, $title, $u['name'], $w['destination'], $w['amount'], ['withdrawalId' => $w['id'], 'reference' => $w['txId']]);
            if ($action === 'confirm') {
                $post($e, 'liab:'.$u['id'].':reserved', 'asset:hot', $w['amount']);
            }
            if (in_array($action, ['fail', 'cancel'], true)) {
                $post($e, 'liab:'.$u['id'].':reserved', 'liab:'.$u['id'].':available', $w['amount']);
            }
        }
        $state['requests'][$key] = ['fingerprint' => $fp, 'eventId' => $eventId];
        abort_unless($this->reconcile($state)['ok'], 500, 'La operación no pasó la conciliación. No se guardaron cambios.');
        abort_if(strlen(json_encode($state, JSON_THROW_ON_ERROR)) > 1500000, 409, 'El laboratorio alcanzó su límite de almacenamiento.');

        return ['state' => $state, 'eventId' => $eventId, 'replayed' => false];
    }
}
