<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Membuat lima permission custom (Horizon, Log Viewer, "Masuk sebagai") dan memberikannya ke role
 * `super_admin`, yang harus memegang semua permission (lihat `php artisan permissions:sync-super-role`).
 * `Admin Badan Usaha` tidak mendapat apa-apa: sebelum ini pun hanya super admin yang boleh ketiganya.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roles = (string) config('permission.table_names.roles', 'roles');

        if (! Schema::hasTable($roles) || ! Schema::hasColumn($roles, 'guard_name')
            || ! DB::table($roles)->where('name', User::superAdminRoleName())->exists()) {
            return;
        }

        if (Artisan::call('permissions:sync-super-role') !== 0) {
            throw new RuntimeException('permissions:sync-super-role gagal: '.trim(Artisan::output()));
        }
    }

    public function down(): void
    {
        // Permission yang sudah diberikan tidak dicabut.
    }
};
