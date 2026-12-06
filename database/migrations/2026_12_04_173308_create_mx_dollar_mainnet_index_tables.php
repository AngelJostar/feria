<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mx_dollar_mainnet_index_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('contract_address', 42)->nullable();
            $table->unsignedBigInteger('next_block')->nullable();
            $table->string('last_block_hash', 66)->nullable();
            $table->string('issued_units', 80)->default('0');
            $table->string('burned_units', 80)->default('0');
            $table->timestamp('updated_at')->nullable();
        });
        DB::table('mx_dollar_mainnet_index_state')->insert(['id' => 1]);
        Schema::create('mx_dollar_mainnet_chain_events', function (Blueprint $table): void {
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
            $table->unique(['transaction_hash', 'log_index'], 'mx_dollar_mainnet_event_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mx_dollar_mainnet_chain_events');
        Schema::dropIfExists('mx_dollar_mainnet_index_state');
    }
};
