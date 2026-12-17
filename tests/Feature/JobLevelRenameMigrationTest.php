<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class JobLevelRenameMigrationTest extends TestCase
{
    private const MIGRATION = 'migrations/2026_12_06_100000_rename_roles_table_to_job_levels.php';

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

        // Skema lama: `roles` adalah master Jabatan, dirujuk users (tanpa FK) dan approval_rules (FK).
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('level')->default(10);
            $table->boolean('requires_approval')->default(false);
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('username');
            $table->foreignId('role_id');
            $table->index('role_id');
        });
        Schema::create('approval_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('role_id')->nullable()->constrained('roles')->nullOnDelete();
        });

        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'ADMIN', 'level' => 100, 'requires_approval' => false],
            ['id' => 2, 'name' => 'STAFF', 'level' => 10, 'requires_approval' => true],
        ]);
        DB::table('users')->insert([
            ['id' => 1, 'username' => 'admin', 'role_id' => 1],
            ['id' => 2, 'username' => 'staff', 'role_id' => 2],
        ]);
        DB::table('approval_rules')->insert(['id' => 1, 'role_id' => 2]);
    }

    public function test_up_renames_the_table_and_keeps_rows_columns_and_references(): void
    {
        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('roles'));
        $this->assertTrue(Schema::hasTable('job_levels'));
        $this->assertSame(
            ['id', 'name', 'level', 'requires_approval', 'created_at', 'updated_at'],
            Schema::getColumnListing('job_levels'),
        );
        $this->assertSame(
            [1 => 'ADMIN', 2 => 'STAFF'],
            DB::table('job_levels')->orderBy('id')->pluck('name', 'id')->all(),
        );
        $this->assertSame(100, (int) DB::table('job_levels')->where('id', 1)->value('level'));

        // users.role_id tetap bernama sama dan tetap menunjuk baris yang sama.
        $this->assertTrue(Schema::hasColumn('users', 'role_id'));
        $this->assertSame(
            ['admin' => 'ADMIN', 'staff' => 'STAFF'],
            DB::table('users')
                ->join('job_levels', 'job_levels.id', '=', 'users.role_id')
                ->orderBy('users.id')
                ->pluck('job_levels.name', 'users.username')
                ->all(),
        );

        // FK approval_rules.role_id ikut pindah ke job_levels dan masih ditegakkan.
        $foreignKeys = Schema::getForeignKeys('approval_rules');
        $this->assertCount(1, $foreignKeys);
        $this->assertSame('job_levels', $foreignKeys[0]['foreign_table']);
        $this->assertSame(['role_id'], $foreignKeys[0]['columns']);

        try {
            DB::table('approval_rules')->insert(['id' => 2, 'role_id' => 999]);
            $this->fail('FK approval_rules.role_id tidak lagi ditegakkan setelah rename.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('approval_rules')->count());
        }

        DB::table('job_levels')->where('id', 2)->delete();
        $this->assertNull(DB::table('approval_rules')->where('id', 1)->value('role_id'));
    }

    public function test_up_refuses_when_roles_already_belongs_to_spatie(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->string('guard_name')->default('web');
        });

        try {
            $this->migration()->up();
            $this->fail('up() seharusnya menolak tabel roles milik spatie.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('guard_name', $e->getMessage());
        }

        $this->assertTrue(Schema::hasTable('roles'));
        $this->assertFalse(Schema::hasTable('job_levels'));
    }

    public function test_down_refuses_before_any_ddl_when_a_roles_table_exists(): void
    {
        $this->migration()->up();

        // Meniru tabel `roles` milik spatie/laravel-permission yang dipasang setelah rename.
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
        });
        DB::table('roles')->insert(['id' => 7, 'name' => 'super_admin', 'guard_name' => 'web']);

        try {
            $this->migration()->down();
            $this->fail('down() seharusnya menolak ketika tabel roles sudah ada.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('roles', $e->getMessage());
            $this->assertStringContainsString('spatie', $e->getMessage());
        }

        $this->assertTrue(Schema::hasTable('job_levels'));
        $this->assertSame(2, DB::table('job_levels')->count());
        $this->assertTrue(Schema::hasColumn('roles', 'guard_name'));
        $this->assertSame('super_admin', DB::table('roles')->where('id', 7)->value('name'));
    }

    public function test_down_restores_the_roles_table_when_the_name_is_free(): void
    {
        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasTable('job_levels'));
        $this->assertTrue(Schema::hasTable('roles'));
        $this->assertSame(
            [1 => 'ADMIN', 2 => 'STAFF'],
            DB::table('roles')->orderBy('id')->pluck('name', 'id')->all(),
        );
        $this->assertSame('roles', Schema::getForeignKeys('approval_rules')[0]['foreign_table']);
        $this->assertSame(
            'STAFF',
            DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')->where('users.id', 2)->value('roles.name'),
        );
    }

    private function migration(): Migration
    {
        return require database_path(self::MIGRATION);
    }
}
