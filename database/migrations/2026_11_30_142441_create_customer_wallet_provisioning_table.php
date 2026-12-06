<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_wallet_provisioning', function (Blueprint $table): void {
            $table->foreignUuid('account_id')->constrained('demo_accounts')->cascadeOnDelete();
            $table->string('network', 32);
            $table->string('status', 16);
            $table->timestamps();
            $table->primary(['account_id', 'network']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_wallet_provisioning');
    }
};
