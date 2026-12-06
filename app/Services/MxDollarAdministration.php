<?php

namespace App\Services;

use Brick\Math\BigInteger;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;
use Throwable;

class MxDollarAdministration
{
    public function __construct(private MxDollarChain $chain) {}

    /** @return array<string, mixed> */
    public function overview(?array $snapshot = null): array
    {
        $snapshot ??= $this->chain->snapshot();
        $customers = DB::table('customer_mx_dollar_wallets as wallets')->join('demo_accounts as accounts', 'accounts.id', '=', 'wallets.account_id')
            ->where('accounts.role', 'USER')->where('wallets.network', config('mx-dollar.network'))->where('wallets.chain_id', config('mx-dollar.chain_id'))
            ->orderBy('accounts.name')->orderBy('accounts.id')->limit(500)
            ->get(['accounts.id', 'accounts.name', 'accounts.username', 'wallets.address'])->all();

        return [
            'network' => ['name' => config('mx-dollar.network_name'), 'chainId' => config('mx-dollar.chain_id'), 'contractAddress' => CustomerMxDollarWallets::contractAddress(), 'treasuryAddress' => MxDollarChain::TREASURY, 'testnet' => config('mx-dollar.testnet')],
            'economics' => config('mx-dollar.economics'),
            'chain' => $snapshot,
            'indexing' => $this->indexing($snapshot),
            'history' => $this->sameContract(DB::table($this->stateTable())->where('id', 1)->first()) ? $this->history($this->eventsTable(), config('mx-dollar.explorer_url')) : [],
            'legacy' => $this->legacyArchive(),
            'customers' => $customers,
            'reserve' => ['simulation' => true, 'readOnly' => true, 'balance' => MxDollarChain::amount(DB::table('mx_dollar_simulated_reserve')->where('id', 1)->value('balance_units'), 2),
                'entries' => DB::table('mx_dollar_reserve_entries as entries')->join('demo_accounts as actors', 'actors.id', '=', 'entries.actor_id')->orderByDesc('entries.created_at')->orderByDesc('entries.id')->limit(100)->get(['entries.*', 'actors.name as actor_name'])->map(fn (stdClass $row): array => $this->reserveView($row))->all()],
            'redemptions' => DB::table('mx_dollar_redemptions as entries')->join('demo_accounts as customers', 'customers.id', '=', 'entries.account_id')->orderByDesc('entries.created_at')->orderByDesc('entries.id')->limit(100)->get(['entries.*', 'customers.name as customer_name'])->map(fn (stdClass $row): array => $this->redemptionView($row))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function synchronize(): array
    {
        $snapshot = $this->chain->snapshot();
        $error = null;
        if ($snapshot['available'] && $this->deploymentBlock() !== null) {
            try {
                $this->indexBatch($snapshot['blockNumber']);
            } catch (Throwable) {
                $error = 'La sincronización quedó incompleta. Puedes continuar desde el último bloque guardado.';
            }
        }

        $indexing = $this->indexing($snapshot);

        return ['chain' => $snapshot, 'indexing' => $indexing, 'syncError' => $error ?? $indexing['error']];
    }

    /** @return array<string, mixed> */
    public function indexing(array $snapshot): array
    {
        $state = DB::table($this->stateTable())->where('id', 1)->first();
        if (! $this->sameContract($state)) {
            return ['configured' => false, 'startBlock' => $this->deploymentBlock(), 'nextBlock' => null,
                'confirmedBlock' => $snapshot['blockNumber'], 'complete' => false, 'issued' => null, 'burned' => null,
                'error' => 'El historial pertenece a otro contrato. Revisa la configuración de MX$.', 'updatedAt' => null];
        }
        $next = $state->next_block !== null ? (int) $state->next_block : $this->deploymentBlock();
        $caughtUp = $snapshot['available'] && $state->next_block !== null && $next === $snapshot['blockNumber'] + 1 && $state->last_block_hash === $snapshot['blockHash'];
        $reconciled = $snapshot['available'] && BigInteger::of($state->issued_units)->minus($state->burned_units)->isEqualTo(MxDollarChain::units($snapshot['supply']));
        $complete = $caughtUp && $reconciled;

        return ['configured' => $this->deploymentBlock() !== null, 'startBlock' => $this->deploymentBlock(),
            'nextBlock' => $next, 'confirmedBlock' => $snapshot['blockNumber'], 'complete' => $complete,
            'issued' => $complete ? MxDollarChain::amount($state->issued_units) : null,
            'burned' => $complete ? MxDollarChain::amount($state->burned_units) : null,
            'error' => $caughtUp && ! $reconciled ? 'El historial no coincide con el suministro del contrato. Los totales requieren revisión.' : null,
            'updatedAt' => $state->updated_at];
    }

    private function indexBatch(int $target): bool
    {
        $state = DB::table($this->stateTable())->where('id', 1)->first();
        if (! $this->sameContract($state)) {
            throw new RuntimeException('El historial pertenece a otro contrato.');
        }
        $start = $this->deploymentBlock();
        $from = $state->next_block !== null ? (int) $state->next_block : $start;
        $calls = [];
        $ranges = [];
        $rangeSize = config('mx-dollar.chain_id') === 8453 ? 5000 : 200;
        $to = min($from + $rangeSize * 5 - 1, $target);
        for ($rangeFrom = $from; $rangeFrom <= $to; $rangeFrom += $rangeSize) {
            $rangeTo = min($rangeFrom + $rangeSize - 1, $to);
            $ranges[] = ['from' => $rangeFrom, 'to' => $rangeTo, 'logsIndex' => count($calls), 'headerIndex' => count($calls) + 1];
            $calls[] = ['eth_getLogs', [['address' => CustomerMxDollarWallets::contractAddress(), 'fromBlock' => '0x'.dechex($rangeFrom), 'toBlock' => '0x'.dechex($rangeTo), 'topics' => [MxDollarChain::TRANSFER]]]];
            $calls[] = ['eth_getBlockByNumber', ['0x'.dechex($rangeTo), false]];
        }
        $checkpointIndex = count($calls);
        if ($state->last_block_hash !== null) {
            $calls[] = ['eth_getBlockByNumber', ['0x'.dechex($from - 1), false]];
        }
        if ($calls === []) {
            return false;
        }
        $results = $this->chain->rpc($calls);
        if ($state->last_block_hash !== null) {
            if ($this->chain->blockHash($results[$checkpointIndex], $from - 1) !== $state->last_block_hash) {
                return $this->resetIndex($state, $start);
            }
        }
        if ($from > $target) {
            return false;
        }
        $events = [];
        $expectedHashes = [];
        if ($state->last_block_hash !== null) {
            $expectedHashes[$from - 1] = $state->last_block_hash;
        }
        foreach ($ranges as $range) {
            $logs = $results[$range['logsIndex']];
            $expectedHashes[$range['to']] = $this->chain->blockHash($results[$range['headerIndex']], $range['to']);
            if (! is_array($logs) || ! array_is_list($logs)) {
                throw new RuntimeException('Eventos incompletos.');
            }
            foreach ($logs as $log) {
                $event = $this->event($log, $range['from'], $range['to']);
                $eventBlock = $event['block_number'];
                if (isset($expectedHashes[$eventBlock]) && $expectedHashes[$eventBlock] !== $event['block_hash']) {
                    throw new RuntimeException('Los eventos pertenecen a ramas distintas.');
                }
                $expectedHashes[$eventBlock] = $event['block_hash'];
                $events[] = $event;
            }
        }
        $hash = $expectedHashes[$to];
        foreach (array_chunk($expectedHashes, 50, true) as $hashes) {
            $headers = $this->chain->rpc(array_map(fn (int $block): array => ['eth_getBlockByNumber', ['0x'.dechex($block), false]], array_keys($hashes)));
            foreach (array_keys($hashes) as $index => $block) {
                if ($this->chain->blockHash($headers[$index], $block) !== $hashes[$block]) {
                    if ($block === $from - 1) {
                        return $this->resetIndex($state, $start);
                    }
                    throw new RuntimeException('El bloque cambió durante la consulta.');
                }
            }
        }

        return DB::transaction(function () use ($state, $events, $hash, $to, $target): bool {
            $current = DB::table($this->stateTable())->where('id', 1)->lockForUpdate()->first();
            if (! $this->sameCursor($current, $state)) {
                return true;
            }
            $issued = BigInteger::of($state->issued_units);
            $burned = BigInteger::of($state->burned_units);
            foreach ($events as $event) {
                $existing = DB::table($this->eventsTable())->where('transaction_hash', $event['transaction_hash'])->where('log_index', $event['log_index'])->first();
                if ($existing) {
                    foreach (['block_hash', 'from_address', 'to_address', 'amount_units'] as $field) {
                        if ($event[$field] !== $existing->$field) {
                            throw new RuntimeException('Evento duplicado con contenido diferente.');
                        }
                    }

                    continue;
                }
                DB::table($this->eventsTable())->insert($event);
                if ($event['type'] === 'mint') {
                    $issued = $issued->plus($event['amount_units']);
                } elseif ($event['type'] === 'burn') {
                    $burned = $burned->plus($event['amount_units']);
                }
            }
            DB::table($this->stateTable())->where('id', 1)->update(['contract_address' => CustomerMxDollarWallets::contractAddress(), 'next_block' => $to + 1, 'last_block_hash' => $hash, 'issued_units' => (string) $issued, 'burned_units' => (string) $burned, 'updated_at' => now()]);

            return $to < $target;
        }, 3);
    }

    private function sameCursor(stdClass $left, stdClass $right): bool
    {
        return $left->contract_address === $right->contract_address && $left->next_block === $right->next_block && $left->last_block_hash === $right->last_block_hash
            && $left->issued_units === $right->issued_units && $left->burned_units === $right->burned_units;
    }

    private function resetIndex(stdClass $expected, int $start): bool
    {
        return DB::transaction(function () use ($expected, $start): bool {
            $current = DB::table($this->stateTable())->where('id', 1)->lockForUpdate()->first();
            if ($this->sameCursor($current, $expected)) {
                DB::table($this->eventsTable())->delete();
                DB::table($this->stateTable())->where('id', 1)->update(['next_block' => $start, 'last_block_hash' => null, 'issued_units' => '0', 'burned_units' => '0', 'updated_at' => now()]);
            }

            return true;
        }, 3);
    }

    /** @return array<string, mixed> */
    private function event(mixed $log, int $from, int $to): array
    {
        if (! is_array($log) || strtolower($log['address'] ?? '') !== CustomerMxDollarWallets::contractAddress() || ($log['removed'] ?? false) !== false
            || ! is_array($log['topics'] ?? null) || count($log['topics']) !== 3 || strtolower($log['topics'][0]) !== MxDollarChain::TRANSFER
            || ! preg_match('/^0x0{24}[0-9a-fA-F]{40}$/D', $log['topics'][1]) || ! preg_match('/^0x0{24}[0-9a-fA-F]{40}$/D', $log['topics'][2])
            || ! preg_match('/^0x[0-9a-fA-F]{64}$/D', $log['transactionHash'] ?? '') || ! preg_match('/^0x[0-9a-fA-F]{64}$/D', $log['blockHash'] ?? '')) {
            throw new RuntimeException('Evento de MX$ inválido.');
        }
        $block = $this->chain->number($log['blockNumber'] ?? null);
        if ($block < $from || $block > $to) {
            throw new RuntimeException('Evento fuera del rango solicitado.');
        }
        $sender = '0x'.strtolower(substr($log['topics'][1], -40));
        $recipient = '0x'.strtolower(substr($log['topics'][2], -40));

        return ['transaction_hash' => strtolower($log['transactionHash']), 'log_index' => $this->chain->number($log['logIndex'] ?? null),
            'block_number' => $block, 'block_hash' => strtolower($log['blockHash']), 'type' => $sender === MxDollarChain::ZERO ? 'mint' : ($recipient === MxDollarChain::ZERO ? 'burn' : 'transfer'),
            'from_address' => $sender, 'to_address' => $recipient, 'amount_units' => $this->chain->word($log['data'] ?? null), 'indexed_at' => now()];
    }

    private function deploymentBlock(): ?int
    {
        $block = config('mx-dollar.deployment_block');

        return is_numeric($block) && (int) $block > 0 ? (int) $block : null;
    }

    private function sameContract(stdClass $state): bool
    {
        return $state->contract_address === null || $state->contract_address === CustomerMxDollarWallets::contractAddress();
    }

    private function stateTable(): string
    {
        return config('mx-dollar.chain_id') === 8453 ? 'mx_dollar_mainnet_index_state' : 'mx_dollar_index_state';
    }

    private function eventsTable(): string
    {
        return config('mx-dollar.chain_id') === 8453 ? 'mx_dollar_mainnet_chain_events' : 'mx_dollar_chain_events';
    }

    /** @return list<array<string, mixed>> */
    private function history(string $table, string $explorer = 'https://sepolia.basescan.org'): array
    {
        return DB::table($table)->orderByDesc('block_number')->orderByDesc('log_index')->limit(100)->get()->map(fn (stdClass $row): array => [
            'id' => $row->id, 'type' => $row->type, 'amount' => MxDollarChain::amount($row->amount_units),
            'from' => $row->from_address, 'to' => $row->to_address, 'transactionHash' => $row->transaction_hash,
            'blockNumber' => (int) $row->block_number, 'logIndex' => (int) $row->log_index,
            'explorerUrl' => $explorer.'/tx/'.$row->transaction_hash,
        ])->all();
    }

    /** @return array<string, mixed> */
    private function legacyArchive(): array
    {
        $state = DB::table('mxnt_index_state')->where('id', 1)->first();

        return ['symbol' => 'MXNT', 'contractAddress' => CustomerMxDollarWallets::LEGACY_CONTRACT_ADDRESS,
            'readOnly' => true, 'updatedAt' => $state->updated_at,
            'issued' => $state->next_block === null ? null : MxDollarChain::amount($state->issued_units),
            'burned' => $state->next_block === null ? null : MxDollarChain::amount($state->burned_units),
            'history' => $this->history('mxnt_chain_events')];
    }

    public function rejectSimulationWrite(): never
    {
        abort(409, 'MX$ tiene precio variable, sin respaldo 1:1 ni canje garantizado. Las simulaciones anteriores son de solo lectura.');
    }

    /** @return array<string, mixed> */
    private function reserveView(stdClass $row): array
    {
        return ['id' => $row->id, 'type' => $row->type, 'amount' => MxDollarChain::amount($row->amount_units, 2), 'reference' => $row->reference, 'reason' => $row->reason, 'actorId' => $row->actor_id, 'actorName' => $row->actor_name ?? null, 'simulation' => true, 'readOnly' => true, 'createdAt' => $row->created_at];
    }

    /** @return array<string, mixed> */
    private function redemptionView(stdClass $row): array
    {
        return ['id' => $row->id, 'accountId' => $row->account_id, 'customerName' => $row->customer_name ?? null, 'address' => $row->address, 'amount' => MxDollarChain::amount($row->amount_units), 'reference' => $row->reference, 'reason' => $row->reason, 'actorId' => $row->actor_id, 'simulation' => true, 'readOnly' => true, 'status' => $row->status, 'createdAt' => $row->created_at, 'cancelledBy' => $row->cancelled_by, 'cancellationReason' => $row->cancellation_reason, 'cancelledAt' => $row->cancelled_at];
    }
}
