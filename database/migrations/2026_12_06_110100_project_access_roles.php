<?php

use App\Services\AccessRoleService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Membuat dua role proyeksi (`super_admin`, `Admin Badan Usaha`) dan memasangnya sekali ke semua akun
 * menurut aturan lama. Perhitungannya lewat DataAccessService di PHP, sama persis dengan
 * `php artisan access:sync-roles`; setelah ini observer yang menjaganya.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(AccessRoleService::class)->syncAll();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $roles = config('permission.table_names.roles');

        // Baris pivot ikut terhapus lewat FK cascade.
        DB::table($roles)
            ->where('guard_name', AccessRoleService::GUARD)
            ->whereIn('name', AccessRoleService::MANAGED_ROLES)
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
