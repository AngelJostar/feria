<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('personal_access_tokens') || ! in_array(Schema::getColumnType('personal_access_tokens', 'tokenable_id'), ['bigint', 'integer', 'int', 'int8', 'int4', 'int2', 'smallint', 'mediumint', 'tinyint'], true)) {
            return;
        }

        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->uuid('tokenable_id')->change();
        });
    }

    /**
     * UUID account identifiers cannot be safely converted back to integers.
     */
    public function down(): void {}
};
