<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_wallet_balances', function (Blueprint $table): void {
            $table->uuid('token_id')->nullable()->after('wallet_id');
        });
        Schema::create('feria_fee_quotes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->string('network', 32);
            $table->uuid('wallet_id');
            $table->string('destination', 42);
            $table->decimal('amount', 36, 6);
            $table->decimal('network_fee_eth', 38, 18);
            $table->decimal('buffered_fee_eth', 38, 18);
            $table->string('state', 20);
            $table->boolean('automatic_advances')->default(false);
            $table->timestamp('observed_at');
            $table->timestamp('expires_at');
            $table->longText('evidence_json');
            $table->index(['account_id', 'observed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feria_fee_quotes');
        Schema::table('customer_wallet_balances', fn (Blueprint $table) => $table->dropColumn('token_id'));
    }
};
