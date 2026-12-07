<?php

namespace App\Services;

use App\Models\JobLevel;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * Proyeksi aturan akses lama ke role spatie (fase 5.2).
 *
 * Sumber kebenaran tetap Jabatan ADMIN + users.data_access. Service ini satu-satunya penulis dua role
 * spatie berikut, di kedua nilai config('access.driver'):
 *
 * - `super_admin`        : Jabatan ADMIN dengan akses seluruh badan usaha.
 * - `Admin Badan Usaha`  : Jabatan ADMIN dengan data_access 'selected'.
 * - tanpa keduanya       : selain itu.
 *
 * Perhitungannya sengaja di PHP, bukan SQL: collation `_ci` menyamakan 'admin' dan 'ADMIN ', sedangkan
 * User::hasAdminJobLevel() membandingkan nama Jabatan secara persis.
 *
 * DataAccessService membaca dua role ini hanya bila access.driver = 'spatie' (fase 5.3). Permission yang
 * dipegang role `super_admin` (Horizon, Log Viewer, "Masuk sebagai") dibaca lewat role ini di kedua mode;
 * lihat User::holdsPermission(). Role lain yang dibuat lewat halaman Peran tidak disentuh.
 */
class AccessRoleService
{
    /** Sama dengan config('filament-shield.super_admin.name'). */
    public const SUPER_ADMIN = 'super_admin';

    public const AREA_ADMIN = 'Admin Badan Usaha';

    /** Role yang dikelola proyeksi; jangan diberikan atau dicabut dengan tangan. */
    public const MANAGED_ROLES = [self::SUPER_ADMIN, self::AREA_ADMIN];

    public const GUARD = 'web';

    private bool $tablesExist = false;

    /**
     * Role yang seharusnya dimiliki user menurut aturan lama (Jabatan ADMIN + data_access). Sengaja tidak
     * memanggil predikat DataAccessService: di mode 'spatie' predikat itu membaca hasil proyeksi ini.
     */
    public static function expectedRole(User $user): ?string
    {
        if (! $user->hasAdminJobLevel()) {
            return null;
        }

        return $user->data_access === User::DATA_ACCESS_SELECTED ? self::AREA_ADMIN : self::SUPER_ADMIN;
    }

    public static function isManagedRole(string $name): bool
    {
        return in_array($name, self::MANAGED_ROLES, true);
    }

    /**
     * Tabel spatie sudah ada. False di jeda deploy (kode baru, migrasi belum jalan) dan di tes yang
     * membangun skema sendiri; saat itu proyeksi dilewati supaya penyimpanan user tidak gagal.
     */
    public function tablesExist(): bool
    {
        return $this->tablesExist = $this->tablesExist
            || (Schema::hasTable($this->table('roles')) && Schema::hasTable($this->table('model_has_roles')));
    }

    /**
     * Membuat dua role proyeksi bila belum ada.
     */
    public function ensureRoles(): void
    {
        $existing = $this->roleIds();

        foreach (array_diff(self::MANAGED_ROLES, array_keys($existing)) as $name) {
            Role::query()->create(['name' => $name, 'guard_name' => self::GUARD]);
        }
    }

    /**
     * Menyamakan role spatie satu user dengan aturan lama. Mengembalikan true bila ada yang diubah.
     *
     * Atribut dan relasi pada $user tidak dipakai: user, Jabatan, dan role terpasangnya dibaca ulang dengan
     * kunci baris di transaksi yang menulis pivot (lihat projectLocked()).
     */
    public function project(User $user): bool
    {
        if (! $user->exists || ! $this->tablesExist()) {
            return false;
        }

        $roleIds = $this->roleIds();
        $changed = $this->projectLocked($user->getKey(), $roleIds);

        if ($changed) {
            $user->unsetRelation('roles');
        }

        return $changed;
    }

    /**
     * Menyamakan semua user dengan role_id tertentu (dipakai saat nama Jabatan berubah atau Jabatan dihapus).
     */
    public function projectJobLevel(int|string $jobLevelId): void
    {
        if (! $this->tablesExist()) {
            return;
        }

        $roleIds = $this->roleIds();

        User::withTrashed()
            ->where('role_id', $jobLevelId)
            ->with('role')
            ->chunkById(500, function (Collection $users) use (&$roleIds): void {
                $assigned = $this->assignedRoles($users->modelKeys(), $roleIds);

                foreach ($users as $user) {
                    // Bacaan chunk hanya penyaring; yang ditulis dihitung ulang di bawah kunci baris.
                    if (($assigned[$user->getKey()] ?? []) !== array_filter([self::expectedRole($user)])) {
                        $this->projectLocked($user->getKey(), $roleIds);
                    }
                }
            });
    }

    /**
     * Menyamakan (atau, dengan $dryRun, hanya membandingkan) semua user termasuk yang soft-deleted.
     *
     * @return array{
     *     users: int,
     *     super_admin: int,
     *     area_admin: int,
     *     none: int,
     *     differences: list<array{id: int|string, username: ?string, expected: ?string, actual: list<string>}>
     * }
     */
    public function syncAll(bool $dryRun = false): array
    {
        $result = ['users' => 0, 'super_admin' => 0, 'area_admin' => 0, 'none' => 0, 'differences' => []];

        if (! $dryRun) {
            $this->ensureRoles();
        }

        $roleIds = $this->roleIds();

        User::withTrashed()
            ->with('role')
            ->chunkById(500, function (Collection $users) use (&$result, &$roleIds, $dryRun): void {
                $assigned = $this->assignedRoles($users->modelKeys(), $roleIds);

                foreach ($users as $user) {
                    $expected = self::expectedRole($user);
                    $actual = $assigned[$user->getKey()] ?? [];

                    $result['users']++;
                    $result[match ($expected) {
                        self::SUPER_ADMIN => 'super_admin',
                        self::AREA_ADMIN => 'area_admin',
                        default => 'none',
                    }]++;

                    if ($actual === array_filter([$expected])) {
                        continue;
                    }

                    $result['differences'][] = [
                        'id' => $user->getKey(),
                        'username' => $user->username,
                        'expected' => $expected,
                        'actual' => $actual,
                    ];

                    // Bacaan chunk bisa basi saat akun diedit bersamaan; yang ditulis dihitung ulang di bawah kunci baris.
                    if (! $dryRun) {
                        $this->projectLocked($user->getKey(), $roleIds);
                    }
                }
            });

        return $result;
    }

    /**
     * Mengunci baris user, lalu membaca ulang user, Jabatan, dan role proyeksi terpasangnya di transaksi yang
     * sama dengan penulisan pivot. Dua penyimpanan yang bertumpang tindih (mis. impor dan edit akun) jadi
     * berurutan, dan yang terakhir selalu memproyeksikan data_access dan role_id yang sudah tersimpan, bukan
     * atribut model yang dimuat sebelumnya. Cabut dan pasang dalam satu transaksi: tidak ada saat user memegang
     * dua role proyeksi atau tanpa role.
     *
     * Jabatan dan pivot dibaca dengan kunci juga supaya MySQL (REPEATABLE READ) memberi data terkini, bukan
     * snapshot transaksi pemanggil. Percobaan ulang saat deadlock hanya berlaku bila ini transaksi terluar.
     *
     * @param  array<string, int|string>  $roleIds  id role proyeksi; dilengkapi bila role belum ada
     */
    private function projectLocked(int|string $userId, array &$roleIds): bool
    {
        return DB::transaction(function () use ($userId, &$roleIds): bool {
            $subject = User::withTrashed()->lockForUpdate()->find($userId);

            if (! $subject instanceof User) {
                return false;
            }

            $subject->setRelation('role', filled($subject->role_id)
                ? JobLevel::query()->sharedLock()->find($subject->role_id)
                : null);

            $expected = self::expectedRole($subject);

            if ($expected !== null && ! isset($roleIds[$expected])) {
                $this->ensureRoles();
                $roleIds = $this->roleIds();
            }

            $actual = $this->assignedRoles([$userId], $roleIds, lock: true)[$userId] ?? [];

            if ($actual === array_filter([$expected])) {
                return false;
            }

            $remove = array_diff($actual, [$expected]);

            if ($remove !== []) {
                $subject->roles()->detach(array_values(array_intersect_key($roleIds, array_flip($remove))));
            }

            if ($expected !== null && ! in_array($expected, $actual, true)) {
                $subject->roles()->attach($roleIds[$expected]);
            }

            return true;
        }, 3);
    }

    /**
     * Role proyeksi yang terpasang per user, urut nama, dalam satu query.
     *
     * @param  array<int, int|string>  $userIds
     * @param  array<string, int|string>  $roleIds
     * @return array<int|string, list<string>>
     */
    private function assignedRoles(array $userIds, array $roleIds, bool $lock = false): array
    {
        if ($roleIds === [] || $userIds === []) {
            return [];
        }

        $pivotRole = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $morphKey = config('permission.column_names.model_morph_key') ?: 'model_id';
        $names = array_flip($roleIds);
        $assigned = [];

        DB::table($this->table('model_has_roles'))
            ->where('model_type', (new User)->getMorphClass())
            ->whereIn($morphKey, $userIds)
            ->whereIn($pivotRole, array_values($roleIds))
            ->when($lock, static fn ($query) => $query->lockForUpdate())
            ->get([$morphKey, $pivotRole])
            ->each(function (object $row) use (&$assigned, $names, $morphKey, $pivotRole): void {
                $assigned[$row->{$morphKey}][] = $names[$row->{$pivotRole}];
            });

        return array_map(static function (array $names): array {
            sort($names);

            return $names;
        }, $assigned);
    }

    /**
     * Id dua role proyeksi yang sudah ada, per nama kanonik. Nama dicocokkan oleh database (seperti
     * index unik-nya), jadi tidak pernah mencoba membuat kembaran yang hanya beda kapital.
     *
     * @return array<string, int|string>
     */
    private function roleIds(): array
    {
        $ids = [];

        foreach (self::MANAGED_ROLES as $name) {
            $id = Role::query()->where('name', $name)->where('guard_name', self::GUARD)->value('id');

            if ($id !== null) {
                $ids[$name] = $id;
            }
        }

        return $ids;
    }

    private function table(string $key): string
    {
        return (string) config("permission.table_names.{$key}", $key);
    }
}
