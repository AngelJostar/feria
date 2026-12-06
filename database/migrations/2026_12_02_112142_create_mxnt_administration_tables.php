<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mxnt_index_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('next_block')->nullable();
            $table->string('last_block_hash', 66)->nullable();
            $table->string('issued_units', 80)->default('0');
            $table->string('burned_units', 80)->default('0');
            $table->timestamp('updated_at')->nullable();
        });
        DB::table('mxnt_index_state')->insert(['id' => 1]);
        Schema::create('mxnt_chain_events', function (Blueprint $table): void {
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
        Schema::create('mxnt_simulated_reserve', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('balance_units', 80)->default('0');
        });
        DB::table('mxnt_simulated_reserve')->insert(['id' => 1]);
        Schema::create('mxnt_reserve_entries', function (Blueprint $table): void {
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
        Schema::create('mxnt_redemptions', function (Blueprint $table): void {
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
        Schema::dropIfExists('mxnt_redemptions');
        Schema::dropIfExists('mxnt_reserve_entries');
        Schema::dropIfExists('mxnt_simulated_reserve');
        Schema::dropIfExists('mxnt_chain_events');
        Schema::dropIfExists('mxnt_index_state');
    }
};
