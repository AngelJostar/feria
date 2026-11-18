<?php

namespace Database\Seeders;

use App\Services\LabEngine;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class FeriaCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $seed = json_decode(file_get_contents(resource_path('data/catalog.json')), true, 512, JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($seed): void {
            DB::table('feria_catalog_control')->insertOrIgnore(['id' => 'catalog', 'version' => 0, 'updated_at' => now()]);
            $control = DB::table('feria_catalog_control')->where('id', 'catalog')->lockForUpdate()->first();
            if (DB::table('feria_assets')->exists()) {
                return;
            }
            DB::table('feria_assets')->insert($seed['assets']);
            DB::table('feria_networks')->insert($seed['networks']);
            DB::table('feria_asset_networks')->insert($seed['pairs']);
        });
        DB::table('wallet_lab_state')->insertOrIgnore([
            'id' => 'lab', 'version' => 0,
            'state_json' => json_encode(LabEngine::initial(), JSON_THROW_ON_ERROR),
        ]);
    }
}
