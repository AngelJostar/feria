<?php

namespace App\Services;

use App\Jobs\ProvisionCustomerWallet;
use App\Models\FeriaAccount;
use Illuminate\Support\Facades\DB;

class CustomerWalletProvisioning
{
    public function configured(): bool
    {
        return DB::table('circle_mainnet_config')->where('id', 'mainnet')->exists();
    }

    public function reviewRequired(string $accountId, string $network): bool
    {
        if (DB::table('customer_wallet_provisioning')->where('account_id', $accountId)->where('network', $network)->where('status', 'review')->exists()) {
            return true;
        }

        return DB::table('circle_wallet_operations')
            ->whereIn('id', ['set', 'customer:'.$accountId.':'.$network])
            ->whereNull('result_json')
            ->where('submitted_at', '<=', now()->subHour())
            ->exists();
    }

    public function dispatchFor(FeriaAccount $account): void
    {
        if ($account->role !== 'USER' || ! $this->configured()) {
            return;
        }

        foreach ($this->missingNetworks($account) as $network) {
            if (! $this->reviewRequired($account->id, $network)) {
                DB::table('customer_wallet_provisioning')->insertOrIgnore([
                    'account_id' => $account->id, 'network' => $network, 'status' => 'queued',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                ProvisionCustomerWallet::dispatch($account->id, $network)->afterCommit();
            }
        }
    }

    public function markForReview(string $accountId, string $network): void
    {
        if (! FeriaAccount::query()->whereKey($accountId)->exists()) {
            return;
        }

        DB::table('customer_wallet_provisioning')->upsert([
            'account_id' => $accountId, 'network' => $network, 'status' => 'review',
            'created_at' => now(), 'updated_at' => now(),
        ], ['account_id', 'network'], ['status', 'updated_at']);
    }

    public function completed(string $accountId, string $network): void
    {
        DB::table('customer_wallet_provisioning')->where('account_id', $accountId)->where('network', $network)->delete();
    }

    public function dispatchMissing(): int
    {
        if (! $this->configured()) {
            return 0;
        }

        $count = 0;
        foreach (FeriaAccount::query()->where('role', 'USER')->lazyById(100) as $account) {
            if ($this->missingNetworks($account) !== []) {
                $this->dispatchFor($account);
                $count++;
            }
        }

        return $count;
    }

    /** @return list<string> */
    private function missingNetworks(FeriaAccount $account): array
    {
        $networks = [];
        foreach (CustomerWallets::NETWORKS as $network => $definition) {
            if (! DB::table('customer_'.$definition['table'].'_accounts')->where('account_id', $account->id)->exists()) {
                $networks[] = $network;
            }
        }

        return $networks;
    }
}
