<?php

namespace Tests\Feature\AccessRoles;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PermissionTablesMigrationTest extends TestCase
{
    private const RENAME = '2026_12_06_100000_rename_roles_table_to_job_levels.php';

    private const TABLES = '2026_12_06_110000_create_permission_tables.php';

    private const PROJECTION = '2026_12_06_110100_project_access_roles.php';

    private const SPATIE_TABLES = ['permissions', 'roles', 'model_has_permissions', 'model_has_roles', 'role_has_permissions'];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
    }

    public function test_permission_migrations_sort_after_the_job_level_rename(): void
    {
        $files = array_map('basename', glob(database_path('migrations/*.php')) ?: []);
        sort($files, SORT_STRING);

        $rename = array_search(self::RENAME, $files, true);
        $tables = array_search(self::TABLES, $files, true);
        $projection = array_search(self::PROJECTION, $files, true);

        $this->assertNotFalse($rename);
        $this->assertNotFalse($tables);
        $this->assertNotFalse($projection);
        $this->assertLessThan($tables, $rename, 'Tabel permission harus dibuat setelah roles menjadi job_levels.');
        $this->assertLessThan($projection, $tables, 'Proyeksi role harus jalan setelah tabel permission dibuat.');

        // Hanya satu migrasi yang membuat tabel permission: tidak ada salinan dari shield:setup atau publish ulang.
        $this->assertCount(1, array_filter($files, static fn (string $file): bool => str_ends_with($file, '_create_permission_tables.php')));
    }

    public function test_up_refuses_before_any_ddl_while_roles_is_still_the_job_title_table(): void
    {
        $this->createLegacyRolesTable();

        try {
            $this->migration()->up();
            $this->fail('up() seharusnya menolak selama roles masih master Jabatan.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('guard_name', $e->getMessage());
            $this->assertStringContainsString('rename_roles_table_to_job_levels', $e->getMessage());
        }

        // Tidak ada DDL yang sempat jalan dan master Jabatan utuh.
        foreach (array_diff(self::SPATIE_TABLES, ['roles']) as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $this->assertSame(['id', 'name', 'level'], Schema::getColumnListing('roles'));
        $this->assertSame([1 => 'ADMIN', 2 => 'STAFF'], DB::table('roles')->orderBy('id')->pluck('name', 'id')->all());
    }

    public function test_up_refuses_when_the_spatie_tables_already_exist(): void
    {
        $this->migration()->up();
        DB::table('roles')->insert(['id' => 7, 'name' => 'super_admin', 'guard_name' => 'web']);

        try {
            $this->migration()->up();
            $this->fail('up() seharusnya menolak ketika tabel roles spatie sudah ada.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sudah ada', $e->getMessage());
        }

        $this->assertSame('super_admin', DB::table('roles')->where('id', 7)->value('name'));
    }

    public function test_up_creates_the_spatie_tables_once_the_name_is_free(): void
    {
        $this->createLegacyRolesTable();
        Schema::rename('roles', 'job_levels');

        $this->migration()->up();

        foreach (self::SPATIE_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertTrue(Schema::hasColumn('roles', 'guard_name'));
        // Tanpa fitur teams.
        $this->assertFalse(Schema::hasColumn('roles', 'team_id'));
        $this->assertSame(2, DB::table('job_levels')->count());
    }

    public function test_down_drops_only_the_spatie_tables(): void
    {
        $this->createLegacyRolesTable();
        Schema::rename('roles', 'job_levels');

        $this->migration()->up();
        $this->migration()->down();

        foreach (self::SPATIE_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $this->assertSame(2, DB::table('job_levels')->count());
    }

    public function test_down_never_drops_the_job_title_table(): void
    {
        $this->createLegacyRolesTable();

        try {
            $this->migration()->down();
            $this->fail('down() seharusnya menolak men-drop roles milik Jabatan.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('guard_name', $e->getMessage());
        }

        $this->assertSame(2, DB::table('roles')->count());
    }

    private function createLegacyRolesTable(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('level')->default(10);
        });

        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'ADMIN', 'level' => 100],
            ['id' => 2, 'name' => 'STAFF', 'level' => 10],
        ]);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::TABLES);
    }
}
