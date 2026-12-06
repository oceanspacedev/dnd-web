<?php

namespace Tests\Concerns;

use Spatie\Permission\PermissionRegistrar;

/**
 * Untuk tes yang membangun skemanya sendiri (tanpa RefreshDatabase): membuat tabel spatie lewat migrasi
 * aslinya, supaya proyeksi role berjalan saat user dibuat dan tes yang sama lulus di ACCESS_DRIVER=spatie.
 * Panggil setelah koneksi database tes disiapkan dan sebelum user pertama dibuat.
 */
trait CreatesSpatiePermissionTables
{
    protected function createSpatiePermissionTables(): void
    {
        (require database_path('migrations/2026_12_06_110000_create_permission_tables.php'))->up();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
