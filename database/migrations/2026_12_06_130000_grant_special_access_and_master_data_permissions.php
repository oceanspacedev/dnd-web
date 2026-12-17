<?php

use App\Models\User;
use App\Policies\AttendancePolicy;
use App\Policies\CutpointPolicy;
use App\Services\AccessRoleService;
use App\Support\MasterDataPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Fase 5.4: akses khusus dan master data menjadi permission, tanpa mengubah siapa boleh apa.
 *
 * - `ManageAll:Attendance` dan `ManageTeam:Cutpoint` menggantikan pengecekan username 'darkini' dan user id 3
 *   di kode. Keduanya diberikan LANGSUNG ke akun yang sama (termasuk yang soft-deleted), bila akunnya ada.
 * - `Create:X`/`Update:X`/`Delete:X` master data (App\Support\MasterDataPermissions) diberikan ke kedua role
 *   proyeksi. Policy baru memeriksanya setelah baris permission-nya ada, jadi tidak ada jeda tanpa akses.
 * - `super_admin` memegang semuanya lewat `permissions:sync-super-role`, yang juga membuat barisnya.
 *
 * Aman dijalankan ulang.
 */
return new class extends Migration
{
    private const ATTENDANCE_USERNAME = 'darkini';

    private const CUTPOINT_USER_ID = 3;

    public function up(): void
    {
        if (! $this->permissionTablesExist()) {
            return;
        }

        $guard = AccessRoleService::GUARD;
        $roles = (string) config('permission.table_names.roles', 'roles');

        // Membuat semua baris permission katalog (termasuk master data) dan memberikannya ke super_admin.
        // Tanpa role super_admin baris master data tidak dibuat, jadi syaratnya belum berlaku bagi siapa pun.
        if (DB::table($roles)->where('name', User::superAdminRoleName())->where('guard_name', $guard)->exists()
            && Artisan::call('permissions:sync-super-role') !== 0) {
            throw new RuntimeException('permissions:sync-super-role gagal: '.trim(Artisan::output()));
        }

        $permissions = $this->permissionIds($this->specialPermissions(), create: true);
        $masterData = $this->permissionIds(MasterDataPermissions::keys(), create: false);

        $areaAdminRole = DB::table($roles)->where('name', AccessRoleService::AREA_ADMIN)->where('guard_name', $guard)->value('id');

        if ($areaAdminRole !== null) {
            $pivotRole = config('permission.column_names.role_pivot_key') ?: 'role_id';
            $pivotPermission = config('permission.column_names.permission_pivot_key') ?: 'permission_id';

            DB::table((string) config('permission.table_names.role_has_permissions'))->insertOrIgnore(array_map(
                static fn (int $permissionId): array => [$pivotPermission => $permissionId, $pivotRole => $areaAdminRole],
                array_values($masterData),
            ));
        }

        foreach ($this->specialHolders() as $permission => $userIds) {
            DB::table((string) config('permission.table_names.model_has_permissions'))->insertOrIgnore(array_map(
                fn (int $userId): array => $this->directGrant($permissions[$permission], $userId),
                $userIds,
            ));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Mencabut pemberian langsung ke akun yang disebut di atas. Baris permission dan centang di role tidak
     * dicabut: kode sebelum fase 5.4 tidak membacanya.
     */
    public function down(): void
    {
        if (! $this->permissionTablesExist()) {
            return;
        }

        $permissions = $this->permissionIds($this->specialPermissions(), create: false);

        foreach ($this->specialHolders() as $permission => $userIds) {
            if (! isset($permissions[$permission])) {
                continue;
            }

            foreach ($userIds as $userId) {
                DB::table((string) config('permission.table_names.model_has_permissions'))
                    ->where($this->directGrant($permissions[$permission], $userId))
                    ->delete();
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @return list<string>
     */
    private function specialPermissions(): array
    {
        return [AttendancePolicy::MANAGE_ALL_PERMISSION, CutpointPolicy::MANAGE_TEAM_PERMISSION];
    }

    /**
     * Akun yang sebelumnya disebut di kode: username dicocokkan tanpa membedakan huruf besar/kecil (seperti
     * pengecekan lama), id persis. Kosong bila akunnya tidak ada.
     *
     * Username dibandingkan di PHP: collation `_ci` MySQL menyamakan 'darkini ' dan 'darkíni' dengan 'darkini',
     * jadi SQL hanya mengambil kandidat.
     *
     * @return array<string, list<int>>
     */
    private function specialHolders(): array
    {
        $ids = static fn ($query): array => $query->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        return [
            AttendancePolicy::MANAGE_ALL_PERMISSION => DB::table('users')
                ->whereRaw('LOWER(username) LIKE ?', [self::ATTENDANCE_USERNAME.'%'])
                ->get(['id', 'username'])
                ->filter(static fn (object $user): bool => strtolower((string) $user->username) === self::ATTENDANCE_USERNAME)
                ->map(static fn (object $user): int => (int) $user->id)
                ->values()
                ->all(),
            CutpointPolicy::MANAGE_TEAM_PERMISSION => $ids(
                DB::table('users')->where('id', self::CUTPOINT_USER_ID),
            ),
        ];
    }

    /**
     * @param  list<string>  $names
     * @return array<string, int>
     */
    private function permissionIds(array $names, bool $create): array
    {
        $table = (string) config('permission.table_names.permissions', 'permissions');
        $guard = AccessRoleService::GUARD;

        if ($create) {
            $existing = DB::table($table)->where('guard_name', $guard)->whereIn('name', $names)->pluck('name')->all();

            DB::table($table)->insert(array_map(
                static fn (string $name): array => ['name' => $name, 'guard_name' => $guard, 'created_at' => now(), 'updated_at' => now()],
                array_values(array_diff($names, $existing)),
            ));
        }

        return DB::table($table)
            ->where('guard_name', $guard)
            ->whereIn('name', $names)
            ->pluck('id', 'name')
            ->map(static fn ($id): int => (int) $id)
            ->only($names)
            ->all();
    }

    /**
     * @return array<string, int|string>
     */
    private function directGrant(int $permissionId, int $userId): array
    {
        return [
            config('permission.column_names.permission_pivot_key') ?: 'permission_id' => $permissionId,
            'model_type' => (new User)->getMorphClass(),
            config('permission.column_names.model_morph_key') ?: 'model_id' => $userId,
        ];
    }

    private function permissionTablesExist(): bool
    {
        $roles = (string) config('permission.table_names.roles', 'roles');

        return Schema::hasTable($roles)
            && Schema::hasColumn($roles, 'guard_name')
            && Schema::hasTable((string) config('permission.table_names.permissions', 'permissions'))
            && Schema::hasTable('users');
    }
};
