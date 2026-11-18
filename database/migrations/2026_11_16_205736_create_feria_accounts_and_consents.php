<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('username', 24)->unique();
            $table->string('name', 60);
            $table->string('password');
            $table->string('role', 10)->default('USER');
            $table->unsignedInteger('session_version')->default(1);
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('feria_customer_consents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained('demo_accounts');
            $table->string('policy_version', 40);
            $table->char('document_hash', 64);
            $table->longText('document');
            $table->timestamp('accepted_at');
            $table->unique(['account_id', 'policy_version']);
        });
        Schema::create('feria_sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->uuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feria_sessions');
        Schema::dropIfExists('feria_customer_consents');
        Schema::dropIfExists('demo_accounts');
    }
};
