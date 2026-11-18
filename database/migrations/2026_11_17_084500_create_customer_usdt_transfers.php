<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_usdt_transfers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('quote_id')->unique();
            $table->uuid('wallet_id');
            $table->string('source_address', 42);
            $table->string('destination', 42);
            $table->decimal('amount', 36, 6);
            $table->uuid('token_id');
            $table->string('state', 32)->default('DRAFT');
            $table->uuid('circle_id')->nullable()->unique();
            $table->string('tx_hash', 66)->nullable()->unique();
            $table->decimal('actual_fee', 38, 18)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->index(['account_id', 'created_at']);
        });
        Schema::create('customer_transfer_reservations', function (Blueprint $table): void {
            $table->string('network', 8);
            $table->uuid('transfer_id');
            $table->uuid('account_id');
            $table->string('asset', 12);
            $table->decimal('amount', 36, 6);
            $table->string('state', 16)->default('HELD');
            $table->timestamp('created_at');
            $table->timestamp('expires_at');
            $table->timestamp('closed_at')->nullable();
            $table->primary(['network', 'transfer_id']);
            $table->foreign('transfer_id')->references('id')->on('customer_usdt_transfers');
            $table->index(['state', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_transfer_reservations');
        Schema::dropIfExists('customer_usdt_transfers');
    }
};
