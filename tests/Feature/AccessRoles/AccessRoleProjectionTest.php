<?php

namespace Tests\Feature\AccessRoles;

use App\Models\Area;
use App\Models\JobLevel;
use App\Models\User;
use App\Services\AccessRoleService;
use App\Services\DataAccessService;
use BezhanSalleh\FilamentShield\Traits\HasPanelShield;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;
use Tests\Concerns\CreatesDataAccessFixtures;
use Tests\TestCase;

class AccessRoleProjectionTest extends TestCase
{
    use CreatesDataAccessFixtures;
    use RefreshDatabase;

    private const SUPER = AccessRoleService::SUPER_ADMIN;

    private const AREA_ADMIN = AccessRoleService::AREA_ADMIN;

    private Area $home;

    private Area $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetAccessMemos();

        $this->home = $this->fixtureArea('COO');
        $this->other = $this->fixtureArea('ULS');
    }

    protected function tearDown(): void
    {
        $this->resetAccessMemos();

        parent::tearDown();
    }

    public function test_the_migration_creates_exactly_the_two_projected_roles(): void
    {
        $this->assertSame(
            [self::AREA_ADMIN => 'web', self::SUPER => 'web'],
            Role::query()->orderBy('name')->pluck('guard_name', 'name')->all(),
        );
        $this->assertSame(self::SUPER, config('filament-shield.super_admin.name'));
        // Hanya katalog halaman Peran yang dibuat (permissions:sync-super-role); shield:generate tidak pernah jalan.
        $this->assertEqualsCanonicalizing(
            ShieldPermissionCatalogTest::CATALOG,
            DB::table('permissions')->pluck('name')->all(),
        );
    }

    public function test_each_kind_of_account_gets_the_role_of_the_legacy_rule(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $scoped = $this->fixtureScopedAdmin('scoped', $this->home, [$this->home]);
        $staff = $this->fixtureUser('staff', 'STAFF', $this->home);
        $manager = $this->fixtureUser('manager', 'MANAGER', $this->home);
        // data_access di luar 'selected' berarti seluruh badan usaha, sama seperti hasGlobalAccess.
        $odd = $this->fixtureUser('odd', 'ADMIN', $this->home, null, ['data_access' => 'apa-saja']);
        // Scoped admin tanpa badan usaha terpilih tetap admin badan usaha (jangkauannya kosong).
        $empty = $this->fixtureUser('empty', 'ADMIN', $this->home, null, ['data_access' => User::DATA_ACCESS_SELECTED]);

        $this->assertSame([self::SUPER], $this->rolesOf($super));
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($scoped));
        $this->assertSame([], $this->rolesOf($staff));
        $this->assertSame([], $this->rolesOf($manager));
        $this->assertSame([self::SUPER], $this->rolesOf($odd));
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($empty));

        foreach ([$super, $scoped, $staff, $manager, $odd, $empty] as $user) {
            $this->assertSame(
                DataAccessService::hasGlobalAccess($user),
                $user->hasRole(self::SUPER),
                $user->username,
            );
            $this->assertSame(
                DataAccessService::isAdmin($user) && ! DataAccessService::hasGlobalAccess($user),
                $user->hasRole(self::AREA_ADMIN),
                $user->username,
            );
        }
    }

    public function test_job_levels_that_only_look_like_admin_get_no_role(): void
    {
        // Collation _ci menyamakan nama-nama ini dengan 'ADMIN'; User::isAdmin() tidak.
        foreach (['admin', 'ADMIN ', 'Admin', 'ADMINISTRATOR'] as $index => $name) {
            $user = $this->fixtureUser("lookalike_{$index}", $name, $this->home);

            $this->assertFalse(DataAccessService::isAdmin($user), $name);
            $this->assertSame([], $this->rolesOf($user), $name);
        }

        $this->assertParity();
    }

    public function test_a_soft_deleted_admin_keeps_the_role_and_is_covered_by_the_sync(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $scoped = $this->fixtureScopedAdmin('scoped', $this->home, [$this->home]);

        $super->delete();
        $scoped->delete();

        $this->assertSame([self::SUPER], $this->rolesOf($super));
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($scoped));
        $this->assertParity();

        // Akun terhapus yang pivot-nya hilang ikut diperbaiki.
        DB::table('model_has_roles')->delete();
        $result = app(AccessRoleService::class)->syncAll();

        $this->assertCount(2, $result['differences']);
        $this->assertSame([self::SUPER], $this->rolesOf($super));
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($scoped));

        // Akun terhapus yang diubah lewat Eloquent tetap diproyeksikan.
        $trashed = User::withTrashed()->findOrFail($super->id);
        $trashed->update(['data_access' => User::DATA_ACCESS_SELECTED]);
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($trashed));
    }

    public function test_changing_data_access_moves_the_account_between_the_two_roles(): void
    {
        $admin = $this->fixtureGlobalAdmin('admin', $this->home);
        $this->fixtureGlobalAdmin('other_super', $this->home);

        $admin->update(['data_access' => User::DATA_ACCESS_SELECTED]);
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($admin));

        $admin->update(['data_access' => User::DATA_ACCESS_ALL]);
        $this->assertSame([self::SUPER], $this->rolesOf($admin));

        $this->assertParity();
    }

    public function test_changing_the_job_level_gives_and_takes_the_role_even_with_a_stale_relation(): void
    {
        $staff = $this->fixtureUser('staff', 'STAFF', $this->home);
        $adminLevel = $this->fixtureRole('ADMIN');

        // Relasi role yang sudah dimuat masih menunjuk STAFF saat role_id diganti.
        $this->assertSame('STAFF', $staff->role->name);

        // Promosi tanpa memilih akses data: model membatasinya ke badan usaha sendiri.
        $staff->update(['role_id' => $adminLevel->id]);
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($staff));

        // Promosi dengan akses seluruh badan usaha.
        $other = $this->fixtureUser('other', 'STAFF', $this->home);
        $other->role;
        $other->update(['role_id' => $adminLevel->id, 'data_access' => User::DATA_ACCESS_ALL]);
        $this->assertSame([self::SUPER], $this->rolesOf($other));

        // Demosi: relasi yang dimuat masih ADMIN.
        $other->load('role');
        $other->update(['role_id' => $this->fixtureRole('STAFF')->id]);
        $this->assertSame([], $this->rolesOf($other));

        $this->assertParity();
    }

    public function test_projection_reads_the_stored_account_not_the_attributes_of_a_stale_model(): void
    {
        $admin = $this->fixtureGlobalAdmin('super', $this->home);
        $stale = User::query()->with('role')->findOrFail($admin->id);

        // Edit lain (mis. form akun saat impor berjalan) membatasi akses setelah model ini dimuat.
        DB::table('users')->where('id', $admin->id)->update(['data_access' => User::DATA_ACCESS_SELECTED]);
        $this->assertSame(User::DATA_ACCESS_ALL, $stale->data_access);

        $this->assertTrue(app(AccessRoleService::class)->project($stale));
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($admin));

        // Jabatan diganti di tempat lain: atribut role_id dan relasi yang dimuat masih ADMIN.
        DB::table('users')->where('id', $admin->id)->update(['role_id' => $this->fixtureRole('STAFF')->id]);
        $this->assertSame(User::ROLE_ADMIN, $stale->role->name);

        $this->assertTrue(app(AccessRoleService::class)->project($stale));
        $this->assertSame([], $this->rolesOf($admin));
        $this->assertFalse(app(AccessRoleService::class)->project($stale));

        $this->assertParity();
    }

    public function test_sync_writes_what_is_stored_when_the_account_changes_after_the_chunk_was_read(): void
    {
        $admin = $this->fixtureGlobalAdmin('super', $this->home);
        DB::table('model_has_roles')->where('model_id', $admin->id)->delete();

        // Meniru edit akun yang ter-commit di antara bacaan chunk dan penulisan pivot.
        $restricted = false;
        DB::listen(function ($query) use (&$restricted, $admin): void {
            if ($restricted || ! str_contains($query->sql, 'model_has_roles')) {
                return;
            }

            $restricted = true;
            DB::table('users')->where('id', $admin->id)->update(['data_access' => User::DATA_ACCESS_SELECTED]);
        });

        app(AccessRoleService::class)->syncAll();

        $this->assertTrue($restricted);
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($admin));
        $this->assertParity();
    }

    public function test_renaming_a_job_level_projects_from_the_stored_account(): void
    {
        $admin = $this->fixtureGlobalAdmin('super', $this->home);
        $level = $this->fixtureRole('ADMIN');
        DB::table('job_levels')->where('id', $level->id)->update(['name' => 'PENGELOLA']);
        DB::table('model_has_roles')->where('model_id', $admin->id)->delete();
        DB::table('job_levels')->where('id', $level->id)->update(['name' => 'ADMIN']);

        // Akses dibatasi di antara bacaan chunk dan penulisan pivot.
        $restricted = false;
        DB::listen(function ($query) use (&$restricted, $admin): void {
            if ($restricted || ! str_contains($query->sql, 'model_has_roles')) {
                return;
            }

            $restricted = true;
            DB::table('users')->where('id', $admin->id)->update(['data_access' => User::DATA_ACCESS_SELECTED]);
        });

        app(AccessRoleService::class)->projectJobLevel($level->id);

        $this->assertTrue($restricted);
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($admin));
    }

    public function test_saves_that_cannot_change_the_role_do_not_touch_the_spatie_tables(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $super->update(['nama_lengkap' => 'NAMA BARU', 'area_id' => $this->other->id]);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        foreach ($queries as $query) {
            $this->assertStringNotContainsString('model_has_roles', $query);
            $this->assertStringNotContainsString('"roles"', $query);
        }
    }

    public function test_restore_projects_the_account_again(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $super->delete();

        // Selama terhapus pivot-nya hilang (mis. dibersihkan dengan tangan).
        DB::table('model_has_roles')->delete();
        $this->assertSame([], $this->rolesOf($super));

        User::withTrashed()->findOrFail($super->id)->restore();

        $this->assertSame([self::SUPER], $this->rolesOf($super));
        $this->assertParity();
    }

    public function test_force_delete_removes_the_role_rows(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $this->assertSame(1, DB::table('model_has_roles')->count());

        $super->forceDelete();

        $this->assertSame(0, DB::table('model_has_roles')->count());
    }

    public function test_renaming_or_deleting_a_job_level_projects_its_accounts(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $scoped = $this->fixtureScopedAdmin('scoped', $this->home, [$this->home]);
        $gone = $this->fixtureGlobalAdmin('gone', $this->home);
        $gone->delete();
        $chief = $this->fixtureUser('chief', 'CHIEF', $this->home);

        $adminLevel = $this->fixtureRole('ADMIN');

        // Jabatan ADMIN diganti nama: tidak ada lagi akun ADMIN, termasuk yang soft-deleted.
        $adminLevel->update(['name' => 'ADMIN LAMA']);
        $this->assertSame([], $this->rolesOf($super));
        $this->assertSame([], $this->rolesOf($scoped));
        $this->assertSame([], $this->rolesOf($gone));
        $this->assertParity();

        // Perubahan selain nama tidak memproyeksikan ulang (dan tidak mengubah apa pun).
        $adminLevel->update(['level' => 90]);
        $this->assertParity();

        // Jabatan lain dinamai ADMIN: karyawannya menjadi admin menurut aturan lama.
        $this->fixtureRole('CHIEF')->update(['name' => 'ADMIN']);
        $this->assertSame([self::SUPER], $this->rolesOf($chief));
        $this->assertParity();

        // Jabatan ADMIN dihapus: role_id yatim bukan admin.
        JobLevel::query()->where('name', 'ADMIN')->firstOrFail()->delete();
        $this->assertSame([], $this->rolesOf($chief));
        $this->assertParity();
    }

    public function test_roles_made_on_the_roles_page_are_left_alone(): void
    {
        $custom = Role::query()->create(['name' => 'Auditor', 'guard_name' => 'web']);
        $staff = $this->fixtureUser('staff', 'STAFF', $this->home);
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $staff->roles()->attach($custom->id);
        $super->roles()->attach($custom->id);

        $this->assertParity();
        app(AccessRoleService::class)->syncAll();
        $super->update(['data_access' => User::DATA_ACCESS_SELECTED]);

        $this->assertSame(['Auditor'], $this->rolesOf($staff));
        $this->assertSame([self::AREA_ADMIN, 'Auditor'], $this->rolesOf($super));
    }

    public function test_parity_command_reports_zero_after_the_migration_and_differences_after_tampering(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $scoped = $this->fixtureScopedAdmin('scoped', $this->home, [$this->home]);
        $staff = $this->fixtureUser('staff', 'STAFF', $this->home);
        $deleted = $this->fixtureGlobalAdmin('deleted', $this->home);
        $deleted->delete();

        $this->artisan('access:sync-roles', ['--dry-run' => true])
            ->expectsOutputToContain('Paritas: 0 selisih.')
            ->assertExitCode(0);

        // 1) staff diberi super_admin dengan tangan, 2) pivot super hilang, 3) scoped memegang dua role,
        // 4) role_id diganti lewat query builder (tanpa event).
        $roleIds = Role::query()->pluck('id', 'name');
        DB::table('model_has_roles')->where('model_id', $super->id)->delete();
        DB::table('model_has_roles')->insert([
            ['role_id' => $roleIds[self::SUPER], 'model_type' => $staff->getMorphClass(), 'model_id' => $staff->id],
            ['role_id' => $roleIds[self::SUPER], 'model_type' => $scoped->getMorphClass(), 'model_id' => $scoped->id],
        ]);
        User::withTrashed()->whereKey($deleted->id)->update(['role_id' => $this->fixtureRole('STAFF')->id]);

        $before = DB::table('model_has_roles')->orderBy('model_id')->orderBy('role_id')->get()->toJson();

        $this->artisan('access:sync-roles', ['--dry-run' => true])
            ->expectsOutputToContain('Paritas: 4 selisih.')
            ->assertExitCode(1);

        // Dry-run tidak mengubah apa pun.
        $this->assertSame($before, DB::table('model_has_roles')->orderBy('model_id')->orderBy('role_id')->get()->toJson());

        $this->artisan('access:sync-roles')
            ->expectsOutputToContain('4 akun disamakan.')
            ->assertExitCode(0);

        $this->assertSame([self::SUPER], $this->rolesOf($super));
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($scoped));
        $this->assertSame([], $this->rolesOf($staff));
        $this->assertSame([], $this->rolesOf($deleted));

        // Idempoten.
        $this->artisan('access:sync-roles')->expectsOutputToContain('0 akun disamakan.')->assertExitCode(0);
        $this->artisan('access:sync-roles', ['--dry-run' => true])->assertExitCode(0);
    }

    public function test_sync_recreates_a_projected_role_that_was_removed(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        DB::table('roles')->where('name', self::SUPER)->delete();
        $this->assertSame([], $this->rolesOf($super));

        // Dry-run melaporkan tanpa membuat role.
        $this->artisan('access:sync-roles', ['--dry-run' => true])->assertExitCode(1);
        $this->assertFalse(Role::query()->where('name', self::SUPER)->exists());

        $this->artisan('access:sync-roles')->assertExitCode(0);
        $this->assertSame([self::SUPER], $this->rolesOf($super));

        // Observer juga membuat role yang hilang.
        DB::table('roles')->where('name', self::AREA_ADMIN)->delete();
        $super->update(['data_access' => User::DATA_ACCESS_SELECTED]);
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($super));
    }

    public function test_the_projection_migration_can_be_rolled_back_and_run_again(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $scoped = $this->fixtureScopedAdmin('scoped', $this->home, [$this->home]);
        $this->fixtureUser('staff', 'STAFF', $this->home);
        $custom = Role::query()->create(['name' => 'Auditor', 'guard_name' => 'web']);

        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_06_110100_project_access_roles.php');

        $migration->down();
        $this->assertSame(['Auditor'], Role::query()->pluck('name')->all());
        $this->assertSame(0, DB::table('model_has_roles')->count());

        $migration->up();
        $this->assertSame([self::SUPER], $this->rolesOf($super));
        $this->assertSame([self::AREA_ADMIN], $this->rolesOf($scoped));
        $this->assertSame(2, DB::table('model_has_roles')->count());
        $this->assertTrue($custom->exists());
        $this->assertParity();
    }

    public function test_saving_users_still_works_while_the_spatie_tables_are_missing(): void
    {
        // Jeda deploy: kode baru sudah jalan, migrasi belum. Mode 'spatie' membutuhkan tabelnya, jadi hanya 'legacy'.
        config(['access.driver' => 'legacy']);
        Schema::disableForeignKeyConstraints();
        foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions'] as $table) {
            Schema::drop($table);
        }
        Schema::enableForeignKeyConstraints();
        $this->app->forgetScopedInstances();

        $admin = $this->fixtureGlobalAdmin('super', $this->home);
        $admin->update(['data_access' => User::DATA_ACCESS_SELECTED]);
        $this->fixtureRole('STAFF')->update(['name' => 'STAF']);

        $this->assertTrue(DataAccessService::isAdmin($admin->refresh()));
        $this->artisan('access:sync-roles')->assertExitCode(1);
    }

    public function test_the_spatie_role_itself_grants_nothing_yet(): void
    {
        // Berlaku di mode 'legacy' (bawaan); mode 'spatie' diuji AccessDriverTest.
        config(['access.driver' => 'legacy']);

        $staff = $this->fixtureUser('staff', 'STAFF', $this->home);
        $target = $this->fixtureUser('target', 'STAFF', $this->other);

        // Role super_admin dipasang dengan tangan, di luar proyeksi.
        $staff->roles()->attach(Role::query()->where('name', self::SUPER)->value('id'));
        $staff = $staff->refresh();
        $this->assertTrue($staff->hasRole(self::SUPER));

        $this->assertFalse(DataAccessService::hasGlobalAccess($staff));
        $this->assertFalse(DataAccessService::isAdmin($staff));
        $this->assertFalse($staff->canImpersonate());
        $this->assertFalse(Gate::forUser($staff)->allows('viewAny', JobLevel::class));
        $this->assertFalse(Gate::forUser($staff)->allows('viewAny', Role::class));
        $this->assertFalse(Gate::forUser($staff)->allows('update', $target));

        // Tidak ada Gate::before dari spatie maupun Shield.
        $this->assertFalse((bool) config('permission.register_permission_check_method'));
        $this->assertFalse((bool) config('filament-shield.super_admin.define_via_gate'));
        $this->assertFalse(Gate::forUser($staff)->allows('ability-yang-tidak-ada'));
        $this->assertFalse(Gate::forUser($this->fixtureGlobalAdmin('super', $this->home))->allows('ability-yang-tidak-ada'));
    }

    public function test_user_model_and_config_follow_the_agreed_shape(): void
    {
        $traits = class_uses_recursive(User::class);

        $this->assertContains(HasRoles::class, $traits);
        $this->assertNotContains(HasPanelShield::class, $traits);

        $this->assertFalse((bool) config('filament-shield.panel_user.enabled'));
        $this->assertFalse((bool) config('filament-shield.policies.generate'));
        $this->assertFalse((bool) config('filament-shield.permissions.format_custom_permission_keys'));
        $this->assertFalse((bool) config('filament-shield.register_role_policy'));
        $this->assertSame(User::class, config('filament-shield.auth_provider_model'));
        $this->assertFalse((bool) config('permission.teams'));

        // Key cache permission memuat nama environment, jadi staging dan production tidak berbagi.
        $this->assertSame('spatie.permission.cache.testing', config('permission.cache.key'));

        // `role()` tetap Jabatan, `roles()` role spatie.
        $user = $this->fixtureGlobalAdmin('super', $this->home);
        $this->assertInstanceOf(JobLevel::class, $user->role);
        $this->assertInstanceOf(Role::class, $user->roles->first());
    }

    public function test_shield_commands_that_rebuild_or_overwrite_are_prohibited(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $staff = $this->fixtureUser('staff', 'STAFF', $this->home);

        $commands = [
            'shield:setup' => ['--fresh' => true, '--force' => true],
            'shield:install' => ['panel' => 'admin'],
            'shield:generate' => ['--all' => true, '--panel' => 'admin'],
            'shield:super-admin' => ['--user' => $staff->id, '--panel' => 'admin'],
        ];

        foreach ($commands as $command => $arguments) {
            $this->artisan($command, $arguments)
                ->expectsOutputToContain('prohibited from running')
                ->assertExitCode(1);
        }

        $this->assertTrue(Schema::hasTable('roles'));
        $this->assertSame([self::SUPER], $this->rolesOf($super));
        $this->assertSame([], $this->rolesOf($staff));
        // Hanya katalog halaman Peran yang dibuat (permissions:sync-super-role); shield:generate tidak pernah jalan.
        $this->assertEqualsCanonicalizing(
            ShieldPermissionCatalogTest::CATALOG,
            DB::table('permissions')->pluck('name')->all(),
        );
        $this->assertFileDoesNotExist(app_path('Policies/PermissionPolicy.php'));
    }

    /**
     * Nama role spatie yang terpasang, dibaca langsung dari database.
     *
     * @return list<string>
     */
    private function rolesOf(User $user): array
    {
        return DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', $user->getMorphClass())
            ->where('model_has_roles.model_id', $user->id)
            ->orderBy('roles.name')
            ->pluck('roles.name')
            ->all();
    }

    private function assertParity(): void
    {
        $this->assertSame([], app(AccessRoleService::class)->syncAll(dryRun: true)['differences']);
    }
}
