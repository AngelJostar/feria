<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_mxnt_wallets', function (Blueprint $table): void {
            $table->foreignUuid('account_id')->constrained('demo_accounts')->restrictOnDelete();
            $table->string('network', 32);
            $table->unsignedInteger('chain_id');
            $table->string('address', 42)->unique();
            $table->text('encrypted_private_key');
            $table->string('amount', 80)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->primary(['account_id', 'network']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_mxnt_wallets');
    }
};
