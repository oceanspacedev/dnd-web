<?php

namespace App\Console\Commands;

use App\Services\AccessRoleService;
use Illuminate\Console\Command;

class SyncAccessRolesCommand extends Command
{
    protected $signature = 'access:sync-roles
        {--dry-run : Hanya laporkan selisih tanpa mengubah data; exit 1 bila ada selisih}';

    protected $description = 'Samakan role spatie (super_admin, Admin Badan Usaha) dengan aturan akses lama (Jabatan ADMIN + data_access)';

    public function handle(AccessRoleService $roles): int
    {
        if (! $roles->tablesExist()) {
            $this->components->error('Tabel role spatie belum ada. Jalankan php artisan migrate lebih dulu.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $result = $roles->syncAll($dryRun);
        $differences = $result['differences'];

        $this->table(['Akun', 'Jumlah'], [
            ['Diperiksa (termasuk yang dihapus)', $result['users']],
            [AccessRoleService::SUPER_ADMIN, $result['super_admin']],
            [AccessRoleService::AREA_ADMIN, $result['area_admin']],
            ['Tanpa role proyeksi', $result['none']],
            [$dryRun ? 'Selisih' : 'Diperbaiki', count($differences)],
        ]);

        if ($differences !== []) {
            $this->table(
                ['ID', 'Username', 'Seharusnya', 'Terpasang'],
                array_map(static fn (array $row): array => [
                    $row['id'],
                    $row['username'],
                    $row['expected'] ?? '-',
                    $row['actual'] === [] ? '-' : implode(', ', $row['actual']),
                ], $differences),
            );
        }

        if (! $dryRun) {
            $this->components->info(count($differences).' akun disamakan.');

            return self::SUCCESS;
        }

        if ($differences === []) {
            $this->components->info('Paritas: 0 selisih.');

            return self::SUCCESS;
        }

        $this->components->error('Paritas: '.count($differences).' selisih. Jalankan tanpa --dry-run untuk menyamakan.');

        return self::FAILURE;
    }
}
