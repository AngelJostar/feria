<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feria_gas_treasuries', function (Blueprint $table): void {
            $table->string('network', 8)->primary();
            $table->boolean('paused')->default(true);
            $table->string('min_reserve_eth', 60)->nullable();
            $table->string('low_balance_eth', 60)->nullable();
            $table->string('max_advance_eth', 60)->nullable();
            $table->string('daily_budget_eth', 60)->nullable();
            $table->unsignedInteger('policy_version')->default(0);
            $table->uuid('policy_request_id')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('feria_gas_treasury_audit', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('request_id')->unique();
            $table->string('network', 8);
            $table->uuid('actor_account_id');
            $table->string('action', 24);
            $table->unsignedInteger('policy_version')->nullable();
            $table->longText('payload_json');
            $table->longText('before_json')->nullable();
            $table->longText('after_json');
            $table->timestamp('created_at');
            $table->foreign('network')->references('network')->on('feria_gas_treasuries');
            $table->index(['network', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feria_gas_treasury_audit');
        Schema::dropIfExists('feria_gas_treasuries');
    }
};
