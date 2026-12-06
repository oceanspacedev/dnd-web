<?php

namespace App\Observers;

use App\Models\JobLevel;
use App\Models\User;
use App\Services\AccessRoleService;

/**
 * Menjaga role spatie (`super_admin`, `Admin Badan Usaha`) tetap sama dengan aturan lama (Jabatan ADMIN +
 * data_access), di kedua nilai config('access.driver'). Bersama AccessRoleService, satu-satunya penulis dua role itu.
 *
 * Penulisan yang melewati event Eloquent (query builder, insert massal, saveQuietly, SQL langsung) tidak
 * tertangkap di sini; `php artisan access:sync-roles` menyamakannya kembali.
 */
class AccessRoleObserver
{
    public function __construct(private readonly AccessRoleService $roles) {}

    public function created(User|JobLevel $model): void
    {
        // Jabatan baru belum punya karyawan.
        if ($model instanceof User) {
            $this->roles->project($model);
        }
    }

    public function updated(User|JobLevel $model): void
    {
        if ($model instanceof JobLevel) {
            // Hanya nama Jabatan yang menentukan status ADMIN.
            if ($model->wasChanged('name')) {
                $this->roles->projectJobLevel($model->getKey());
            }

            return;
        }

        // Hanya Jabatan dan data_access yang menentukan role; penyimpanan lain tidak menambah query.
        if ($model->wasChanged(['role_id', 'data_access'])) {
            $this->roles->project($model);
        }
    }

    public function restored(User $user): void
    {
        $this->roles->project($user);
    }

    public function deleted(User|JobLevel $model): void
    {
        // Karyawan dari Jabatan yang dihapus bukan ADMIN lagi. Karyawan yang dihapus tetap memegang role-nya.
        if ($model instanceof JobLevel) {
            $this->roles->projectJobLevel($model->getKey());
        }
    }
}
