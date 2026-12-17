<?php

namespace App\Console\Commands;

use App\Models\User;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Spatie\Permission\PermissionRegistrar;

class SyncSuperRolePermissionsCommand extends Command
{
    protected $signature = 'permissions:sync-super-role';

    protected $description = 'Buat permission yang dikenal aplikasi dan pastikan role super_admin memegang semuanya';

    /**
     * Guard panel admin dan katalog permission yang dikenal aplikasi (sama dengan isi halaman Peran).
     * Dipakai juga oleh `permissions:prune-stale` dan `foundation:audit`.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function catalog(): array
    {
        // deploy.sh menjalankan migrate sebelum optimize: config yang di-cache masih milik rilis sebelumnya
        // dan katalognya bisa berbeda. Katalog selalu dibaca dari file config rilis ini.
        if (app()->configurationIsCached()) {
            config(['filament-shield' => require config_path('filament-shield.php')]);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return [Utils::getFilamentAuthGuard(), array_values(FilamentShield::getEntitiesPermissions() ?? [])];
    }

    /**
     * Tidak ada Gate::before: role super_admin hanya bisa melakukan apa yang permission-nya dipegang.
     * Daftar permission diambil dari katalog Shield (yang juga dipakai halaman Peran), lalu barisnya
     * dibuat di sini. shield:generate tidak dipanggil (dilarang di AppServiceProvider; perintah itu bisa
     * menulis policy). Aman dijalankan ulang; role lain tidak disentuh, tidak ada permission yang dilepas,
     * dan role super_admin tidak dibuat di sini (itu tugas proyeksi, `access:sync-roles`).
     */
    public function handle(): int
    {
        [$guard, $catalog] = self::catalog();

        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $name = User::superAdminRoleName();
        $role = $registrar->getRoleClass()::query()
            ->where('name', $name)
            ->where('guard_name', $guard)
            ->first();

        if ($role === null) {
            $this->error("Role {$name} (guard {$guard}) tidak ditemukan. Tidak ada yang diubah.");

            return self::FAILURE;
        }

        $permissionClass = $registrar->getPermissionClass();
        $existing = $permissionClass::query()->where('guard_name', $guard)->pluck('name')->all();
        $missing = array_values(array_diff($catalog, $existing));

        foreach ($missing as $permission) {
            $permissionClass::create(['name' => $permission, 'guard_name' => $guard]);
        }

        $unattached = $permissionClass::query()
            ->where('guard_name', $guard)
            ->whereNotIn('id', $role->permissions()->pluck('id'))
            ->get();

        if ($unattached->isNotEmpty()) {
            $role->givePermissionTo($unattached);
        }

        $registrar->forgetCachedPermissions();

        $this->info(sprintf(
            'Role %s: %d permission dibuat, %d permission ditambahkan.',
            $name,
            count($missing),
            $unattached->count(),
        ));

        return self::SUCCESS;
    }
}
