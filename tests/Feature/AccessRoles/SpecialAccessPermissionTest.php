<?php

namespace Tests\Feature\AccessRoles;

use App\Models\Area;
use App\Models\Attendance;
use App\Models\Cutpoint;
use App\Models\User;
use App\Policies\AttendancePolicy;
use App\Policies\CutpointPolicy;
use App\Services\AccessRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesDataAccessFixtures;
use Tests\TestCase;

/**
 * Akses khusus yang dulu ditulis di kode (username 'darkini' untuk kehadiran, user id 3 untuk cutpoint)
 * sekarang permission `ManageAll:Attendance` dan `ManageTeam:Cutpoint`. Migrasi memberikannya langsung ke
 * akun yang sama, sehingga perilaku akun itu tidak berubah.
 */
class SpecialAccessPermissionTest extends TestCase
{
    use CreatesDataAccessFixtures;
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_06_130000_grant_special_access_and_master_data_permissions.php';

    private Area $home;

    private Area $other;

    private User $super;

    private User $scoped;

    /** Akun ber-id 3: atasan approval `member`. */
    private User $three;

    private User $member;

    private User $outsider;

    private User $otherLead;

    private User $darkini;

    private Cutpoint $memberCutpoint;

    private Cutpoint $outsiderCutpoint;

    private Cutpoint $ownCutpoint;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetAccessMemos();

        $this->home = $this->fixtureArea('COO');
        $this->other = $this->fixtureArea('ULS');

        $this->super = $this->fixtureGlobalAdmin('super', $this->home);
        $this->scoped = $this->fixtureScopedAdmin('scoped', $this->home, [$this->home]);
        $this->three = User::unguarded(fn (): User => $this->fixtureUser('lead_three', 'COORDINATOR', $this->home, null, ['id' => 3]));
        $this->member = $this->fixtureUser('member', 'STAFF', $this->home, $this->three);
        $this->otherLead = $this->fixtureUser('other_lead', 'COORDINATOR', $this->other);
        $this->outsider = $this->fixtureUser('outsider', 'STAFF', $this->other, $this->otherLead);
        // Pengecekan lama tidak membedakan huruf besar/kecil.
        $this->darkini = $this->fixtureUser('Darkini', 'STAFF', $this->home);

        $this->memberCutpoint = $this->cutpoint($this->member);
        $this->outsiderCutpoint = $this->cutpoint($this->outsider);
        $this->ownCutpoint = $this->cutpoint($this->three);

        foreach ([$this->member, $this->outsider] as $owner) {
            Attendance::query()->create(['user_id' => $owner->id, 'periode' => '2026-09', 'work_days' => 20]);
        }

        $this->resetAccessMemos();
    }

    protected function tearDown(): void
    {
        $this->resetAccessMemos();

        parent::tearDown();
    }

    public function test_the_named_accounts_keep_exactly_their_old_access_after_the_migration(): void
    {
        $this->assertSame(3, (int) $this->three->id);

        // Kode baru sebelum migrasi: username dan id saja tidak memberi apa-apa.
        $this->assertSame(0, DB::table('model_has_permissions')->count());
        $this->assertFalse(AttendancePolicy::canManageAllAttendance($this->darkini));
        $this->assertFalse(CutpointPolicy::canManageTeamCutpoints($this->three));
        $this->assertFalse(Gate::forUser($this->three)->allows('create', Cutpoint::class));

        $this->migration()->up();

        $this->assertSame(['ManageAll:Attendance'], $this->directPermissions($this->darkini));
        $this->assertSame(['ManageTeam:Cutpoint'], $this->directPermissions($this->three));
        $this->assertSame(2, DB::table('model_has_permissions')->count());

        // 'darkini': seluruh data kehadiran, sama dengan super admin.
        $darkini = $this->freshUser($this->darkini);
        $this->assertTrue(AttendancePolicy::canManageAllAttendance($darkini));
        $this->assertNull(AttendancePolicy::visibleUserIds($darkini));
        $this->assertTrue(AttendancePolicy::canManageUser($darkini, $this->outsider->id));
        $this->assertTrue(Gate::forUser($darkini)->allows('viewAny', Attendance::class));
        $this->assertTrue(Gate::forUser($darkini)->allows('create', Attendance::class));
        Sanctum::actingAs($darkini);
        $this->assertCount(2, $this->getJson('/api/v1/attendances?per_page=100')->assertOk()->json('data'));
        // ...dan tidak lebih: cutpoint tetap hanya miliknya sendiri.
        $this->assertFalse(CutpointPolicy::canManageTeamCutpoints($darkini));
        $this->assertFalse(Gate::forUser($darkini)->allows('view', $this->memberCutpoint));

        // User id 3: cutpoint bawahan approval-nya (lihat, buat, ubah, hapus); bukan miliknya sendiri, bukan
        // karyawan lain, tanpa pulihkan/hapus permanen. Persis cabang `$user->id === 3` yang lama.
        $three = $this->freshUser($this->three);
        $gate = Gate::forUser($three);
        $this->assertTrue($gate->allows('create', Cutpoint::class));

        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertTrue($gate->allows($ability, $this->memberCutpoint), $ability);
            $this->assertFalse($gate->allows($ability, $this->outsiderCutpoint), $ability);
            $this->assertFalse($gate->allows($ability, $this->ownCutpoint), $ability);
        }

        foreach (['restore', 'forceDelete'] as $ability) {
            $this->assertFalse($gate->allows($ability, $this->memberCutpoint), $ability);
        }

        $this->resetAccessMemos();
        Sanctum::actingAs($three);
        $this->assertSame(
            [$this->memberCutpoint->id],
            collect($this->getJson('/api/v1/cutpoints?per_page=100')->assertOk()->json('data'))->pluck('id')->all(),
        );
        // ...dan tidak lebih: kehadiran tetap mengikuti approval line.
        $this->assertFalse(AttendancePolicy::canManageAllAttendance($three));
        $this->assertSame([$this->member->id], AttendancePolicy::visibleUserIds($three));
    }

    public function test_the_migration_is_idempotent_reaches_soft_deleted_accounts_and_down_removes_the_direct_grants(): void
    {
        $this->darkini->delete();

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(2, DB::table('model_has_permissions')->count());
        $this->assertSame(['ManageAll:Attendance'], $this->directPermissions($this->darkini));

        // Role tidak ikut berubah saat dijalankan ulang.
        $areaAdmin = Role::findByName(AccessRoleService::AREA_ADMIN, 'web');
        $this->assertEqualsCanonicalizing(ShieldPermissionCatalogTest::MASTER_DATA, $areaAdmin->permissions()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(
            ShieldPermissionCatalogTest::CATALOG,
            Role::findByName(User::superAdminRoleName(), 'web')->permissions()->pluck('name')->all(),
        );
        $this->assertSame(count(ShieldPermissionCatalogTest::CATALOG), Permission::query()->count());

        // Pemberian ke akun lain (bukan yang disebut migrasi) tidak disentuh down().
        $this->fixtureDirectPermission($this->otherLead, CutpointPolicy::MANAGE_TEAM_PERMISSION);

        $this->migration()->down();

        $this->assertSame([], $this->directPermissions($this->darkini));
        $this->assertSame([], $this->directPermissions($this->three));
        $this->assertSame(['ManageTeam:Cutpoint'], $this->directPermissions($this->otherLead));
        $this->assertFalse(CutpointPolicy::canManageTeamCutpoints($this->freshUser($this->three)));
        $this->assertSame(count(ShieldPermissionCatalogTest::CATALOG), Permission::query()->count());
    }

    public function test_the_migration_does_nothing_for_accounts_that_do_not_exist(): void
    {
        $this->darkini->forceDelete();
        Cutpoint::query()->where('user_id', $this->three->id)->forceDelete();
        $this->member->forceFill(['approval_id' => null])->save();
        $this->three->forceDelete();

        $this->migration()->up();

        $this->assertSame(0, DB::table('model_has_permissions')->count());

        $this->migration()->down();
    }

    public function test_only_the_exact_username_counts_as_the_special_attendance_account(): void
    {
        // Collation `_ci` MySQL menyamakan keduanya dengan 'darkini'; yang dihitung hanya beda huruf besar/kecil.
        $padded = $this->fixtureUser('darkini ', 'STAFF', $this->home);
        $accented = $this->fixtureUser('darkíni', 'STAFF', $this->home);

        $this->migration()->up();

        $this->assertSame(['ManageAll:Attendance'], $this->directPermissions($this->darkini));

        foreach ([$padded, $accented] as $lookalike) {
            $this->assertSame([], $this->directPermissions($lookalike), $lookalike->username);
            $this->assertFalse(AttendancePolicy::canManageAllAttendance($this->freshUser($lookalike)), $lookalike->username);
        }

        $this->assertSame(0, Artisan::call('foundation:audit'));
        $block = Str::between(Artisan::output(), '== Akun akses khusus (username darkini, user id 3) ==', '== Paritas');

        $this->assertMatchesRegularExpression('/^\| '.$this->darkini->id.'\s+\| Darkini\s+\|/m', $block);
        $this->assertMatchesRegularExpression('/^\| 3\s+\| lead_three\s+\|/m', $block);

        foreach ([$padded, $accented] as $lookalike) {
            $this->assertDoesNotMatchRegularExpression('/^\| '.$lookalike->id.'\s+\|/m', $block, $lookalike->username);
        }
    }

    public function test_another_account_gets_the_capability_with_the_permission_and_not_without_it(): void
    {
        $clerk = $this->fixtureUser('clerk', 'STAFF', $this->other);

        // Tanpa permission: akun biasa.
        $this->assertFalse(AttendancePolicy::canManageAllAttendance($clerk));
        $this->assertFalse(Gate::forUser($clerk)->allows('viewAny', Attendance::class));
        $this->assertFalse(Gate::forUser($this->otherLead)->allows('create', Cutpoint::class));
        $this->assertFalse(Gate::forUser($this->otherLead)->allows('update', $this->outsiderCutpoint));
        $this->assertFalse(Gate::forUser($this->otherLead)->allows('view', $this->outsiderCutpoint));

        // Langsung ke akun.
        $this->fixtureDirectPermission($clerk, AttendancePolicy::MANAGE_ALL_PERMISSION);
        $clerk = $this->freshUser($clerk);
        $this->assertTrue(AttendancePolicy::canManageAllAttendance($clerk));
        $this->assertNull(AttendancePolicy::visibleUserIds($clerk));
        $this->assertTrue(Gate::forUser($clerk)->allows('viewAny', Attendance::class));

        // Lewat peran buatan sendiri.
        $role = Role::create(['name' => 'Pengelola Potongan Poin', 'guard_name' => 'web']);
        $role->givePermissionTo(CutpointPolicy::MANAGE_TEAM_PERMISSION);
        $this->otherLead->assignRole($role);
        $this->resetAccessMemos();

        $lead = $this->freshUser($this->otherLead);
        $this->assertTrue(Gate::forUser($lead)->allows('create', Cutpoint::class));
        $this->assertTrue(Gate::forUser($lead)->allows('update', $this->outsiderCutpoint));
        $this->assertTrue(Gate::forUser($lead)->allows('view', $this->outsiderCutpoint));
        $this->assertFalse(Gate::forUser($lead)->allows('update', $this->memberCutpoint));

        // Dicabut lagi: kembali seperti semula.
        $role->revokePermissionTo(CutpointPolicy::MANAGE_TEAM_PERMISSION);
        $this->resetAccessMemos();
        $this->assertFalse(Gate::forUser($this->freshUser($this->otherLead))->allows('update', $this->outsiderCutpoint));
    }

    public function test_the_permissions_change_nothing_for_admin_accounts(): void
    {
        // super_admin memegang keduanya lewat permissions:sync-super-role; jangkauannya memang sudah penuh.
        $this->assertTrue($this->super->holdsPermission(AttendancePolicy::MANAGE_ALL_PERMISSION));
        $this->assertTrue($this->super->holdsPermission(CutpointPolicy::MANAGE_TEAM_PERMISSION));
        $this->assertTrue(Gate::forUser($this->super)->allows('forceDelete', $this->outsiderCutpoint));

        // Admin badan usaha: aturan jangkauannya diperiksa lebih dulu, jadi ManageTeam:Cutpoint tidak mengubah apa pun.
        $abilities = ['view', 'update', 'delete', 'restore', 'forceDelete'];
        $before = $this->cutpointAnswers($this->scoped, $abilities);

        $this->assertFalse($this->scoped->holdsPermission(CutpointPolicy::MANAGE_TEAM_PERMISSION));
        Role::findByName(AccessRoleService::AREA_ADMIN, 'web')->givePermissionTo(CutpointPolicy::MANAGE_TEAM_PERMISSION);
        $this->resetAccessMemos();

        $scoped = $this->freshUser($this->scoped);
        $this->assertTrue($scoped->holdsPermission(CutpointPolicy::MANAGE_TEAM_PERMISSION));
        $this->assertSame($before, $this->cutpointAnswers($scoped, $abilities));
        $this->assertTrue(Gate::forUser($scoped)->allows('update', $this->memberCutpoint));
        $this->assertFalse(Gate::forUser($scoped)->allows('view', $this->outsiderCutpoint));
    }

    /**
     * @param  list<string>  $abilities
     * @return array<string, bool>
     */
    private function cutpointAnswers(User $user, array $abilities): array
    {
        $answers = [];

        foreach (['member' => $this->memberCutpoint, 'outsider' => $this->outsiderCutpoint, 'own' => $this->ownCutpoint] as $name => $cutpoint) {
            foreach ($abilities as $ability) {
                $answers["{$ability}:{$name}"] = Gate::forUser($user)->allows($ability, $cutpoint);
            }
        }

        return $answers;
    }

    private function cutpoint(User $owner): Cutpoint
    {
        return Cutpoint::query()->create([
            'user_id' => $owner->id, 'point' => 1, 'periode' => '2026-09', 'keterangan' => 'Cutpoint '.$owner->username,
        ]);
    }

    private function migration(): object
    {
        return require database_path(self::MIGRATION);
    }

    private function freshUser(User $user): User
    {
        $this->resetAccessMemos();

        return User::withTrashed()->findOrFail($user->getKey());
    }

    /**
     * @return list<string>
     */
    private function directPermissions(User $user): array
    {
        return DB::table('model_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'model_has_permissions.permission_id')
            ->where('model_has_permissions.model_type', $user->getMorphClass())
            ->where('model_has_permissions.model_id', $user->id)
            ->orderBy('permissions.name')
            ->pluck('permissions.name')
            ->all();
    }
}
