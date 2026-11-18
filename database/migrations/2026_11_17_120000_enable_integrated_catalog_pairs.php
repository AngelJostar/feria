<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PAIRS = ['usdc-base-mainnet', 'eth-base-mainnet', 'usdt-ethereum-mainnet', 'eth-ethereum-mainnet'];

    public function up(): void
    {
        DB::table('feria_asset_networks')->whereIn('id', self::PAIRS)->where('state', 'draft')->update(['state' => 'enabled']);
    }

    public function down(): void
    {
        DB::table('feria_asset_networks')->whereIn('id', self::PAIRS)->where('state', 'enabled')->update(['state' => 'draft']);
    }
};
