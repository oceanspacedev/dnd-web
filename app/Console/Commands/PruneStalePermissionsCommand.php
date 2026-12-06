<?php

namespace App\Console\Commands;

use App\Services\AccessRoleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

class PruneStalePermissionsCommand extends Command
{
    protected $signature = 'permissions:prune-stale {--force : Hapus baris yang terdaftar}';

    protected $description = 'Daftar permission yang tidak dikenal aplikasi (usang); dengan --force, hapus';

    /**
     * Usang = baris permission guard panel yang namanya tidak ada di katalog `permissions:sync-super-role`
     * (isi halaman Peran). Tanpa --force hanya membaca. Tidak pernah dipanggil dari migrasi, seeder, atau
     * perintah sync: daftarnya harus dibaca orang lebih dulu.
     */
    public function handle(AccessRoleService $roles): int
    {
        if (! $roles->tablesExist()) {
            $this->error('Tabel role spatie belum ada. Jalankan php artisan migrate lebih dulu.');

            return self::FAILURE;
        }

        $stale = self::stale();

        if ($stale === []) {
            $this->info('Tidak ada permission usang.');

            return self::SUCCESS;
        }

        $this->table(['Permission', 'Role pemegang', 'User pemegang langsung'], array_map(fn (array $row): array => [
            $row['name'],
            DB::table($this->tableName('role_has_permissions'))->where($this->pivotKey(), $row['id'])->count(),
            DB::table($this->tableName('model_has_permissions'))->where($this->pivotKey(), $row['id'])->count(),
        ], $stale));

        $count = count($stale);

        if (! $this->option('force')) {
            $this->line("{$count} permission usang ditemukan. Jalankan dengan --force untuk menghapusnya.");

            return self::SUCCESS;
        }

        $registrar = app(PermissionRegistrar::class);

        // Lewat model: baris pivot (role dan user) ikut terhapus.
        $registrar->getPermissionClass()::query()
            ->whereKey(array_column($stale, 'id'))
            ->get()
            ->each
            ->delete();

        $registrar->forgetCachedPermissions();

        $this->info("{$count} permission usang dihapus.");

        return self::SUCCESS;
    }

    /**
     * Baris permission guard panel yang tidak ada di katalog. Nama dibandingkan persis (beda kapital = usang);
     * guard lain tidak pernah ikut. Hanya membaca, tanpa cache spatie.
     *
     * @return list<array{id: int|string, name: string}>
     */
    public static function stale(): array
    {
        [$guard, $catalog] = SyncSuperRolePermissionsCommand::catalog();

        return DB::table((string) config('permission.table_names.permissions', 'permissions'))
            ->where('guard_name', $guard)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->reject(static fn (object $row): bool => in_array((string) $row->name, $catalog, true))
            ->map(static fn (object $row): array => ['id' => $row->id, 'name' => (string) $row->name])
            ->values()
            ->all();
    }

    private function tableName(string $key): string
    {
        return (string) config("permission.table_names.{$key}", $key);
    }

    private function pivotKey(): string
    {
        return config('permission.column_names.permission_pivot_key') ?: 'permission_id';
    }
}
