<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchant_profiles', function (Blueprint $t) {
            $t->uuid('account_id')->primary();
            $t->foreign('account_id')->references('id')->on('demo_accounts');
            $t->uuid('owner_admin_id')->nullable()->index();
            $t->foreign('owner_admin_id')->references('id')->on('demo_accounts');
            $t->string('name', 60);
            $t->timestamp('created_at');
        });
        Schema::create('merchant_orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('merchant_id');
            $t->foreign('merchant_id')->references('account_id')->on('merchant_profiles');
            $t->uuid('request_key');
            $t->unique(['merchant_id', 'request_key']);
            $t->string('concept', 100);
            $t->enum('network', ['base-mainnet', 'ethereum-mainnet']);
            $t->enum('asset', ['USDC', 'USDT']);
            $t->string('amount', 24);
            $t->uuid('merchant_wallet_id');
            $t->string('destination_address', 42);
            $t->enum('state', ['OPEN', 'PENDING', 'PAID', 'FAILED', 'CANCELLED', 'EXPIRED'])->default('OPEN');
            $t->uuid('payer_id')->nullable();
            $t->uuid('transfer_id')->unique();
            $t->string('tx_hash', 66)->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->index(['merchant_id', 'created_at']);
        });
        Schema::create('customer_wallet_balances', function (Blueprint $t) {
            $t->uuid('account_id');
            $t->string('network', 32);
            $t->uuid('wallet_id');
            $t->string('amount', 60)->nullable();
            $t->string('eth_amount', 60)->nullable();
            $t->timestamp('checked_at');
            $t->primary(['account_id', 'network']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_wallet_balances');
        Schema::dropIfExists('merchant_orders');
        Schema::dropIfExists('merchant_profiles');
    }
};
