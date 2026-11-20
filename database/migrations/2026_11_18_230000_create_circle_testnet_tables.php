<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('circle_testnet_config', function (Blueprint $table): void {
            $table->string('id', 20)->primary();
            $table->text('encrypted');
            $table->timestamp('created_at');
            $table->timestamp('verified_at');
        });
        Schema::create('circle_testnet_operations', function (Blueprint $table): void {
            $table->string('id', 120)->primary();
            $table->uuid('request_id')->unique();
            $table->string('kind', 20);
            $table->uuid('account_id')->nullable()->index();
            $table->text('payload_json');
            $table->longText('result_json')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->uuid('lease_id')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->timestamps();
        });
        Schema::create('customer_testnet_accounts', function (Blueprint $table): void {
            $table->uuid('account_id')->primary();
            $table->foreign('account_id')->references('id')->on('demo_accounts');
            $table->uuid('wallet_id')->unique();
            $table->string('address', 42)->unique();
            $table->uuid('wallet_set_id');
            $table->string('ref_id', 128)->unique();
            $table->timestamp('created_at');
        });
        Schema::create('customer_testnet_balances', function (Blueprint $table): void {
            $table->uuid('account_id')->primary();
            $table->uuid('wallet_id');
            $table->string('amount', 60)->nullable();
            $table->string('eth_amount', 60)->nullable();
            $table->timestamp('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_testnet_balances');
        Schema::dropIfExists('customer_testnet_accounts');
        Schema::dropIfExists('circle_testnet_operations');
        Schema::dropIfExists('circle_testnet_config');
    }
};
