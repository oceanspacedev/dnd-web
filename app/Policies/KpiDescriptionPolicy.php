<?php

namespace App\Policies;

use App\Models\KpiDescription;
use App\Models\User;
use App\Services\DataAccessService;

/**
 * Deskripsi KPI adalah master data lintas badan usaha: hanya super admin
 * (ADMIN dengan akses seluruh badan usaha) yang boleh melihat dan mengelolanya.
 */
class KpiDescriptionPolicy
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
    public function view(User $user, KpiDescription $kpiDescription): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->canWrite($user, 'Create:KpiDescription');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, KpiDescription $kpiDescription): bool
    {
        return $this->canWrite($user, 'Update:KpiDescription');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, KpiDescription $kpiDescription): bool
    {
        return $this->canWrite($user, 'Delete:KpiDescription');
    }

    /**
     * Determine whether the user can bulk delete models.
     */
    public function deleteAny(User $user): bool
    {
        return $this->canWrite($user, 'Delete:KpiDescription');
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, KpiDescription $kpiDescription): bool
    {
        return $this->canWrite($user, 'Delete:KpiDescription');
    }

    /**
     * Determine whether the user can bulk restore models.
     */
    public function restoreAny(User $user): bool
    {
        return $this->canWrite($user, 'Delete:KpiDescription');
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, KpiDescription $kpiDescription): bool
    {
        return $this->canWrite($user, 'Delete:KpiDescription');
    }

    /**
     * Determine whether the user can bulk permanently delete models.
     */
    public function forceDeleteAny(User $user): bool
    {
        return $this->canWrite($user, 'Delete:KpiDescription');
    }

    /**
     * Menulis master data: jangkauan data (canManage) dan permission Shield yang dicentang di halaman Peran.
     */
    private function canWrite(User $user, string $permission): bool
    {
        return $this->canManage($user) && $user->holdsMasterDataPermission($permission);
    }

    private function canManage(User $user): bool
    {
        return DataAccessService::hasGlobalAccess($user);
    }
}
