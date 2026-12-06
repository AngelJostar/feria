<?php

namespace App\Jobs;

use App\Models\FeriaAccount;
use App\Services\CircleProvisioning;
use App\Services\CustomerWalletProvisioning;
use App\Services\CustomerWallets;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ProvisionCustomerWallet implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 150;

    public int $uniqueFor = 3600;

    public function __construct(public string $accountId, public string $network)
    {
        $this->onConnection('wallet-provisioning');
        $this->onQueue('wallet-provisioning');
    }

    public function uniqueId(): string
    {
        return $this->accountId.':'.$this->network;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60, 180];
    }

    public function handle(CircleProvisioning $circle, CustomerWalletProvisioning $provisioning): void
    {
        $account = FeriaAccount::query()->find($this->accountId);
        if (! $account || $account->role !== 'USER' || ! $provisioning->configured()) {
            return;
        }

        $definition = CustomerWallets::NETWORKS[$this->network] ?? null;
        if (! $definition) {
            $this->fail(new RuntimeException('Red de billetera no admitida.'));

            return;
        }

        if (DB::table('customer_'.$definition['table'].'_accounts')->where('account_id', $this->accountId)->exists()) {
            $provisioning->completed($this->accountId, $this->network);

            return;
        }

        if ($provisioning->reviewRequired($this->accountId, $this->network)) {
            $this->fail(new RuntimeException('La solicitud de billetera necesita revisión antes de continuar.'));

            return;
        }

        $circle->provision($this->accountId, $this->network);
        $provisioning->completed($this->accountId, $this->network);
    }

    public function failed(?Throwable $exception): void
    {
        app(CustomerWalletProvisioning::class)->markForReview($this->accountId, $this->network);
    }
}
