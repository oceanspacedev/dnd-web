<?php

namespace Tests\Feature\AccessRoles;

use App\Filament\Resources\JobLevels\Pages\ManageJobLevels;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Area;
use App\Models\JobLevel;
use App\Models\User;
use App\Services\AccessRoleService;
use App\Services\DataAccessService;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesDataAccessFixtures;
use Tests\TestCase;

/**
 * Fase 5.3: config('access.driver') menentukan dari mana DataAccessService membaca "siapa ADMIN / super admin".
 * Kedua mode harus memberi jawaban yang sama; proyeksi tetap satu-satunya penulis dua role spatie.
 */
class AccessDriverTest extends TestCase
{
    use CreatesDataAccessFixtures;
    use RefreshDatabase;

    private const SUPER = AccessRoleService::SUPER_ADMIN;

    private const AREA_ADMIN = AccessRoleService::AREA_ADMIN;

    private Area $home;

    private Area $other;

    private Area $third;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetAccessMemos();
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->home = $this->fixtureArea('COO');
        $this->other = $this->fixtureArea('ULS');
        $this->third = $this->fixtureArea('GMD');
    }

    protected function tearDown(): void
    {
        $this->resetAccessMemos();

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return ['legacy' => ['legacy'], 'spatie' => ['spatie']];
    }

    public function test_the_default_driver_is_legacy_and_unknown_values_fall_back_to_it(): void
    {
        $this->assertStringContainsString("env('ACCESS_DRIVER', 'legacy')", (string) file_get_contents(config_path('access.php')));
        $this->assertMatchesRegularExpression('/^ACCESS_DRIVER=legacy$/m', (string) file_get_contents(base_path('.env.example')));

        $staff = $this->fixtureUser('staff', 'STAFF', $this->home);
        // Role dipasang dengan tangan: hanya mode 'spatie' yang membacanya.
        $staff->roles()->attach(Role::query()->where('name', self::SUPER)->value('id'));

        foreach (['legacy' => false, 'spatie' => true, 'Spatie' => false, '' => false, 'shield' => false] as $driver => $reads) {
            config(['access.driver' => $driver]);

            $this->assertSame($reads, DataAccessService::usesSpatieRoles(), "driver '{$driver}'");
            $this->assertSame($reads, DataAccessService::hasGlobalAccess($staff->fresh()), "driver '{$driver}'");
        }

        config(['access.driver' => null]);
        $this->assertFalse(DataAccessService::usesSpatieRoles());
    }

    public function test_both_drivers_give_the_same_answers_for_every_kind_of_account(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $scoped = $this->fixtureScopedAdmin('scoped', $this->home, [$this->other]);
        $manager = $this->fixtureUser('manager', 'MANAGER', $this->other);
        $staff = $this->fixtureUser('staff', 'STAFF', $this->other, $manager);
        $this->fixtureUser('outsider', 'STAFF', $this->third);
        // Nama Jabatan yang hanya mirip ADMIN bukan ADMIN.
        $this->fixtureUser('lookalike', 'Admin', $this->other);
        // Akun yang dihapus tetap dihitung sebagai pemilik data (akun ADMIN maupun bukan).
        $this->fixtureGlobalAdmin('trashed_super', $this->home)->delete();
        $this->fixtureScopedAdmin('trashed_scoped', $this->other, [$this->third])->delete();
        $this->fixtureUser('trashed_staff', 'STAFF', $this->other, $manager)->delete();

        $initial = $this->assertSameAnswersInBothDrivers('awal');

        // Matriksnya memang memuat setiap jenis akun.
        $this->assertSame(self::SUPER, $initial['accounts']['super']['role']);
        $this->assertSame(self::AREA_ADMIN, $initial['accounts']['scoped']['role']);
        $this->assertSame(self::SUPER, $initial['accounts']['trashed_super']['role']);
        $this->assertSame(self::AREA_ADMIN, $initial['accounts']['trashed_scoped']['role']);

        foreach (['manager', 'staff', 'outsider', 'lookalike', 'trashed_staff'] as $username) {
            $this->assertNull($initial['accounts'][$username]['role'], $username);
        }

        $this->assertTrue($initial['accounts']['super']['last']);
        $this->assertSame([$this->other->id], $initial['accounts']['scoped']['allowed']);

        // Setiap jalur tulis yang lewat event Eloquent menjaga kedua mode tetap sama.
        $scoped->update(['data_access' => User::DATA_ACCESS_ALL]);
        $this->assertSameAnswersInBothDrivers('admin badan usaha menjadi super admin');

        $scoped->forceFill(['data_access' => User::DATA_ACCESS_SELECTED])->save();
        $this->assertSameAnswersInBothDrivers('kembali ke badan usaha tertentu');

        // Promosi tanpa memilih akses data: model membatasinya ke badan usaha sendiri.
        $staff->update(['role_id' => $this->fixtureRole('ADMIN')->id]);
        $promoted = $this->assertSameAnswersInBothDrivers('staff dipromosikan menjadi ADMIN');
        $this->assertSame(self::AREA_ADMIN, $promoted['accounts']['staff']['role']);

        $staff->update(['role_id' => $this->fixtureRole('STAFF')->id]);
        $this->assertSameAnswersInBothDrivers('ADMIN diturunkan menjadi staff');

        $second = $this->fixtureGlobalAdmin('second_super', $this->third);
        $this->assertSameAnswersInBothDrivers('super admin kedua');

        $second->delete();
        $this->assertSameAnswersInBothDrivers('super admin kedua dihapus');

        $second->restore();
        $this->assertSameAnswersInBothDrivers('super admin kedua dipulihkan');

        $second->forceDelete();
        $this->assertSameAnswersInBothDrivers('super admin kedua dihapus permanen');

        // Nama Jabatan diganti: semua pemegangnya berhenti menjadi ADMIN, lalu kembali.
        $adminLevel = $this->fixtureRole('ADMIN');
        $adminLevel->update(['name' => 'ADMINISTRATOR']);
        $renamed = $this->assertSameAnswersInBothDrivers('Jabatan ADMIN diganti nama');
        $this->assertNull($renamed['accounts']['super']['role']);
        $this->assertSame([], $renamed['admins']);

        $adminLevel->update(['name' => 'ADMIN']);
        $back = $this->assertSameAnswersInBothDrivers('Jabatan dikembalikan menjadi ADMIN');
        $this->assertSame($initial['accounts']['super'], $back['accounts']['super']);

        $this->fixtureRole('MANAGER')->update(['name' => 'ADMIN']);
        $this->assertSameAnswersInBothDrivers('Jabatan lain diganti nama menjadi ADMIN');

        $adminLevel->delete();
        $this->assertSameAnswersInBothDrivers('Jabatan ADMIN dihapus');

        $this->assertSame($super->id, $back['accounts']['super']['id']);
    }

    public function test_a_write_that_skips_eloquent_events_is_reported_and_repaired_by_the_sync(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $staff = $this->fixtureUser('staff', 'STAFF', $this->home);

        // Query builder melewati observer: role spatie tertinggal sampai disamakan.
        DB::table('users')->where('id', $staff->id)->update(['role_id' => $this->fixtureRole('ADMIN')->id]);
        DB::table('users')->where('id', $super->id)->update(['data_access' => User::DATA_ACCESS_SELECTED]);

        $this->artisan('access:sync-roles', ['--dry-run' => true])
            ->expectsOutputToContain('Paritas: 2 selisih')
            ->assertExitCode(1);

        $this->artisan('access:sync-roles')->assertExitCode(0);
        $this->artisan('access:sync-roles', ['--dry-run' => true])
            ->expectsOutputToContain('Paritas: 0 selisih')
            ->assertExitCode(0);

        $answers = $this->assertSameAnswersInBothDrivers('setelah disamakan', checkParityCommand: false);
        $this->assertSame(self::SUPER, $answers['accounts']['staff']['role']);
        $this->assertSame(self::AREA_ADMIN, $answers['accounts']['super']['role']);
    }

    public function test_a_role_attached_by_hand_does_not_survive_the_next_projection(): void
    {
        config(['access.driver' => 'spatie']);

        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $staff = $this->fixtureUser('staff', 'STAFF', $this->home);
        $superRoleId = Role::query()->where('name', self::SUPER)->value('id');

        // Lewat API spatie: langsung disamakan lagi oleh listener di AppServiceProvider.
        $staff->assignRole(self::SUPER);
        $this->assertSame([], $this->rolesOf($staff));
        $this->assertFalse(DataAccessService::hasGlobalAccess($staff->fresh()));

        $staff->syncRoles([self::SUPER, self::AREA_ADMIN]);
        $this->assertSame([], $this->rolesOf($staff));

        $super->removeRole(self::SUPER);
        $this->assertSame([self::SUPER], $this->rolesOf($super));
        $this->assertTrue(DataAccessService::hasGlobalAccess($super->fresh()));

        // Ditulis langsung ke pivot (tanpa event): hilang pada proyeksi berikutnya atas akun itu...
        $staff->roles()->attach($superRoleId);
        $this->assertTrue(DataAccessService::hasGlobalAccess($staff->fresh()));
        app(AccessRoleService::class)->project($staff);
        $this->assertSame([], $this->rolesOf($staff));
        $this->assertFalse(DataAccessService::hasGlobalAccess($staff->fresh()));

        // ...dan pada access:sync-roles.
        $staff->roles()->attach($superRoleId);
        $this->artisan('access:sync-roles', ['--dry-run' => true])->assertExitCode(1);
        $this->artisan('access:sync-roles')->assertExitCode(0);
        $this->assertSame([], $this->rolesOf($staff));

        // Role buatan sendiri tidak disentuh, dan tidak memberi akses ADMIN.
        Role::query()->create(['name' => 'Auditor', 'guard_name' => 'web']);
        $staff->assignRole('Auditor');
        $this->assertSame(['Auditor'], $staff->fresh()->getRoleNames()->all());
        $this->assertFalse(DataAccessService::isAdmin($staff->fresh()));

        // Role bernama sama di guard lain bukan role proyeksi.
        $apiRole = Role::query()->create(['name' => self::SUPER, 'guard_name' => 'api']);
        $staff->roles()->attach($apiRole->id);
        $this->assertFalse(DataAccessService::isAdmin($staff->fresh()));
        $this->assertFalse(DataAccessService::scopeAdminAccounts(User::query()->whereKey($staff->id))->exists());
    }

    public function test_the_two_projected_roles_cannot_be_renamed(): void
    {
        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $superRole = Role::query()->where('name', self::SUPER)->firstOrFail();
        $areaRole = Role::query()->where('name', self::AREA_ADMIN)->firstOrFail();
        $custom = Role::query()->create(['name' => 'Auditor', 'guard_name' => 'web']);

        foreach ([[$superRole, ['name' => 'bos']], [$areaRole, ['name' => 'Admin Area']], [$superRole, ['guard_name' => 'api']]] as [$role, $change]) {
            try {
                $role->fresh()->update($change);
                $this->fail('Role proyeksi tidak boleh diubah: '.json_encode($change));
            } catch (ValidationException $exception) {
                $this->assertSame('Nama role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.', $exception->getMessage());
            }
        }

        $this->assertSame([self::AREA_ADMIN, 'Auditor', self::SUPER], Role::query()->orderBy('name')->pluck('name')->all());

        $custom->update(['name' => 'Pemeriksa']);
        $this->assertSame('Pemeriksa', $custom->fresh()->name);

        $this->actingAs($super);

        Livewire::test(EditRole::class, ['record' => $superRole->getKey()])
            ->fillForm(['name' => 'bos'])
            ->call('save')
            ->assertHasFormErrors(['name']);

        // Menyimpan tanpa mengganti nama (mis. mencentang permission) tetap boleh.
        Livewire::test(EditRole::class, ['record' => $superRole->getKey()])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(self::SUPER, $superRole->fresh()->name);
        $this->assertTrue(DataAccessService::hasGlobalAccess($super->fresh()));
    }

    #[DataProvider('drivers')]
    public function test_the_last_super_admin_cannot_be_deleted(string $driver): void
    {
        config(['access.driver' => $driver]);

        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $scoped = $this->fixtureScopedAdmin('scoped', $this->home, [$this->home]);
        $staff = $this->fixtureUser('staff', 'STAFF', $this->home);
        // Super admin yang sudah dihapus tidak dihitung.
        $this->fixtureGlobalAdmin('trashed_super', $this->home)->delete();

        $this->assertTrue(DataAccessService::isLastGlobalAdmin($super));
        $this->assertFalse(DataAccessService::isLastGlobalAdmin($scoped));
        $this->assertFalse(DataAccessService::isLastGlobalAdmin($staff));

        foreach (['delete', 'forceDelete'] as $ability) {
            $response = Gate::forUser($super)->inspect($ability, $super);
            $this->assertTrue($response->denied(), $ability);
            $this->assertSame(DataAccessService::LAST_GLOBAL_ADMIN_MESSAGE, $response->message());
            $this->assertTrue(Gate::forUser($super)->allows($ability, $scoped), $ability);
            $this->assertTrue(Gate::forUser($super)->allows($ability, $staff), $ability);
        }

        $this->actingAs($super);

        Livewire::test(ListUsers::class)
            ->assertTableActionHidden(DeleteAction::class, $super)
            ->assertTableActionVisible(DeleteAction::class, $staff)
            ->callTableBulkAction(DeleteBulkAction::class, [$super, $staff]);

        $this->assertFalse($super->fresh()->trashed());
        $this->assertTrue($staff->fresh()->trashed());

        Livewire::test(EditUser::class, ['record' => $super->getKey()])
            ->assertActionHidden(DeleteAction::class);

        // Dengan super admin lain, akun ini boleh dihapus (oleh dirinya di panel, oleh yang lain di API).
        $second = $this->fixtureGlobalAdmin('second_super', $this->home);
        $this->resetAccessMemos();

        $this->assertFalse(DataAccessService::isLastGlobalAdmin($super->fresh()));
        $this->assertTrue(Gate::forUser($super->fresh())->allows('delete', $super->fresh()));

        $this->actingAs($second, 'sanctum')
            ->deleteJson("/api/v1/users/{$super->id}")
            ->assertOk();
        $this->assertTrue($super->fresh()->trashed());

        // Sekarang $second yang terakhir: API menolak menghapus dirinya, policy menolak siapa pun.
        $this->resetAccessMemos();
        $second = $second->fresh();
        $this->assertTrue(DataAccessService::isLastGlobalAdmin($second));
        $this->actingAs($second, 'sanctum')
            ->deleteJson("/api/v1/users/{$second->id}")
            ->assertStatus(422);
        $this->assertFalse(Gate::forUser($second)->allows('delete', $second));
        $this->assertFalse($second->fresh()->trashed());
    }

    #[DataProvider('drivers')]
    public function test_the_admin_job_level_cannot_be_renamed_or_deleted_while_it_holds_the_last_super_admin(string $driver): void
    {
        config(['access.driver' => $driver]);

        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $this->fixtureUser('staff', 'STAFF', $this->home);
        $adminLevel = $this->fixtureRole('ADMIN');
        $staffLevel = $this->fixtureRole('STAFF');

        $this->assertTrue(DataAccessService::isLastGlobalAdminJobLevel($adminLevel));
        $this->assertFalse(DataAccessService::isLastGlobalAdminJobLevel($staffLevel));

        $response = Gate::forUser($super)->inspect('delete', $adminLevel);
        $this->assertTrue($response->denied());
        $this->assertSame(DataAccessService::LAST_GLOBAL_ADMIN_MESSAGE, $response->message());
        $this->assertFalse(Gate::forUser($super)->allows('forceDelete', $adminLevel));
        $this->assertTrue(Gate::forUser($super)->allows('delete', $staffLevel));

        $this->actingAs($super);

        Livewire::test(ManageJobLevels::class)
            ->assertTableActionHidden(DeleteAction::class, $adminLevel)
            ->assertTableActionVisible(DeleteAction::class, $staffLevel)
            ->callTableAction(EditAction::class, $adminLevel, ['name' => 'ADMINISTRATOR'])
            ->assertHasTableActionErrors(['name']);

        $this->assertSame('ADMIN', $adminLevel->fresh()->name);

        // Mengubah level tanpa mengganti nama tetap boleh.
        Livewire::test(ManageJobLevels::class)
            ->callTableAction(EditAction::class, $adminLevel, ['name' => 'ADMIN', 'level' => 90])
            ->assertHasNoTableActionErrors();

        $this->assertSame(90, $adminLevel->fresh()->level);

        Livewire::test(ManageJobLevels::class)
            ->callTableBulkAction(DeleteBulkAction::class, [$adminLevel, $staffLevel]);

        $this->assertNotNull($adminLevel->fresh());
        $this->assertNull($staffLevel->fresh());
        $this->assertTrue(DataAccessService::hasGlobalAccess($super->fresh()));
    }

    #[DataProvider('drivers')]
    public function test_the_last_two_super_admins_cannot_be_deleted_together_in_bulk(string $driver): void
    {
        config(['access.driver' => $driver]);

        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $second = $this->fixtureGlobalAdmin('second_super', $this->home);

        // Policy memeriksa satu per satu: masing-masing boleh dihapus karena yang lain masih ada.
        foreach (['delete', 'forceDelete'] as $ability) {
            $this->assertTrue(Gate::forUser($super)->allows($ability, $super), $ability);
            $this->assertTrue(Gate::forUser($super)->allows($ability, $second), $ability);
        }

        $this->actingAs($super);

        foreach ([DeleteBulkAction::class, ForceDeleteBulkAction::class] as $action) {
            Livewire::test(ListUsers::class)
                ->callTableBulkAction($action, [$super, $second])
                ->assertNotified(DataAccessService::LAST_GLOBAL_ADMIN_MESSAGE);

            foreach ([$super, $second] as $admin) {
                $this->assertNotNull($admin->fresh(), $action);
                $this->assertFalse($admin->fresh()->trashed(), $action);
                $this->assertTrue(DataAccessService::hasGlobalAccess($admin->fresh()), $action);
            }
        }

        // Dengan super admin ketiga yang tidak dipilih, keduanya boleh dihapus sekaligus.
        $third = $this->fixtureGlobalAdmin('third_super', $this->home);
        $this->resetAccessMemos();
        $this->actingAs($third);

        Livewire::test(ListUsers::class)
            ->callTableBulkAction(DeleteBulkAction::class, [$super, $second]);

        $this->assertTrue($super->fresh()->trashed());
        $this->assertTrue($second->fresh()->trashed());
        $this->assertTrue(DataAccessService::isLastGlobalAdmin($third->fresh()));
    }

    #[DataProvider('drivers')]
    public function test_two_admin_job_levels_holding_the_only_super_admins_cannot_be_deleted_together(string $driver): void
    {
        config(['access.driver' => $driver]);

        $super = $this->fixtureGlobalAdmin('super', $this->home);
        $adminLevel = $this->fixtureRole('ADMIN');
        // Nama Jabatan tidak unik: Jabatan ADMIN kedua memegang super admin lain.
        $secondAdminLevel = JobLevel::query()->create(['name' => User::ROLE_ADMIN, 'level' => 100]);
        $second = $this->fixtureUser('second_super', 'STAFF', $this->home, null, [
            'role_id' => $secondAdminLevel->id,
            'data_access' => User::DATA_ACCESS_ALL,
        ]);
        $staffLevel = $this->fixtureRole('STAFF');

        $this->assertTrue(DataAccessService::hasGlobalAccess($second));
        $this->assertTrue(Gate::forUser($super)->allows('delete', $adminLevel));
        $this->assertTrue(Gate::forUser($super)->allows('delete', $secondAdminLevel));

        $this->actingAs($super);

        Livewire::test(ManageJobLevels::class)
            ->callTableBulkAction(DeleteBulkAction::class, [$adminLevel, $secondAdminLevel, $staffLevel])
            ->assertNotified(DataAccessService::LAST_GLOBAL_ADMIN_MESSAGE);

        $this->assertNotNull($adminLevel->fresh());
        $this->assertNotNull($secondAdminLevel->fresh());
        $this->assertNotNull($staffLevel->fresh());
        $this->assertTrue(DataAccessService::hasGlobalAccess($super->fresh()));
        $this->assertTrue(DataAccessService::hasGlobalAccess($second->fresh()));

        // Selama satu Jabatan ADMIN dengan super admin tersisa, Jabatan ADMIN lain boleh ikut dihapus massal.
        Livewire::test(ManageJobLevels::class)
            ->callTableBulkAction(DeleteBulkAction::class, [$secondAdminLevel, $staffLevel]);

        $this->assertNull($secondAdminLevel->fresh());
        $this->assertNull($staffLevel->fresh());
        $this->assertNotNull($adminLevel->fresh());
        $this->assertTrue(DataAccessService::isLastGlobalAdmin($super->fresh()));
    }

    /**
     * Jawaban semua predikat publik DataAccessService di mode 'legacy' dan 'spatie' harus sama persis,
     * dan perintah paritas tidak menemukan selisih.
     *
     * @return array<string, mixed> jawaban (sama di kedua mode)
     */
    private function assertSameAnswersInBothDrivers(string $stage, bool $checkParityCommand = true): array
    {
        $original = config('access.driver');

        if ($checkParityCommand) {
            $this->artisan('access:sync-roles', ['--dry-run' => true])
                ->expectsOutputToContain('Paritas: 0 selisih')
                ->assertExitCode(0);
        }

        config(['access.driver' => 'legacy']);
        $legacy = $this->answers();

        config(['access.driver' => 'spatie']);
        $spatie = $this->answers();

        config(['access.driver' => $original]);
        $this->resetAccessMemos();

        $this->assertSame($legacy, $spatie, "Jawaban mode legacy dan spatie berbeda ({$stage}).");

        return $legacy;
    }

    /**
     * @return array<string, mixed>
     */
    private function answers(): array
    {
        $this->resetAccessMemos();

        $users = User::withTrashed()->orderBy('id')->get();
        $areaIds = Area::query()->orderBy('id')->pluck('id')->all();
        $ids = static fn ($query): array => $query->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $answers = [
            'admins' => $ids(DataAccessService::scopeAdminAccounts(User::withTrashed())),
            'not_admins' => $ids(DataAccessService::scopeAdminAccounts(User::withTrashed(), exclude: true)),
            'global_admins' => $ids(DataAccessService::scopeGlobalAdmins(User::withTrashed())),
            'guest' => [
                DataAccessService::isAdmin(null),
                DataAccessService::hasGlobalAccess(null),
                DataAccessService::isAreaScopedAdmin(null),
                DataAccessService::allowedAreaIds(null),
                DataAccessService::visibleUserIds(null),
            ],
            'accounts' => [],
        ];

        foreach ($users as $actor) {
            // Model segar per aktor: tidak ada relasi yang terbawa dari pengukuran sebelumnya.
            $actor = User::withTrashed()->findOrFail($actor->id);

            $row = [
                'id' => (int) $actor->id,
                'role' => match (true) {
                    DataAccessService::hasGlobalAccess($actor) => self::SUPER,
                    DataAccessService::isAreaScopedAdmin($actor) => self::AREA_ADMIN,
                    default => null,
                },
                'is_admin' => [DataAccessService::isAdmin($actor), $actor->isAdmin()],
                'admin_account' => [DataAccessService::isAdminAccount($actor), DataAccessService::isAdminAccount((int) $actor->id)],
                'allowed' => DataAccessService::allowedAreaIds($actor),
                'scope_key' => DataAccessService::scopeKey($actor),
                'employees' => DataAccessService::canAccessEmployees($actor),
                'supervisor' => DataAccessService::isTeamSupervisor($actor),
                'another_global' => DataAccessService::anotherGlobalAdminExists($actor),
                'last' => DataAccessService::isLastGlobalAdmin($actor),
                'visible' => DataAccessService::visibleUserIds($actor),
                'writable' => DataAccessService::writableUserIds($actor),
                'scope_employees' => $ids(DataAccessService::scopeEmployees(User::withTrashed(), $actor)),
                'scope_owned' => $ids(DataAccessService::scopeOwnedRecords(User::withTrashed(), $actor, 'users.id')),
                'scope_writable' => $ids(DataAccessService::scopeWritableUsers(User::withTrashed(), $actor)),
                'areas' => array_map(static fn ($areaId): bool => DataAccessService::canAccessArea($actor, $areaId), $areaIds),
                'targets' => [],
            ];

            foreach ($users as $target) {
                $row['targets'][$target->username] = [
                    DataAccessService::isEmployeeInScope($actor, $target),
                    DataAccessService::isEmployeeInScope($actor, (int) $target->id),
                    DataAccessService::canSeeUser($actor, $target),
                    DataAccessService::canSeeUser($actor, (int) $target->id, includeTeam: false, includeSelf: false),
                    DataAccessService::canWriteForUser($actor, $target),
                    DataAccessService::canWriteForUser($actor, (int) $target->id),
                    DataAccessService::coversTeamOf($actor, $target),
                    DataAccessService::coversReachOf($actor, $target),
                    Gate::forUser($actor)->allows('update', $target),
                    Gate::forUser($actor)->allows('delete', $target),
                ];
            }

            $answers['accounts'][$actor->username] = $row;
        }

        return $answers;
    }

    /**
     * @return list<string>
     */
    private function rolesOf(User $user): array
    {
        return DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', $user->getMorphClass())
            ->where('model_has_roles.model_id', $user->getKey())
            ->orderBy('roles.name')
            ->pluck('roles.name')
            ->all();
    }
}
