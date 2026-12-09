<?php

namespace Tests\Feature\AccessRoles;

use App\Models\User;
use App\Services\AccessRoleService;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesDataAccessFixtures;
use Tests\TestCase;

/**
 * Dua perintah penutup yang sama di keempat aplikasi: `permissions:prune-stale` dan `foundation:audit`.
 */
class FoundationCommandsTest extends TestCase
{
    use CreatesDataAccessFixtures;
    use RefreshDatabase;

    private const TABLES = [
        'users', 'job_levels', 'areas', 'user_area_access', 'approval_rules',
        'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions',
        'cache', 'jobs', 'failed_jobs',
    ];

    private User $super;

    private User $staff;

    private Role $superRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetAccessMemos();
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $area = $this->fixtureArea('COO');
        $this->super = $this->fixtureGlobalAdmin('super', $area);
        $this->fixtureScopedAdmin('scoped', $area, [$area]);
        $this->staff = $this->fixtureUser('staff', 'STAFF', $area, null, ['nama_lengkap' => 'Nama Lengkap Rahasia']);
        $this->superRole = Role::findByName(User::superAdminRoleName(), 'web');
    }

    protected function tearDown(): void
    {
        $this->resetAccessMemos();

        parent::tearDown();
    }

    public function test_prune_stale_lists_without_deleting_and_deletes_only_with_force(): void
    {
        $this->artisan('permissions:prune-stale')
            ->expectsOutputToContain('Tidak ada permission usang.')
            ->assertExitCode(0);
        $this->artisan('permissions:prune-stale', ['--force' => true])
            ->expectsOutputToContain('Tidak ada permission usang.')
            ->assertExitCode(0);

        // Usang: penamaan Shield lama, beda kapital, dan sisa policy yang sudah dihapus.
        $auditor = Role::create(['name' => 'Auditor', 'guard_name' => 'web']);
        $old = Permission::create(['name' => 'view_any_area', 'guard_name' => 'web']);
        $cased = Permission::create(['name' => 'view:horizon', 'guard_name' => 'web']);
        $gone = Permission::create(['name' => 'ViewAny:Pulse', 'guard_name' => 'web']);
        $otherGuard = Permission::create(['name' => 'view_any_area', 'guard_name' => 'api']);
        $auditor->givePermissionTo([$old, 'View:LogViewer']);
        $this->superRole->givePermissionTo([$old, $gone]);
        $this->staff->givePermissionTo([$old, 'ManageAll:Attendance']);

        $catalog = ShieldPermissionCatalogTest::CATALOG;
        sort($catalog);
        $counts = $this->rowCounts();

        Artisan::call('permissions:prune-stale');
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/\| ViewAny:Pulse\s+\| 1\s+\| 0\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| view:horizon\s+\| 0\s+\| 0\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| view_any_area\s+\| 2\s+\| 1\s+\|/', $output);
        $this->assertStringContainsString('3 permission usang ditemukan. Jalankan dengan --force untuk menghapusnya.', $output);
        $this->assertStringNotContainsString('View:LogViewer', $output);
        $this->assertSame($counts, $this->rowCounts(), 'Tanpa --force tidak boleh ada yang berubah.');

        $this->artisan('permissions:prune-stale', ['--force' => true])
            ->expectsOutputToContain('3 permission usang dihapus.')
            ->assertExitCode(0);

        foreach ([$old, $cased, $gone] as $stale) {
            $this->assertModelMissing($stale);
        }

        // Guard lain, setiap baris katalog, dan permission katalog setiap peran/akun tetap ada.
        $this->assertModelExists($otherGuard);
        $this->assertSame($catalog, Permission::query()->where('guard_name', 'web')->orderBy('name')->pluck('name')->all());
        $this->assertSame($catalog, $this->permissionNames($this->superRole));
        $this->assertSame(['View:LogViewer'], $this->permissionNames($auditor));
        $this->assertSame(['ManageAll:Attendance'], $this->staff->fresh()->getDirectPermissions()->pluck('name')->all());
        $this->assertSame(0, DB::table('role_has_permissions')->whereNotIn('permission_id', Permission::query()->select('id'))->count());
        $this->assertSame(0, DB::table('model_has_permissions')->whereNotIn('permission_id', Permission::query()->select('id'))->count());

        // Setelah itu sync tidak membuat atau memasang apa pun, dan menyimpan peran tidak mengubahnya.
        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 permission dibuat, 0 permission ditambahkan.')
            ->assertExitCode(0);

        $this->actingAs($this->super->fresh());

        foreach ([$this->superRole, Role::findByName(AccessRoleService::AREA_ADMIN, 'web'), $auditor] as $role) {
            $before = $this->permissionNames($role);

            Livewire::test(EditRole::class, ['record' => $role->getKey()])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($before, $this->permissionNames($role), $role->name);
        }

        $this->artisan('permissions:prune-stale')
            ->expectsOutputToContain('Tidak ada permission usang.')
            ->assertExitCode(0);
    }

    public function test_foundation_audit_prints_every_block_and_writes_nothing(): void
    {
        $darkini = $this->fixtureDirectPermission(
            $this->fixtureUser('darkini', 'STAFF', $this->fixtureArea('COO')),
            'ManageAll:Attendance',
        );
        $auditor = Role::create(['name' => 'Auditor', 'guard_name' => 'web']);
        $auditor->givePermissionTo(['View:LogViewer', Permission::create(['name' => 'Update:Role', 'guard_name' => 'web'])]);
        $this->staff->givePermissionTo('Impersonate:User');
        DB::table('job_levels')->insert(['name' => 'admin ', 'level' => 10, 'created_at' => now(), 'updated_at' => now()]);
        // Selisih proyeksi: baris pivot ditulis tanpa event.
        DB::table('model_has_roles')->where('model_id', $this->super->id)->delete();
        $this->resetAccessMemos();

        $counts = $this->rowCounts();
        Event::fake();
        Bus::fake();
        Queue::fake();
        DB::enableQueryLog();

        $exit = Artisan::call('foundation:audit');
        $output = Artisan::output();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame(0, $exit);

        foreach ([
            'APP_ENV',
            'Cache, antrean, dan prefix (nilai config)',
            'ACCESS_DRIVER',
            'Peran super admin',
            'Peran selain super admin yang memegang permission *:Role',
            'Pemegang permission keamanan',
            'Permission usang',
            'Jabatan',
            'Nama Jabatan kembar (beda kapital) atau berspasi di awal/akhir',
            'Akun Jabatan ADMIN per data_access',
            'users.role_id yatim (Jabatan tidak ada)',
            'approval_rules yang menunjuk Jabatan ADMIN',
            'Akun akses khusus (username darkini, user id 3)',
            'Paritas proyeksi peran (sama dengan access:sync-roles --dry-run)',
            'Database',
            'Collation job_levels.name',
            'FK, view, trigger, dan routine yang merujuk roles / job_levels',
            'Dicek manual di server',
        ] as $title) {
            $this->assertStringContainsString("== {$title} ==", $output);
        }

        $this->assertStringContainsString('testing', $output);
        $this->assertStringContainsString(config('access.driver') === 'spatie' ? 'spatie (berlaku: spatie)' : 'legacy (berlaku: legacy)', $output);
        $this->assertStringContainsString('super_admin: 0 akun', $output);
        $this->assertMatchesRegularExpression('/\| Auditor\s+\| Update:Role\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| View:LogViewer\s+\| Auditor, super_admin\s+\| -\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| Impersonate:User\s+\| super_admin\s+\| '.$this->staff->id.':staff\s+\|/', $output);
        $this->assertStringContainsString('1 permission usang', $output);
        $this->assertStringContainsString('[admin ]', $output);
        $this->assertStringContainsString('bukan ADMIN persis: tidak dianggap admin', $output);
        $this->assertMatchesRegularExpression('/\| \[all\]\s+\| 1\s+\| 0\s+\| super_admin\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| \[selected\]\s+\| 1\s+\| 0\s+\| Admin Badan Usaha\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| '.$darkini->id.'\s+\| darkini\s+\| STAFF\s+\| aktif\s+\| ManageAll:Attendance\s+\|/', $output);
        $this->assertStringContainsString('Paritas: 1 selisih.', $output);
        $this->assertStringContainsString('Driver: sqlite', $output);
        $this->assertSame(2, substr_count($output, 'dilewati: hanya untuk MySQL/MariaDB (driver sekarang: sqlite)'));
        $this->assertStringContainsString('Runtime: Nginx + PHP-FPM', $output);

        // Hanya membaca: tidak ada baris yang berubah, tidak ada query tulis, tidak ada job.
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame([], array_values(array_filter(
            $queries,
            static fn (string $query): bool => preg_match('/^\s*(select|pragma)\b/i', $query) !== 1,
        )));
        $this->assertNotEmpty($queries);
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();

        // Data pribadi: hanya id dan username.
        $this->assertStringNotContainsString((string) $this->staff->nama_lengkap, $output);
        $this->assertStringNotContainsString('@', $output);
    }

    public function test_foundation_audit_runs_on_the_schema_before_the_foundation_migrations(): void
    {
        $darkini = $this->fixtureUser('darkini', 'STAFF', $this->fixtureArea('COO'));
        $this->useSchemaBeforeFoundationMigrations();

        $exit = Artisan::call('foundation:audit');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString('GAGAL', $output);

        // Identitas akun akses khusus terlihat walau pivot spatie belum ada.
        $this->assertMatchesRegularExpression('/\| '.$darkini->id.'\s+\| darkini\s+\| STAFF\s+\| aktif\s+\| tabel permission belum ada\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| '.$this->staff->id.'\s+\| staff\s+\| STAFF\s+\| aktif\s+\| tabel permission belum ada\s+\|/', $output);
        $this->assertSame(3, (int) $this->staff->id);

        // Data Jabatan dibaca dari tabel `roles` lama.
        $this->assertStringContainsString('[ADMIN]', $output);
        $this->assertMatchesRegularExpression('/\| \[all\]\s+\| 1\s+\| 0\s+\| super_admin\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| \[selected\]\s+\| 1\s+\| 0\s+\| Admin Badan Usaha\s+\|/', $output);
        $this->assertStringContainsString('0 akun; tanpa Jabatan (role_id NULL): 0 akun.', $output);

        // Yang bergantung pada tabel spatie dilewati dengan alasan, bukan dianggap lolos.
        $this->assertStringContainsString('dilewati: tabel role spatie belum ada', $output);
    }

    public function test_foundation_audit_fails_when_a_required_check_cannot_run(): void
    {
        $this->useSchemaBeforeFoundationMigrations();
        Schema::disableForeignKeyConstraints();
        Schema::drop('roles');
        Schema::enableForeignKeyConstraints();

        $exit = Artisan::call('foundation:audit');
        $output = Artisan::output();

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('== Akun akses khusus (username darkini, user id 3) ==', $output);
        $this->assertStringContainsString('GAGAL: tabel master Jabatan tidak ditemukan', $output);
        $this->assertStringContainsString('Audit belum lengkap', $output);
        // Blok sesudahnya tetap dicetak.
        $this->assertStringContainsString('== Dicek manual di server ==', $output);
    }

    /**
     * Skema production sebelum rilis fondasi: tanpa tabel spatie, master Jabatan masih bernama `roles`.
     */
    private function useSchemaBeforeFoundationMigrations(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions'] as $table) {
            Schema::drop($table);
        }
        Schema::rename('job_levels', 'roles');
        Schema::enableForeignKeyConstraints();
        $this->app->forgetScopedInstances();
        $this->resetAccessMemos();
    }

    /**
     * @return array<string, int>
     */
    private function rowCounts(): array
    {
        $counts = [];

        foreach (self::TABLES as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /**
     * @return list<string>
     */
    private function permissionNames(Role $role): array
    {
        return $role->fresh()->permissions()->pluck('name')->sort()->values()->all();
    }
}
