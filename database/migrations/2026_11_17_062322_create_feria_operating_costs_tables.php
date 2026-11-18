<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['mainnet', 'usdt'] as $chain) {
            Schema::create("customer_{$chain}_accounts", function (Blueprint $t) {
                $t->uuid('account_id')->primary();
                $t->foreign('account_id')->references('id')->on('demo_accounts');
                $t->uuid('wallet_id')->unique();
                $t->string('address', 42)->unique();
                $t->uuid('wallet_set_id');
                $t->string('ref_id', 128)->unique();
                $t->timestamp('created_at');
            });
            Schema::create("customer_{$chain}_history", function (Blueprint $t) use ($chain) {
                $t->uuid('account_id');
                $t->foreign('account_id')->references('account_id')->on("customer_{$chain}_accounts");
                $t->uuid('circle_id');
                $t->string('asset', 12);
                $t->string('direction', 16);
                $t->string('source_address', 42);
                $t->string('destination_address', 42);
                $t->string('amount', 60);
                $t->string('state', 24);
                $t->string('tx_hash', 66)->nullable();
                $t->string('fee', 60)->nullable();
                $t->timestamps();
                $t->primary(['account_id', 'circle_id']);
                $t->index(['account_id', 'created_at']);
            });
        }
        Schema::create('feria_operating_costs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('source_key', 150)->unique();
            $t->uuid('account_id');
            $t->foreign('account_id')->references('id')->on('demo_accounts');
            $t->string('user_name', 60);
            $t->string('user_handle', 80);
            $t->uuid('wallet_id');
            $t->string('wallet_address', 42);
            $t->enum('network', ['BASE', 'ETH']);
            $t->string('asset', 12);
            $t->enum('stage', ['WALLET_CREATION', 'INITIAL_RECEIPT']);
            $t->enum('component', ['NETWORK', 'PROVIDER']);
            $t->string('concept', 255);
            $t->string('source_address', 42)->nullable();
            $t->string('destination_address', 42)->nullable();
            $t->string('received_amount', 60)->nullable();
            $t->string('provider_reference', 128)->nullable();
            $t->string('tx_hash', 66)->nullable();
            $t->timestamp('event_at')->index();
            $t->enum('payer', ['FERIA', 'EXTERNAL']);
            foreach (['cost_currency', 'cost_amount', 'usd_amount', 'fx_rate', 'fx_source'] as $key) {
                $t->string($key, 300)->nullable();
            }
            $t->timestamp('fx_at')->nullable();
            $t->enum('fee_status', ['PENDING', 'CONFIRMED', 'NOT_CHARGED']);
            $t->text('evidence');
            $t->text('metadata_json');
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['wallet_id', 'stage']);
        });
        Schema::create('feria_operating_cost_audit', function (Blueprint $t) {
            $t->uuid('request_id')->primary();
            $t->uuid('cost_id');
            $t->foreign('cost_id')->references('id')->on('feria_operating_costs');
            $t->uuid('actor_account_id');
            $t->string('action', 24);
            $t->unsignedInteger('version');
            $t->char('fingerprint', 64);
            $t->longText('before_json')->nullable();
            $t->longText('after_json');
            $t->timestamp('created_at');
            $t->unique(['cost_id', 'version'], 'cost_audit_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feria_operating_cost_audit');
        Schema::dropIfExists('feria_operating_costs');
        foreach (['mainnet', 'usdt'] as $chain) {
            Schema::dropIfExists("customer_{$chain}_history");
            Schema::dropIfExists("customer_{$chain}_accounts");
        }
    }
};
