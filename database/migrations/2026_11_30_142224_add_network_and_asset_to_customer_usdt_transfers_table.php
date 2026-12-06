<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('customer_usdt_transfers', function (Blueprint $table): void {
            $table->string('network', 32)->default('ethereum-mainnet');
            $table->string('asset', 12)->default('USDT');
            $table->index(['account_id', 'network', 'state']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customer_usdt_transfers', function (Blueprint $table): void {
            $table->dropIndex(['account_id', 'network', 'state']);
            $table->dropColumn(['network', 'asset']);
        });
    }
};
