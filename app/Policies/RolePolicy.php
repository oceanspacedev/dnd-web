<?php

namespace App\Policies;

use App\Models\User;
use App\Services\AccessRoleService;
use App\Services\DataAccessService;
use Spatie\Permission\Models\Role;

/**
 * Role spatie (halaman Peran, /admin/shield/roles) hanya untuk super admin: ADMIN dengan akses seluruh
 * badan usaha, yaitu pemegang role `super_admin` hasil proyeksi. Tanpa policy ini Filament mengizinkan
 * setiap karyawan mengelola role.
 *
 * Jabatan (master lama bernama "role") diatur JobLevelPolicy, bukan di sini.
 */
class RolePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function view(User $user, Role $role): bool
    {
        return $this->canManage($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, Role $role): bool
    {
        return $this->canManage($user);
    }

    /**
     * Dua role proyeksi tidak boleh dihapus: pivot-nya ikut terhapus dan paritas dengan aturan lama hilang.
     */
    public function delete(User $user, Role $role): bool
    {
        return $this->canManage($user) && ! AccessRoleService::isManagedRole((string) $role->name);
    }

    /**
     * Hapus massal dimatikan karena tidak memeriksa role satu per satu.
     */
    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, Role $role): bool
    {
        return $this->canManage($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function forceDelete(User $user, Role $role): bool
    {
        return $this->delete($user, $role);
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }

    public function replicate(User $user, Role $role): bool
    {
        return $this->canManage($user);
    }

    public function reorder(User $user): bool
    {
        return $this->canManage($user);
    }

    /**
     * Sumbernya DataAccessService, sama seperti policy lain, jadi mengikuti config('access.driver'). Role
     * `super_admin` adalah proyeksi dari aturan lama (lihat AccessRoleService): kedua mode menunjuk orang yang sama.
     */
    private function canManage(User $user): bool
    {
        return DataAccessService::hasGlobalAccess($user);
    }
}
