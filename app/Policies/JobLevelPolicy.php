<?php

namespace App\Policies;

use App\Models\JobLevel;
use App\Models\User;
use App\Services\DataAccessService;
use Illuminate\Auth\Access\Response;

/**
 * Jabatan (JobLevel, dulu Role) adalah master data lintas badan usaha: hanya super admin
 * (ADMIN dengan akses seluruh badan usaha) yang boleh melihat dan mengelolanya.
 * Nama jabatan menentukan status ADMIN, jadi mengelola jabatan sama dengan memberi hak admin.
 */
class JobLevelPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, JobLevel $role): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, JobLevel $role): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, JobLevel $role): Response|bool
    {
        if (! $this->canManage($user)) {
            return false;
        }

        // Menghapus Jabatan ADMIN mencabut ADMIN dari semua pemegangnya; super admin terakhir harus tersisa.
        return DataAccessService::isLastGlobalAdminJobLevel($role)
            ? Response::deny(DataAccessService::LAST_GLOBAL_ADMIN_MESSAGE)
            : Response::allow();
    }

    /**
     * Determine whether the user can bulk delete models.
     */
    public function deleteAny(User $user): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, JobLevel $role): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can bulk restore models.
     */
    public function restoreAny(User $user): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, JobLevel $role): Response|bool
    {
        return $this->delete($user, $role);
    }

    /**
     * Determine whether the user can bulk permanently delete models.
     */
    public function forceDeleteAny(User $user): bool
    {
        return $this->canManage($user);
    }

    private function canManage(User $user): bool
    {
        return DataAccessService::hasGlobalAccess($user);
    }
}
