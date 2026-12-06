<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_mx_dollar_wallets', function (Blueprint $table): void {
            $table->foreignUuid('account_id')->constrained('demo_accounts')->restrictOnDelete();
            $table->string('network', 32);
            $table->unsignedInteger('chain_id');
            $table->string('address', 42)->unique();
            $table->text('encrypted_private_key');
            $table->string('amount', 80)->nullable();
            $table->string('balance_contract_address', 42)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->primary(['account_id', 'network']);
        });
        DB::table('customer_mx_dollar_wallets')->insertUsing(
            ['account_id', 'network', 'chain_id', 'address', 'encrypted_private_key', 'created_at', 'updated_at'],
            DB::table('customer_mxnt_wallets')->select(['account_id', 'network', 'chain_id', 'address', 'encrypted_private_key', 'created_at', 'updated_at'])
        );
        Schema::create('mx_dollar_index_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('contract_address', 42)->nullable();
            $table->unsignedBigInteger('next_block')->nullable();
            $table->string('last_block_hash', 66)->nullable();
            $table->string('issued_units', 80)->default('0');
            $table->string('burned_units', 80)->default('0');
            $table->timestamp('updated_at')->nullable();
        });
        DB::table('mx_dollar_index_state')->insert(['id' => 1]);
        Schema::create('mx_dollar_chain_events', function (Blueprint $table): void {
            $table->id();
            $table->string('transaction_hash', 66);
            $table->unsignedInteger('log_index');
            $table->unsignedBigInteger('block_number')->index();
            $table->string('block_hash', 66);
            $table->string('type', 16);
            $table->string('from_address', 42);
            $table->string('to_address', 42);
            $table->string('amount_units', 80);
            $table->timestamp('indexed_at');
            $table->unique(['transaction_hash', 'log_index']);
        });
        Schema::create('mx_dollar_simulated_reserve', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('balance_units', 80)->default('0');
        });
        DB::table('mx_dollar_simulated_reserve')->insert(['id' => 1]);
        Schema::create('mx_dollar_reserve_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('idempotency_key')->unique();
            $table->foreignUuid('actor_id')->constrained('demo_accounts')->restrictOnDelete();
            $table->string('type', 16);
            $table->string('amount_units', 80);
            $table->string('reference', 160);
            $table->string('reason', 500);
            $table->boolean('simulation')->default(true);
            $table->timestamp('created_at')->index();
        });
        Schema::create('mx_dollar_redemptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('idempotency_key')->unique();
            $table->foreignUuid('actor_id')->constrained('demo_accounts')->restrictOnDelete();
            $table->foreignUuid('account_id')->constrained('demo_accounts')->restrictOnDelete();
            $table->string('address', 42);
            $table->string('amount_units', 80);
            $table->string('reference', 160);
            $table->string('reason', 500);
            $table->string('status', 16)->default('requested');
            $table->boolean('simulation')->default(true);
            $table->foreignUuid('cancelled_by')->nullable()->constrained('demo_accounts')->restrictOnDelete();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mx_dollar_redemptions');
        Schema::dropIfExists('mx_dollar_reserve_entries');
        Schema::dropIfExists('mx_dollar_simulated_reserve');
        Schema::dropIfExists('mx_dollar_chain_events');
        Schema::dropIfExists('mx_dollar_index_state');
        Schema::dropIfExists('customer_mx_dollar_wallets');
    }
};
