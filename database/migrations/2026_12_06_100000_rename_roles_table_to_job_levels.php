<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel `roles` milik dnd sebenarnya master Jabatan. Namanya dikosongkan supaya
 * spatie/laravel-permission bisa memakai `roles` di rilis berikutnya.
 *
 * Yang ikut pindah otomatis: semua kolom, primary key, dan FK
 * `approval_rules.role_id` (MySQL dan SQLite memperbarui rujukannya saat rename).
 * `users.role_id` tidak punya FK, hanya index, dan namanya sengaja tidak diubah.
 */
return new class extends Migration
{
    /** Detik menunggu metadata lock sebelum menyerah (bawaan MySQL: 1 tahun). */
    private const LOCK_WAIT_SECONDS = 5;

    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            throw new RuntimeException('Rename dibatalkan: tabel `roles` tidak ditemukan.');
        }

        if (Schema::hasColumn('roles', 'guard_name')) {
            throw new RuntimeException(
                'Rename dibatalkan: tabel `roles` yang ada milik spatie/laravel-permission (punya kolom guard_name), bukan master Jabatan.'
            );
        }

        if (Schema::hasTable('job_levels')) {
            throw new RuntimeException('Rename dibatalkan: tabel `job_levels` sudah ada.');
        }

        // Nama tabel ditulis literal supaya Larastan ikut membaca rename ini.
        $this->withShortLockWait(function (): void {
            Schema::rename('roles', 'job_levels');
        });
    }

    public function down(): void
    {
        // Setelah Shield terpasang, `roles` adalah tabel spatie. Menimpanya merusak hak akses,
        // jadi rollback spatie harus dijalankan lebih dulu.
        if (Schema::hasTable('roles')) {
            throw new RuntimeException(
                'Rollback dibatalkan: tabel `roles` sudah ada (kemungkinan milik spatie/laravel-permission). '
                .'Rollback migrasi spatie lebih dulu, baru kembalikan `job_levels` menjadi `roles`.'
            );
        }

        if (! Schema::hasTable('job_levels')) {
            throw new RuntimeException('Rollback dibatalkan: tabel `job_levels` tidak ditemukan.');
        }

        $this->withShortLockWait(function (): void {
            Schema::rename('job_levels', 'roles');
        });
    }

    /**
     * RENAME TABLE butuh metadata lock eksklusif. Tanpa batas waktu pendek, satu transaksi
     * panjang membuat rename menunggu dan semua query lain ke tabel itu ikut antre di belakangnya.
     */
    private function withShortLockWait(Closure $rename): void
    {
        $connection = DB::connection();

        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $rename();

            return;
        }

        $previous = (int) $connection->scalar('SELECT @@SESSION.lock_wait_timeout');
        $connection->statement('SET SESSION lock_wait_timeout = '.self::LOCK_WAIT_SECONDS);

        try {
            $rename();
        } finally {
            $connection->statement('SET SESSION lock_wait_timeout = '.$previous);
        }
    }
};
