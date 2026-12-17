<?php

namespace Tests\Feature\AccessRoles;

use App\Filament\Resources\Areas\AreaResource;
use App\Filament\Resources\Areas\Pages\ManageAreas;
use App\Filament\Resources\Kpis\Pages\CreateKpi;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Imports\UsersImport;
use App\Models\ApprovalRule;
use App\Models\Area;
use App\Models\AttendanceComponent;
use App\Models\Divisi;
use App\Models\KpiCategory;
use App\Models\KpiDescription;
use App\Models\Position;
use App\Models\ScoringRule;
use App\Models\User;
use App\Services\AccessRoleService;
use App\Services\DataAccessService;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesDataAccessFixtures;
use Tests\TestCase;

/**
 * Master data: policy tetap memutuskan jangkauan data (hanya super admin), dan menulis butuh permission
 * Shield `Create:X` / `Update:X` / `Delete:X`. Secara bawaan kedua peran proyeksi memegang semuanya, jadi
 * tidak ada yang berubah sampai sebuah centang dicabut di halaman Peran.
 */
class MasterDataPermissionTest extends TestCase
{
    use CreatesDataAccessFixtures;
    use RefreshDatabase;

    /** Ability policy => permission yang dituntut. */
    private const WRITE_ABILITIES = [
        'create' => 'Create',
        'update' => 'Update',
        'delete' => 'Delete',
        'deleteAny' => 'Delete',
        'restore' => 'Delete',
        'restoreAny' => 'Delete',
        'forceDelete' => 'Delete',
        'forceDeleteAny' => 'Delete',
    ];

    private const ABILITIES_WITHOUT_MODEL = ['create', 'deleteAny', 'restoreAny', 'forceDeleteAny'];

    private User $super;

    private User $scoped;

    private User $staff;

    private Role $superRole;

    private Role $areaRole;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetAccessMemos();
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->area = $this->fixtureArea('COO');
        $this->super = $this->fixtureGlobalAdmin('super', $this->area);
        $this->scoped = $this->fixtureScopedAdmin('scoped', $this->area, [$this->area]);
        $this->staff = $this->fixtureUser('staff', 'STAFF', $this->area);
        $this->superRole = Role::findByName(User::superAdminRoleName(), 'web');
        $this->areaRole = Role::findByName(AccessRoleService::AREA_ADMIN, 'web');
    }

    protected function tearDown(): void
    {
        $this->resetAccessMemos();

        parent::tearDown();
    }

    public function test_by_default_nothing_changes_for_any_kind_of_account(): void
    {
        $this->assertEqualsCanonicalizing(ShieldPermissionCatalogTest::MASTER_DATA, $this->areaRole->permissions()->pluck('name')->all());

        foreach ($this->records() as $subject => $record) {
            foreach (['viewAny', 'view', ...array_keys(self::WRITE_ABILITIES)] as $ability) {
                $this->assertTrue($this->allows($this->super, $ability, $record), "super {$ability} {$subject}");
                // Admin badan usaha memegang permission-nya, tetapi aturan jangkauan data tetap menolaknya.
                $this->assertFalse($this->allows($this->scoped, $ability, $record), "scoped {$ability} {$subject}");
                $this->assertFalse($this->allows($this->staff, $ability, $record), "staff {$ability} {$subject}");
            }
        }

        $component = AttendanceComponent::query()->where('code', 'izin')->firstOrFail();
        $rule = ScoringRule::query()->orderByDesc('effective_from')->firstOrFail();
        $this->assertTrue(Gate::forUser($this->super)->allows('updateDetails', $rule));
        $this->assertFalse(Gate::forUser($this->scoped)->allows('updateDetails', $rule));
        $this->assertFalse(Gate::forUser($this->scoped)->allows('deactivate', $component));
    }

    public function test_a_write_ability_needs_its_permission_once_a_box_is_unticked(): void
    {
        foreach ($this->records() as $subject => $record) {
            foreach (['Create', 'Update', 'Delete'] as $action) {
                $this->superRole->revokePermissionTo("{$action}:{$subject}");
                $super = $this->freshSuper();

                foreach (self::WRITE_ABILITIES as $ability => $required) {
                    $this->assertSame(
                        $required !== $action,
                        $this->allows($super, $ability, $record),
                        "{$ability} {$subject} tanpa {$action}:{$subject}",
                    );
                }

                // Melihat tidak diatur permission.
                $this->assertTrue($this->allows($super, 'viewAny', $record));
                $this->assertTrue($this->allows($super, 'view', $record));

                $this->superRole->givePermissionTo("{$action}:{$subject}");
            }
        }

        // Ability khusus mengikuti Update.
        $component = AttendanceComponent::query()->create([
            'code' => 'dinas_luar', 'name' => 'Dinas luar', 'unit' => AttendanceComponent::UNIT_DAY, 'sort_order' => 90, 'is_active' => true,
        ]);
        $rule = ScoringRule::query()->orderByDesc('effective_from')->firstOrFail();
        $this->assertTrue(Gate::forUser($this->freshSuper())->allows('deactivate', $component));

        $this->superRole->revokePermissionTo(['Update:AttendanceComponent', 'Update:ScoringRule']);
        $super = $this->freshSuper();

        $this->assertFalse(Gate::forUser($super)->allows('deactivate', $component));
        $this->assertStringContainsString('Peran Anda tidak mengizinkan', (string) Gate::forUser($super)->inspect('deactivate', $component)->message());
        $this->assertFalse(Gate::forUser($super)->allows('updateDetails', $rule));
        $this->assertStringContainsString('Peran Anda tidak mengizinkan', (string) Gate::forUser($super)->inspect('update', $rule)->message());
        $this->assertTrue(Gate::forUser($super)->allows('delete', $component));

        // Akses lain super admin tidak ikut hilang.
        $this->assertTrue(DataAccessService::hasGlobalAccess($super));
        $this->assertTrue($super->canImpersonate());
    }

    public function test_the_permission_never_widens_the_reach_rule(): void
    {
        // Peran buatan sendiri dengan semua permission master data, dan pemberian langsung: tetap ditolak.
        $role = Role::create(['name' => 'Pengelola Master', 'guard_name' => 'web']);
        $role->givePermissionTo(ShieldPermissionCatalogTest::MASTER_DATA);
        $this->staff->assignRole($role);
        $this->fixtureDirectPermission($this->scoped, 'Update:Area');

        $staff = User::query()->findOrFail($this->staff->id);
        $scoped = User::query()->findOrFail($this->scoped->id);
        $this->assertTrue($staff->holdsPermission('Update:Area'));
        $this->assertTrue($scoped->holdsPermission('Update:Area'));

        foreach ($this->records() as $subject => $record) {
            foreach (array_keys(self::WRITE_ABILITIES) as $ability) {
                $this->assertFalse($this->allows($staff, $ability, $record), "staff {$ability} {$subject}");
                $this->assertFalse($this->allows($scoped, $ability, $record), "scoped {$ability} {$subject}");
            }
        }
    }

    public function test_the_requirement_only_applies_once_the_permission_row_exists(): void
    {
        // Jeda deploy (kode baru, migrasi belum jalan): baris permission master data belum ada.
        Permission::query()->whereIn('name', ShieldPermissionCatalogTest::MASTER_DATA)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $super = $this->freshSuper();

        $this->assertFalse($super->holdsPermission('Update:Area'));
        $this->assertTrue($super->holdsMasterDataPermission('Update:Area'));

        foreach ($this->records() as $subject => $record) {
            foreach (array_keys(self::WRITE_ABILITIES) as $ability) {
                $this->assertTrue($this->allows($super, $ability, $record), "super {$ability} {$subject}");
                // Kelonggaran ini tidak memberi apa pun kepada akun yang ditolak aturan jangkauan.
                $this->assertFalse($this->allows($this->scoped, $ability, $record), "scoped {$ability} {$subject}");
            }
        }

        // Begitu barisnya ada, hanya pemegangnya yang lolos.
        Permission::create(['name' => 'Update:Area', 'guard_name' => 'web']);
        $super = $this->freshSuper();

        $this->assertFalse($super->holdsMasterDataPermission('Update:Area'));
        $this->assertFalse(Gate::forUser($super)->allows('update', $this->area));
        $this->assertTrue(Gate::forUser($super)->allows('create', Area::class));

        // Kelonggaran hanya untuk key master data: permission lain yang barisnya hilang tetap ditolak.
        foreach ([...ShieldPermissionCatalogTest::SECURITY, ...ShieldPermissionCatalogTest::SPECIAL, 'Belum:Ada'] as $permission) {
            Permission::query()->where('name', $permission)->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $super = $this->freshSuper();

            $this->assertFalse($super->holdsPermission($permission), $permission);
            $this->assertFalse($super->holdsMasterDataPermission($permission), $permission);
        }

        $this->assertFalse($super->canImpersonate());
    }

    public function test_the_requirement_does_not_apply_while_the_spatie_tables_are_missing(): void
    {
        $super = $this->freshSuper();

        foreach (['roles', 'permissions', 'model_has_permissions', 'model_has_roles', 'role_has_permissions'] as $table) {
            config(["permission.table_names.{$table}" => "missing_{$table}"]);
        }

        $this->assertFalse($super->holdsPermission('Update:Area'));
        $this->assertFalse($super->holdsMasterDataPermission('View:Horizon'));
        // Berulang kali pada akun yang sama, juga setelah pengecekan permission lain gagal.
        $this->assertTrue($super->holdsMasterDataPermission('Update:Area'));
        $this->assertTrue($super->holdsMasterDataPermission('Update:Area'));

        // Mode 'spatie' membaca role untuk jangkauan data, jadi tanpa tabelnya ia tidak bisa menjawab sama sekali.
        if (config('access.driver') !== 'spatie') {
            $this->assertTrue(Gate::forUser($super)->allows('update', $this->area));
            $this->assertTrue(Gate::forUser($super)->allows('delete', $this->area));
            $this->assertFalse(Gate::forUser($this->scoped)->allows('update', $this->area));
        }
    }

    public function test_a_failed_permission_read_refuses_the_write_once_the_tables_exist(): void
    {
        // Tabel dan baris permission sudah ada, tetapi bacaannya gagal (koneksi putus, kunci, tabel rusak).
        $broken = new class extends User
        {
            protected $table = 'users';

            public function filterPermission($permission, ?string $guardName = null): Permission
            {
                throw new QueryException('sqlite', 'select * from "permissions"', [], new RuntimeException('server has gone away'));
            }
        };
        $super = $broken->newQuery()->findOrFail($this->super->getKey());

        foreach (['Create:Area', 'Update:Area', 'Delete:Area'] as $permission) {
            $this->assertFalse($super->holdsMasterDataPermission($permission), $permission);
        }

        // Akun yang sama tanpa gangguan tetap lolos.
        $this->assertTrue($this->freshSuper()->holdsMasterDataPermission('Update:Area'));

        // Skema yang tidak bisa dibaca juga bukan masa transisi.
        Schema::shouldReceive('hasTable')->andThrow(new RuntimeException('server has gone away'));
        $this->assertFalse($super->holdsMasterDataPermission('Update:Area'));
    }

    public function test_the_api_inherits_the_permission_requirement(): void
    {
        Sanctum::actingAs($this->super);
        $id = $this->postJson('/api/v1/master/areas', ['name' => 'area api'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/master/areas/{$id}", ['name' => 'area api edit'])->assertOk();

        $this->superRole->revokePermissionTo(['Update:Area', 'Delete:Area']);
        Sanctum::actingAs($this->freshSuper());

        $this->putJson("/api/v1/master/areas/{$id}", ['name' => 'area api lagi'])->assertForbidden();
        $this->deleteJson("/api/v1/master/areas/{$id}")->assertForbidden();
        $this->assertSame('AREA API EDIT', Area::query()->findOrFail($id)->name);
        // Membaca dan membuat tetap boleh.
        $this->getJson('/api/v1/master/areas')->assertOk();
        $this->getJson("/api/v1/master/areas/{$id}")->assertOk();
        $this->postJson('/api/v1/master/areas', ['name' => 'area api dua'])->assertCreated();

        $this->superRole->givePermissionTo(['Update:Area', 'Delete:Area']);
        Sanctum::actingAs($this->freshSuper());
        $this->deleteJson("/api/v1/master/areas/{$id}")->assertOk();
    }

    public function test_the_panel_hides_and_refuses_what_the_role_no_longer_allows(): void
    {
        $this->actingAs($this->super);
        Livewire::test(ManageAreas::class)
            ->assertActionVisible('create')
            ->assertActionVisible(TestAction::make('edit')->table($this->area));

        $this->superRole->revokePermissionTo(['Create:Area', 'Update:Area']);
        $this->actingAs($this->freshSuper());

        Livewire::test(ManageAreas::class)
            ->assertOk()
            ->assertActionHidden('create')
            ->assertActionHidden(TestAction::make('edit')->table($this->area))
            ->assertActionVisible(TestAction::make('delete')->table($this->area));
    }

    public function test_both_projected_roles_round_trip_on_the_roles_page_and_a_box_can_be_unticked(): void
    {
        $this->actingAs($this->super);

        foreach ([$this->superRole, $this->areaRole] as $role) {
            $before = $this->permissionNames($role);
            $this->assertNotEmpty($before, $role->name);

            Livewire::test(EditRole::class, ['record' => $role->getKey()])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($before, $this->permissionNames($role), "Menyimpan role {$role->name} tanpa perubahan mengubah permission-nya.");
        }

        // Mencabut satu centang master data hanya mencabut centang itu.
        foreach ([$this->areaRole, $this->superRole] as $role) {
            $before = $this->permissionNames($role);

            Livewire::test(EditRole::class, ['record' => $role->getKey()])
                ->set('data.'.AreaResource::class, ['Create:Area', 'Delete:Area'])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame(array_values(array_diff($before, ['Update:Area'])), $this->permissionNames($role), $role->name);
        }

        $super = $this->freshSuper();
        $this->assertFalse(Gate::forUser($super)->allows('update', $this->area));
        $this->assertTrue(Gate::forUser($super)->allows('create', Area::class));

        // permissions:sync-super-role mengembalikan centang super_admin, tidak menyentuh Admin Badan Usaha.
        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 permission dibuat, 1 permission ditambahkan.')
            ->assertExitCode(0);

        $this->assertTrue(Gate::forUser($this->freshSuper())->allows('update', $this->area));
        $this->assertNotContains('Update:Area', $this->permissionNames($this->areaRole));
    }

    public function test_inline_creation_from_other_forms_needs_the_create_permission(): void
    {
        $createPosition = TestAction::make('createOption')->schemaComponent('position_id');
        $createDescription = TestAction::make('createOption')->schemaComponent('kpi_details_main.0.kpi_description_id_main');
        $positionModal = fn (): Testable => Livewire::test(ListUsers::class)
            ->selectTableRecords([$this->staff->getKey()])
            ->mountAction(TestAction::make('update_position')->table()->bulk());
        $kpiForm = fn (): Testable => Livewire::test(CreateKpi::class)
            ->fillForm(['kpi_details_main' => [['count_typeMain' => 'NON']]]);
        $undoRepeaterFake = Repeater::fake();

        try {
            $this->actingAs($this->super);
            $positionModal()->callAction($createPosition, ['name' => 'POSISI BARU'])->assertHasNoActionErrors();
            $kpiForm()->callAction($createDescription, ['description' => 'DESKRIPSI BARU'])->assertHasNoActionErrors();
            $this->assertTrue(Position::query()->where('name', 'POSISI BARU')->exists());
            $this->assertTrue(KpiDescription::query()->where('description', 'DESKRIPSI BARU')->exists());

            $this->superRole->revokePermissionTo(['Create:Position', 'Create:KpiDescription']);
            $this->actingAs($this->freshSuper());
            $positionModal()->assertActionHidden($createPosition);
            $kpiForm()->assertActionHidden($createDescription);

            // Admin badan usaha tertentu memegang Create:Position, tetapi Posisi tetap master data super admin.
            $this->actingAs($this->scoped);
            $positionModal()->assertActionHidden($createPosition);
        } finally {
            $undoRepeaterFake();
        }
    }

    public function test_users_import_creates_missing_master_data_only_with_the_create_permission(): void
    {
        // Satu baris per master data yang belum ada: Area, Divisi, lalu Posisi.
        $import = static function (string $suffix): UsersImport {
            $import = new UsersImport;
            $import->model(['id_karyawan' => "A-{$suffix}", 'nama_lengkap' => "Area {$suffix}", 'role' => 'STAFF', 'area' => "AREA {$suffix}", 'divisi' => 'UMUM']);
            $import->model(['id_karyawan' => "D-{$suffix}", 'nama_lengkap' => "Divisi {$suffix}", 'role' => 'STAFF', 'area' => 'COO', 'divisi' => "DIVISI {$suffix}"]);
            $import->model(['id_karyawan' => "P-{$suffix}", 'nama_lengkap' => "Posisi {$suffix}", 'role' => 'STAFF', 'area' => 'COO', 'divisi' => 'UMUM', 'position' => "POSISI {$suffix}"]);

            return $import;
        };
        $created = static fn (string $suffix): array => [
            Area::query()->where('name', "AREA {$suffix}")->exists(),
            Divisi::query()->where('name', "DIVISI {$suffix}")->exists(),
            Position::query()->where('name', "POSISI {$suffix}")->exists(),
            User::query()->whereIn('employee_id', ["A-{$suffix}", "D-{$suffix}", "P-{$suffix}"])->count(),
        ];

        $this->superRole->revokePermissionTo(['Create:Area', 'Create:Divisi', 'Create:Position']);
        $this->actingAs($this->freshSuper());

        $this->assertSame([
            'Baris 2: Anda tidak memiliki izin untuk membuat Area baru: AREA DITOLAK',
            'Baris 3: Anda tidak memiliki izin untuk membuat Divisi baru: DIVISI DITOLAK',
            'Baris 4: Anda tidak memiliki izin untuk membuat Posisi baru: POSISI DITOLAK',
        ], $import('DITOLAK')->getErrors());
        $this->assertSame([false, false, false, 0], $created('DITOLAK'));

        $this->superRole->givePermissionTo(['Create:Area', 'Create:Divisi', 'Create:Position']);
        $this->actingAs($this->freshSuper());
        $this->assertSame([], $import('SUPER')->getErrors());
        $this->assertSame([true, true, true, 3], $created('SUPER'));

        // Tanpa login (CLI, seeder) yang belum ada tetap dibuat.
        auth()->logout();
        $this->assertSame([], $import('CLI')->getErrors());
        $this->assertSame([true, true, true, 3], $created('CLI'));
    }

    /**
     * Satu record per resource master data, yang tidak terkena larangan lain di policy-nya (bukan Jabatan ADMIN,
     * bukan versi aturan terkunci, bukan komponen yang sudah dipakai).
     *
     * @return array<string, Model>
     */
    private function records(): array
    {
        $category = KpiCategory::query()->firstOrCreate(['name' => 'KATEGORI UJI']);

        return [
            'ApprovalRule' => new ApprovalRule(['name' => 'Aturan uji']),
            'Area' => $this->area,
            'AttendanceComponent' => AttendanceComponent::query()->firstOrCreate(['code' => 'uji_izin_khusus'], [
                'name' => 'Uji', 'unit' => AttendanceComponent::UNIT_DAY, 'sort_order' => 99, 'is_active' => true,
            ]),
            'Divisi' => $this->fixtureDivisi($this->area),
            'JobLevel' => $this->fixtureRole('STAFF'),
            'KpiCategory' => $category,
            'KpiDescription' => new KpiDescription(['description' => 'Deskripsi uji', 'kpi_category_id' => $category->id]),
            'Position' => Position::query()->firstOrCreate(['name' => 'POSISI UJI']),
            'ScoringRule' => new ScoringRule(['name' => 'Versi uji', 'effective_from' => '2099-01']),
        ];
    }

    private function allows(User $user, string $ability, Model $record): bool
    {
        $this->resetAccessMemos();

        return Gate::forUser($user)->allows(
            $ability,
            in_array($ability, [...self::ABILITIES_WITHOUT_MODEL, 'viewAny'], true) ? $record::class : $record,
        );
    }

    private function freshSuper(): User
    {
        $this->resetAccessMemos();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return User::query()->findOrFail($this->super->getKey());
    }

    /**
     * @return list<string>
     */
    private function permissionNames(Role $role): array
    {
        return $role->fresh()->permissions()->pluck('name')->sort()->values()->all();
    }
}
