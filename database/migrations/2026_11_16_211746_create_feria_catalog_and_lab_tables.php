<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feria_assets', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('symbol', 12)->unique();
            $t->string('name', 80);
        });
        Schema::create('feria_networks', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('name', 80);
            $t->string('family', 16);
            $t->string('environment', 16);
            $t->string('chain_ref', 120)->unique();
            $t->string('provider', 20);
            $t->string('provider_code', 32);
            $t->string('gas_asset', 64);
            $t->foreign('gas_asset')->references('id')->on('feria_assets');
        });
        Schema::create('feria_asset_networks', function (Blueprint $t) {
            $t->string('id', 130)->primary();
            $t->string('asset_id', 64);
            $t->string('network_id', 64);
            $t->string('identifier', 160);
            $t->unsignedTinyInteger('decimals');
            $t->string('state', 16);
            $t->text('notes');
            $t->foreign('asset_id')->references('id')->on('feria_assets');
            $t->foreign('network_id')->references('id')->on('feria_networks');
            $t->unique(['asset_id', 'network_id']);
            $t->unique(['network_id', 'identifier']);
        });
        Schema::create('feria_catalog_control', function (Blueprint $t) {
            $t->string('id', 32)->primary();
            $t->unsignedInteger('version');
            $t->timestamp('updated_at');
        });
        Schema::create('feria_catalog_audit', function (Blueprint $t) {
            $t->uuid('request_id')->primary();
            $t->char('fingerprint', 64);
            $t->unsignedInteger('version')->unique();
            $t->string('actor', 80);
            $t->string('action', 40);
            $t->string('entity_id', 130);
            $t->longText('before_json')->nullable();
            $t->longText('after_json');
            $t->timestamp('created_at');
        });
        Schema::create('circle_mainnet_config', function (Blueprint $t) {
            $t->string('id', 32)->primary();
            $t->text('encrypted');
            $t->timestamp('created_at');
            $t->timestamp('verified_at');
        });
        Schema::create('wallet_lab_state', function (Blueprint $t) {
            $t->string('id', 32)->primary();
            $t->unsignedInteger('version');
            $t->longText('state_json');
        });
    }

    public function down(): void
    {
        foreach (['circle_mainnet_config', 'wallet_lab_state', 'feria_catalog_audit', 'feria_catalog_control', 'feria_asset_networks', 'feria_networks', 'feria_assets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
