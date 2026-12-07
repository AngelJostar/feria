<?php

namespace Tests\Feature;

use App\Models\FeriaAccount;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeriaTokenMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const REMOTE_CREATE = '2026_11_18_201333_create_personal_access_tokens_table';

    private const UUID_CONVERSION = '2026_11_18_220000_use_uuid_tokenable_ids_in_personal_access_tokens';

    private const LOCAL_CREATE = '2026_11_20_035612_create_personal_access_tokens_table';

    public function test_fresh_migrations_create_a_usable_uuid_token_store(): void
    {
        $account = FeriaAccount::factory()->create();
        $token = $account->createToken('fresh-installation');

        $this->withToken($token->plainTextToken)->getJson('/api/mobile/me')
            ->assertOk()->assertJsonPath('account.id', $account->id);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    /** @return array<string, array{array<int, string>}> */
    public static function missingBranchMigrations(): array
    {
        return [
            'local database receives remote history' => [[self::REMOTE_CREATE, self::UUID_CONVERSION]],
            'remote database receives local history' => [[self::LOCAL_CREATE]],
        ];
    }

    #[DataProvider('missingBranchMigrations')]
    public function test_merging_either_migration_history_preserves_existing_tokens(array $missingMigrations): void
    {
        $account = FeriaAccount::factory()->create();
        $token = $account->createToken('existing-device');
        DB::table('migrations')->whereIn('migration', $missingMigrations)->delete();

        $this->artisan('migrate', [
            '--path' => array_map(fn (string $migration): string => 'database/migrations/'.$migration.'.php', $missingMigrations),
            '--force' => true, '--no-interaction' => true,
        ])->assertSuccessful();

        $this->assertModelExists($token->accessToken);
        $this->withToken($token->plainTextToken)->getJson('/api/mobile/me')
            ->assertOk()->assertJsonPath('account.id', $account->id);
    }

    /** @return array<string, array{string}> */
    public static function tokenCreators(): array
    {
        return [
            'remote create is rolled back' => [self::REMOTE_CREATE],
            'local create is rolled back' => [self::LOCAL_CREATE],
        ];
    }

    #[DataProvider('tokenCreators')]
    public function test_partial_rollback_keeps_tokens_owned_by_the_other_migration(string $migration): void
    {
        $account = FeriaAccount::factory()->create();
        $token = $account->createToken('retained-device');
        DB::table('migrations')->where('migration', $migration)->update(['batch' => 100]);

        $this->artisan('migrate:rollback', [
            '--path' => 'database/migrations/'.$migration.'.php', '--step' => 1,
            '--force' => true, '--no-interaction' => true,
        ])->assertSuccessful();

        $this->assertModelExists($token->accessToken);
        $this->withToken($token->plainTextToken)->getJson('/api/mobile/me')
            ->assertOk()->assertJsonPath('account.id', $account->id);
    }

    public function test_legacy_integer_token_schema_is_upgraded_without_losing_tokens(): void
    {
        $account = FeriaAccount::factory()->create();
        $token = $account->createToken('legacy-device');
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->unsignedBigInteger('tokenable_id')->change();
        });
        DB::table('migrations')->where('migration', self::UUID_CONVERSION)->delete();

        $this->artisan('migrate', [
            '--path' => 'database/migrations/'.self::UUID_CONVERSION.'.php',
            '--force' => true, '--no-interaction' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id, 'tokenable_id' => $account->id]);
        $this->withToken($token->plainTextToken)->getJson('/api/mobile/me')
            ->assertOk()->assertJsonPath('account.id', $account->id);
    }

    public function test_rolling_back_uuid_conversion_does_not_narrow_existing_account_identifiers(): void
    {
        $account = FeriaAccount::factory()->create();
        $token = $account->createToken('uuid-device');
        $columnType = Schema::getColumnType('personal_access_tokens', 'tokenable_id');
        DB::table('migrations')->where('migration', self::LOCAL_CREATE)->delete();
        DB::table('migrations')->where('migration', self::UUID_CONVERSION)->update(['batch' => 100]);

        $this->artisan('migrate:rollback', [
            '--path' => 'database/migrations/'.self::UUID_CONVERSION.'.php', '--step' => 1,
            '--force' => true, '--no-interaction' => true,
        ])->assertSuccessful();

        $this->assertSame($columnType, Schema::getColumnType('personal_access_tokens', 'tokenable_id'));
        $this->withToken($token->plainTextToken)->getJson('/api/mobile/me')
            ->assertOk()->assertJsonPath('account.id', $account->id);
    }

    public function test_rolling_back_both_creators_removes_the_token_table(): void
    {
        $migrations = [self::REMOTE_CREATE, self::UUID_CONVERSION, self::LOCAL_CREATE];
        DB::table('migrations')->whereIn('migration', $migrations)->update(['batch' => 100]);

        $this->artisan('migrate:rollback', [
            '--path' => array_map(fn (string $migration): string => 'database/migrations/'.$migration.'.php', $migrations),
            '--batch' => 100, '--force' => true, '--no-interaction' => true,
        ])->assertSuccessful();

        $this->assertFalse(Schema::hasTable('personal_access_tokens'));
    }
}
