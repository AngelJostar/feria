<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('circle_wallet_operations', function (Blueprint $t) {
            $t->string('id', 120)->primary();
            $t->uuid('request_id')->unique();
            $t->string('kind', 20);
            $t->string('network', 32)->nullable();
            $t->uuid('account_id')->nullable();
            $t->text('payload_json');
            $t->longText('result_json')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->uuid('lease_id')->nullable();
            $t->timestamp('lease_until')->nullable();
            $t->timestamps();
        });
        Schema::create('circle_wallet_registry', function (Blueprint $t) {
            $t->string('purpose', 120)->primary();
            $t->uuid('wallet_id')->unique();
            $t->string('address', 42)->unique();
            $t->string('network', 32);
            $t->uuid('account_id')->nullable();
            $t->text('wallet_json');
            $t->string('amount', 60)->nullable();
            $t->string('eth_amount', 60)->nullable();
            $t->timestamp('balance_at')->nullable();
            $t->timestamp('verified_at');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('circle_wallet_registry');
        Schema::dropIfExists('circle_wallet_operations');
    }
};
