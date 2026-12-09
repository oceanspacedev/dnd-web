<?php

namespace Tests\Feature\AccessRoles;

use App\Models\AttendanceComponent;
use App\Models\ScoringRule;
use App\Models\User;
use App\Policies\AttendancePolicy;
use App\Policies\CutpointPolicy;
use App\Services\AccessRoleService;
use App\Services\DataAccessService;
use App\Support\MasterDataPermissions;
use App\Support\ObservabilityAccess;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Filament\Facades\Filament;
use FilesystemIterator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesDataAccessFixtures;
use Tests\TestCase;

/**
 * Katalog permission di halaman Peran sama persis dengan yang diperiksa kode, role `super_admin` memegang
 * semuanya (permissions:sync-super-role), dan permission tidak pernah melewati policy.
 */
class ShieldPermissionCatalogTest extends TestCase
{
    use CreatesDataAccessFixtures;
    use RefreshDatabase;

    /** Lima permission keamanan: hanya berlaku bagi akun dengan jangkauan data penuh. */
    public const SECURITY = ['View:Horizon', 'View:LogViewer', 'Download:LogViewer', 'Delete:LogViewer', 'Impersonate:User'];

    /** Akses khusus yang dulu melekat pada username 'darkini' dan user id 3. */
    public const SPECIAL = ['ManageAll:Attendance', 'ManageTeam:Cutpoint'];

    public const MASTER_DATA = [
        'Create:ApprovalRule', 'Update:ApprovalRule', 'Delete:ApprovalRule',
        'Create:Area', 'Update:Area', 'Delete:Area',
        'Create:AttendanceComponent', 'Update:AttendanceComponent', 'Delete:AttendanceComponent',
        'Create:Divisi', 'Update:Divisi', 'Delete:Divisi',
        'Create:JobLevel', 'Update:JobLevel', 'Delete:JobLevel',
        'Create:KpiCategory', 'Update:KpiCategory', 'Delete:KpiCategory',
        'Create:KpiDescription', 'Update:KpiDescription', 'Delete:KpiDescription',
        'Create:Position', 'Update:Position', 'Delete:Position',
        'Create:ScoringRule', 'Update:ScoringRule', 'Delete:ScoringRule',
    ];

    /** Urutan halaman Peran: resource master data, lalu permission custom. */
    public const CATALOG = [...self::MASTER_DATA, ...self::SECURITY, ...self::SPECIAL];

    private const MIGRATION = 'migrations/2026_12_06_120000_sync_super_role_permissions.php';

    private User $super;

    private Role $superRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetAccessMemos();
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->super = $this->fixtureGlobalAdmin('super', $this->fixtureArea('COO'));
        $this->superRole = Role::findByName(User::superAdminRoleName(), 'web');
    }

    protected function tearDown(): void
    {
        $this->resetAccessMemos();

        parent::tearDown();
    }

    public function test_the_roles_page_offers_exactly_the_catalog(): void
    {
        $this->assertSame(self::CATALOG, array_values(FilamentShield::getEntitiesPermissions()));
        $this->assertSame([...self::SECURITY, ...self::SPECIAL], array_keys(FilamentShield::getCustomPermissions()));
        $this->assertFalse(config('filament-shield.permissions.format_custom_permission_keys'));

        // Hanya resource master data yang ditawarkan, masing-masing tepat Create/Update/Delete. Resource,
        // halaman, atau widget baru harus masuk 'exclude' di config/filament-shield.php (aksesnya diputuskan
        // policy saja) atau App\Support\MasterDataPermissions.
        $resources = FilamentShield::getResources();
        $this->assertSame(array_keys(MasterDataPermissions::shieldResources()), array_keys($resources));
        $this->assertSame(self::MASTER_DATA, MasterDataPermissions::keys());

        foreach ($resources as $resource => $entity) {
            $this->assertSame(['create', 'update', 'delete'], array_keys($entity['permissions']), $resource);
            $this->assertSame(
                ["Create:{$entity['model']}", "Update:{$entity['model']}", "Delete:{$entity['model']}"],
                array_column($entity['permissions'], 'key'),
                $resource,
            );
            $this->assertSame(['Buat', 'Ubah', 'Hapus'], array_column($entity['permissions'], 'label'), $resource);
        }

        $this->assertSame([], array_keys(FilamentShield::getPages()));
        $this->assertSame([], array_keys(FilamentShield::getWidgets()));
        $this->assertFalse(config('filament-shield.policies.generate'));
    }

    public function test_every_permission_the_code_checks_is_offered_and_every_offered_one_is_checked(): void
    {
        $offered = array_values(FilamentShield::getEntitiesPermissions());
        $checked = $this->permissionKeysInCode();

        $this->assertSame([], array_values(array_filter($checked, fn (string $key): bool => ! in_array($key, $offered, true))),
            'Permission diperiksa kode tetapi tidak bisa dicentang di halaman Peran.');
        $this->assertSame([], array_values(array_filter($offered, fn (string $key): bool => ! in_array($key, $checked, true))),
            'Permission bisa dicentang di halaman Peran tetapi tidak diperiksa kode.');

        $this->assertSame(
            [
                ...MasterDataPermissions::keys(),
                ...array_keys(ObservabilityAccess::shieldPermissions()),
                User::IMPERSONATE_PERMISSION,
                AttendancePolicy::MANAGE_ALL_PERMISSION,
                CutpointPolicy::MANAGE_TEAM_PERMISSION,
            ],
            $offered,
        );
    }

    public function test_the_roles_page_shows_the_indonesian_labels(): void
    {
        $this->assertSame([
            'View:Horizon' => 'Lihat Horizon (termasuk retry job)',
            'View:LogViewer' => 'Lihat Log Viewer',
            'Download:LogViewer' => 'Unduh file log',
            'Delete:LogViewer' => 'Hapus file log',
            'Impersonate:User' => 'Masuk sebagai akun lain',
            'ManageAll:Attendance' => 'Kelola kehadiran seluruh karyawan',
            'ManageTeam:Cutpoint' => 'Kelola potongan poin tim',
        ], FilamentShield::getCustomPermissions(localized: true));

        $this->actingAs($this->super)
            ->get("/admin/shield/roles/{$this->superRole->id}/edit")
            ->assertOk()
            ->assertSee('Lihat Horizon (termasuk retry job)')
            ->assertSee('Masuk sebagai akun lain')
            ->assertSee('Kelola kehadiran seluruh karyawan')
            ->assertSee('Kelola potongan poin tim')
            ->assertSee('Aturan Penilaian')
            ->assertSee('Komponen Kehadiran')
            ->assertSee('Jabatan');
    }

    public function test_the_migrations_give_the_super_role_everything_and_the_area_admin_the_master_data_keys(): void
    {
        $this->assertSame('super_admin', User::superAdminRoleName());
        $this->assertSame(AccessRoleService::SUPER_ADMIN, User::superAdminRoleName());

        $catalog = self::CATALOG;
        sort($catalog);

        $masterData = self::MASTER_DATA;
        sort($masterData);

        $this->assertSame($catalog, $this->permissionNames($this->superRole));
        $this->assertSame($masterData, $this->permissionNames(Role::findByName(AccessRoleService::AREA_ADMIN, 'web')));

        foreach (self::CATALOG as $permission) {
            $this->assertTrue($this->super->holdsPermission($permission), $permission);
        }

        // Tidak ada akun yang memegang permission langsung selama akun yang disebut migrasi tidak ada.
        $this->assertSame(0, DB::table('model_has_permissions')->count());
    }

    public function test_sync_command_gives_the_super_role_every_permission_and_is_idempotent(): void
    {
        $other = Role::create(['name' => 'Auditor', 'guard_name' => 'web']);
        $other->givePermissionTo('View:Horizon');
        $stray = Permission::create(['name' => 'Stray:Permission', 'guard_name' => 'web']);
        Permission::query()->where('name', 'View:LogViewer')->delete();
        $this->superRole->syncPermissions([]);
        $policies = $this->policyFileHashes();
        $areaAdminBefore = $this->permissionNames(Role::findByName(AccessRoleService::AREA_ADMIN, 'web'));

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('Role super_admin: 1 permission dibuat, 35 permission ditambahkan.')
            ->assertExitCode(0);

        $all = Permission::query()->where('guard_name', 'web')->pluck('name')->sort()->values()->all();

        $this->assertSame([], array_values(array_diff(self::CATALOG, $all)));
        $this->assertSame($all, $this->permissionNames($this->superRole));
        $this->assertTrue($this->superRole->fresh()->hasPermissionTo($stray));
        $this->assertSame(['View:Horizon'], $this->permissionNames($other));
        $this->assertSame($areaAdminBefore, $this->permissionNames(Role::findByName(AccessRoleService::AREA_ADMIN, 'web')));
        $this->assertSame($policies, $this->policyFileHashes(), 'Perintah ini tidak boleh membuat atau mengubah policy.');
        $this->assertFileDoesNotExist(app_path('Policies/PermissionPolicy.php'));

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 permission dibuat, 0 permission ditambahkan.')
            ->assertExitCode(0);

        $this->assertSame($all, Permission::query()->where('guard_name', 'web')->pluck('name')->sort()->values()->all());
        $this->assertSame($all, $this->permissionNames($this->superRole));

        $this->superRole->revokePermissionTo('Impersonate:User');
        $this->assertFalse($this->super->fresh()->canImpersonate());

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 permission dibuat, 1 permission ditambahkan.')
            ->assertExitCode(0);

        $this->assertTrue($this->super->fresh()->canImpersonate());
        $this->assertSame(['View:Horizon'], $this->permissionNames($other));
    }

    public function test_sync_command_fails_when_the_super_role_is_missing(): void
    {
        config(['filament-shield.super_admin.name' => 'missing_super']);
        $roles = Role::query()->count();
        $permissions = Permission::query()->count();

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('Role missing_super (guard web) tidak ditemukan.')
            ->assertExitCode(1);

        $this->assertSame($roles, Role::query()->count(), 'Role super admin tidak boleh dibuat diam-diam.');
        $this->assertSame($permissions, Permission::query()->count());
    }

    public function test_migration_restores_the_invariant_and_skips_installs_without_the_super_role(): void
    {
        $this->superRole->syncPermissions([]);
        Permission::query()->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertFalse($this->super->fresh()->canImpersonate());

        $migration = require database_path(self::MIGRATION);
        $migration->up();

        $catalog = self::CATALOG;
        sort($catalog);
        $this->assertSame($catalog, $this->permissionNames($this->superRole));
        $this->assertTrue($this->super->fresh()->canImpersonate());
        $this->assertTrue(ObservabilityAccess::canDeleteLogs($this->super->fresh()));

        config(['filament-shield.super_admin.name' => 'missing_super']);
        $migration->up();

        $this->assertFalse(Role::query()->where('name', 'missing_super')->exists());
    }

    public function test_saving_the_two_projected_roles_without_changes_keeps_their_permissions(): void
    {
        $this->actingAs($this->super);
        $areaRole = Role::findByName(AccessRoleService::AREA_ADMIN, 'web');
        $areaRole->givePermissionTo(['View:LogViewer', 'Impersonate:User']);

        foreach ([$this->superRole, $areaRole] as $role) {
            $before = $this->permissionNames($role);
            $this->assertNotEmpty($before, $role->name);

            Livewire::test(EditRole::class, ['record' => $role->getKey()])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($before, $this->permissionNames($role), "Menyimpan role {$role->name} tanpa perubahan mengubah permission-nya.");
        }

        // Mencabut satu centang benar-benar mencabut aksesnya.
        Livewire::test(EditRole::class, ['record' => $this->superRole->getKey()])
            ->set('data.custom_permissions_tab', ['View:Horizon', 'View:LogViewer', 'Download:LogViewer', 'Delete:LogViewer'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($this->super->fresh()->canImpersonate());
        $this->assertTrue(ObservabilityAccess::canViewHorizon($this->super->fresh()));
    }

    public function test_the_two_projected_roles_cannot_be_deleted_from_the_model_either(): void
    {
        foreach (AccessRoleService::MANAGED_ROLES as $name) {
            $role = Role::findByName($name, 'web');

            $this->assertFalse($role->delete(), $name);
            $this->assertModelExists($role);
        }

        $custom = Role::create(['name' => 'Auditor', 'guard_name' => 'web']);
        $this->assertTrue($custom->delete());
        $this->assertModelMissing($custom);
    }

    public function test_no_permission_is_named_like_a_policy_ability_and_the_gate_ignores_permissions(): void
    {
        $abilities = [];

        foreach (glob(app_path('Policies/*.php')) ?: [] as $file) {
            $class = 'App\\Policies\\'.basename($file, '.php');

            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $abilities[] = $method->getName();
            }
        }

        $this->assertContains('update', $abilities);
        $this->assertSame([], array_values(array_intersect(self::CATALOG, $abilities)));

        foreach (self::CATALOG as $permission) {
            $this->assertMatchesRegularExpression('/^[A-Z][A-Za-z]+:[A-Z][A-Za-z]+$/', $permission);
            // Tidak ada Gate::before dan permission tidak didaftarkan ke Gate: hanya holdsPermission() yang membacanya.
            $this->assertFalse(Gate::forUser($this->super)->allows($permission), $permission);
        }

        $this->assertFalse(config('permission.register_permission_check_method'));
        $this->assertFalse(config('filament-shield.super_admin.define_via_gate'));
        $this->assertFalse(config('permission.register_octane_reset_listener'));
    }

    public function test_a_super_admin_is_still_refused_by_the_locked_scoring_rules(): void
    {
        $this->travelTo(Date::create(2026, 10, 17, 9));
        $this->resetAccessMemos();

        // Bahkan bila ada permission bernama sama dengan ability polos, policy tetap yang memutuskan.
        foreach (['update', 'delete', 'forceDelete', 'deactivate'] as $ability) {
            $this->superRole->givePermissionTo(Permission::create(['name' => $ability, 'guard_name' => 'web']));
        }

        $super = $this->super->fresh();
        $gate = Gate::forUser($super);
        $locked = ScoringRule::query()->where('effective_from', '2000-01')->firstOrFail();
        $component = AttendanceComponent::query()->where('code', 'izin')->firstOrFail();

        $this->assertTrue($super->hasRole(User::superAdminRoleName()));
        $this->assertTrue($super->holdsPermission('update'));

        // Permission master data yang dipegang juga tidak melewati larangan versi terkunci.
        foreach (['Update:ScoringRule', 'Delete:ScoringRule', 'Update:AttendanceComponent', 'Delete:AttendanceComponent'] as $permission) {
            $this->assertTrue($super->holdsPermission($permission), $permission);
            $this->assertTrue($super->holdsMasterDataPermission($permission), $permission);
        }
        $this->assertTrue(DataAccessService::hasGlobalAccess($super));
        $this->assertTrue($gate->allows('viewAny', ScoringRule::class));

        $this->assertTrue($locked->isLocked());
        $this->assertTrue($gate->denies('update', $locked));
        $this->assertTrue($gate->denies('delete', $locked));
        $this->assertTrue($gate->denies('forceDelete', $locked));
        $this->assertStringContainsString('terkunci', (string) $gate->inspect('update', $locked)->message());

        $this->assertTrue($gate->denies('deactivate', $component));
        $this->assertTrue($gate->denies('delete', $component));
        $this->assertTrue($gate->denies('forceDelete', $component));
    }

    public function test_permission_checks_answer_false_while_the_spatie_tables_are_missing(): void
    {
        // Jeda deploy atau tes berskema buatan: tabel spatie belum ada.
        config([
            'permission.table_names.model_has_permissions' => 'missing_model_has_permissions',
            'permission.table_names.model_has_roles' => 'missing_model_has_roles',
        ]);

        $super = User::query()->findOrFail($this->super->getKey());

        $this->assertFalse($super->holdsPermission('View:Horizon'));

        // Mode 'spatie' membaca role untuk jangkauan data, jadi tanpa tabelnya ia tidak bisa menjawab sama sekali.
        if (config('access.driver') !== 'spatie') {
            $this->assertTrue(DataAccessService::hasGlobalAccess($super));
            $this->assertFalse($super->canImpersonate());
            $this->assertFalse(ObservabilityAccess::allowed($super));
        }

        // Permission yang belum dibuat juga dijawab false, bukan exception.
        $this->assertFalse($this->super->holdsPermission('Belum:Ada'));
    }

    /**
     * Setiap literal berformat permission Shield (`Aksi:Subjek`) di app/, routes/, dan config/.
     *
     * @return list<string>
     */
    private function permissionKeysInCode(): array
    {
        $keys = [];

        foreach (['app', 'routes', 'config'] as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory), FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                // Hanya string di kode; contoh di komentar config bawaan paket tidak ikut.
                foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                    if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING
                        && preg_match('/^[A-Z][A-Za-z]+:[A-Z][A-Za-z0-9]+$/', $key = substr($token[1], 1, -1)) === 1) {
                        $keys[] = $key;
                    }
                }
            }
        }

        $keys = array_values(array_unique($keys));

        $this->assertNotEmpty($keys, 'Pemindaian permission di kode tidak menemukan apa-apa.');

        return $keys;
    }

    /**
     * @return array<string, string>
     */
    private function policyFileHashes(): array
    {
        $hashes = [];

        foreach (glob(app_path('Policies/*')) ?: [] as $file) {
            $hashes[basename($file)] = md5_file($file).'@'.filemtime($file);
        }

        return $hashes;
    }

    /**
     * @return list<string>
     */
    private function permissionNames(Role $role): array
    {
        return $role->fresh()->permissions()->pluck('name')->sort()->values()->all();
    }
}
