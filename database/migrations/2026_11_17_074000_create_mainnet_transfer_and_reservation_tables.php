<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('circle_wallet_registry', function (Blueprint $table): void {
            $table->uuid('token_id')->nullable()->after('wallet_json');
        });
        Schema::create('circle_mainnet_transfers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('source');
            $table->string('source_address', 42);
            $table->string('destination', 42);
            $table->decimal('amount', 36, 6);
            $table->uuid('token_id');
            $table->string('state', 32)->default('DRAFT');
            $table->uuid('circle_id')->nullable()->unique();
            $table->string('tx_hash', 66)->nullable()->unique();
            $table->decimal('actual_fee', 38, 18)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->index(['source', 'created_at']);
        });
        Schema::create('feria_fee_reservations', function (Blueprint $table): void {
            $table->string('network', 8);
            $table->uuid('transfer_id');
            $table->uuid('account_id')->nullable();
            $table->string('asset', 12);
            $table->decimal('amount', 36, 6);
            $table->string('state', 16)->default('HELD');
            $table->timestamp('created_at');
            $table->timestamp('expires_at');
            $table->timestamp('closed_at')->nullable();
            $table->primary(['network', 'transfer_id']);
            $table->foreign('transfer_id')->references('id')->on('circle_mainnet_transfers');
            $table->index(['state', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feria_fee_reservations');
        Schema::dropIfExists('circle_mainnet_transfers');
        Schema::table('circle_wallet_registry', fn (Blueprint $table) => $table->dropColumn('token_id'));
    }
};
