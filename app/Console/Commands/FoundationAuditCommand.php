<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Policies\AttendancePolicy;
use App\Policies\CutpointPolicy;
use App\Services\AccessRoleService;
use App\Support\ObservabilityAccess;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class FoundationAuditCommand extends Command
{
    protected $signature = 'foundation:audit';

    protected $description = 'Cek data fondasi sebelum rilis (hanya membaca): config, peran, permission, dan data Jabatan/akses';

    /** Akun yang dulu disebut langsung di kode (lihat migrasi 2026_12_06_130000). */
    private const ATTENDANCE_USERNAME = 'darkini';

    private const CUTPOINT_USER_ID = 3;

    /** Ada pemeriksaan wajib yang tidak bisa dijalankan. */
    private bool $requiredCheckFailed = false;

    /**
     * Hanya membaca: query builder dan config, tanpa cache spatie, tanpa menulis apa pun. Data pribadi yang
     * dicetak hanya id dan username.
     *
     * Bisa dijalankan sebelum maupun sesudah migrasi fondasi: master Jabatan dibaca dari `job_levels`, atau dari
     * `roles` lama selama rename belum jalan (lihat jobLevelTable()). Pemeriksaan tambahan yang tidak bisa jalan
     * (tabel spatie belum ada, bukan MySQL) mencetak `dilewati: <alasan>`. Pemeriksaan wajib (data Jabatan dan
     * akun akses khusus, yang diminta runbook sebelum rename) mencetak `GAGAL: <alasan>` dan perintah exit 1.
     */
    public function handle(AccessRoleService $accessRoles): int
    {
        $this->requiredCheckFailed = false;

        $this->block('APP_ENV', fn () => $this->line((string) config('app.env')));

        $this->block('Cache, antrean, dan prefix (nilai config)', fn () => $this->table(['Config', 'Nilai'], [
            ['cache.default', $this->show(config('cache.default'))],
            ['cache.prefix', $this->show(config('cache.prefix'))],
            ['queue.default', $this->show(config('queue.default'))],
            ['database.redis.options.prefix', $this->show(config('database.redis.options.prefix'))],
            ['database.redis.default.database', $this->show(config('database.redis.default.database'))],
            ['database.redis.cache.database', $this->show(config('database.redis.cache.database'))],
            ['horizon.prefix', $this->show(config('horizon.prefix'))],
            ['permission.cache.key', $this->show(config('permission.cache.key'))],
        ]));

        $this->block('ACCESS_DRIVER', fn () => $this->line(sprintf(
            '%s (berlaku: %s)',
            $this->show(config('access.driver')),
            config('access.driver') === 'spatie' ? 'spatie' : 'legacy',
        )));

        $this->block('Peran super admin', function (): void {
            $role = $this->roles()->where('name', User::superAdminRoleName())->first(['id', 'name']);

            if ($role === null) {
                $this->line(User::superAdminRoleName().': peran belum ada.');

                return;
            }

            $holders = DB::table($this->permissionTable('model_has_roles'))
                ->where($this->column('role_pivot_key', 'role_id'), $role->id)
                ->where('model_type', (new User)->getMorphClass())
                ->count();

            $this->line("{$role->name}: {$holders} akun (termasuk yang dihapus).");
        });

        $this->block('Peran selain super admin yang memegang permission *:Role', function (): void {
            $rows = $this->rolePermissions()
                ->where('roles.name', '!=', User::superAdminRoleName())
                ->where('permissions.name', 'like', '%:Role')
                ->orderBy('roles.name')
                ->orderBy('permissions.name')
                ->get(['roles.name as role', 'permissions.name as permission'])
                ->map(static fn (object $row): array => [$row->role, $row->permission])
                ->all();

            $this->tableOrNone(['Peran', 'Permission'], $rows);
        });

        $this->block('Pemegang permission keamanan', function (): void {
            $rows = [];

            foreach ([...array_keys(ObservabilityAccess::shieldPermissions()), User::IMPERSONATE_PERMISSION] as $permission) {
                $rows[] = [$permission, $this->roleHolders($permission), $this->directHolders($permission)];
            }

            $this->table(['Permission', 'Peran', 'Akun langsung (id:username)'], $rows);
        });

        $this->block('Permission usang', fn () => $this->line(
            count(PruneStalePermissionsCommand::stale()).' permission usang (rinciannya: php artisan permissions:prune-stale).',
        ));

        $this->requiredBlock('Jabatan', function (): void {
            $levels = DB::table($this->jobLevelTable())->orderBy('id')->get();
            $users = DB::table('users')->selectRaw('role_id, count(*) as total')->groupBy('role_id')->pluck('total', 'role_id');

            $this->table(['ID', 'Nama', 'Level', 'Akun (termasuk yang dihapus)'], $levels->map(static fn (object $level): array => [
                $level->id,
                '['.$level->name.']',
                $level->level ?? '-',
                (int) ($users[$level->id] ?? 0),
            ])->all());
        });

        $this->requiredBlock('Nama Jabatan kembar (beda kapital) atau berspasi di awal/akhir', function (): void {
            $levels = DB::table($this->jobLevelTable())->orderBy('id')->get(['id', 'name']);
            $groups = $levels->groupBy(static fn (object $level): string => mb_strtolower(trim((string) $level->name)));
            $rows = [];

            foreach ($levels as $level) {
                $name = (string) $level->name;
                $twins = $groups[mb_strtolower(trim($name))]->where('id', '!=', $level->id)->pluck('id')->all();
                $notes = array_filter([
                    $name !== trim($name) ? 'berspasi di awal/akhir' : null,
                    $twins !== [] ? 'kembar dengan id '.implode(', ', $twins) : null,
                    $name !== User::ROLE_ADMIN && mb_strtolower(trim($name)) === mb_strtolower(User::ROLE_ADMIN)
                        ? 'bukan ADMIN persis: tidak dianggap admin' : null,
                ]);

                if ($notes !== []) {
                    $rows[] = [$level->id, '['.$name.']', implode('; ', $notes)];
                }
            }

            $this->tableOrNone(['ID', 'Nama', 'Catatan'], $rows);
        });

        $this->requiredBlock('Akun Jabatan ADMIN per data_access', function (): void {
            $rows = DB::table('users')
                ->whereIn('role_id', $this->adminJobLevelIds())
                ->selectRaw('data_access, sum(case when deleted_at is null then 1 else 0 end) as aktif, sum(case when deleted_at is null then 0 else 1 end) as dihapus')
                ->groupBy('data_access')
                ->orderBy('data_access')
                ->get()
                ->map(static fn (object $row): array => [
                    $row->data_access === null ? 'NULL' : '['.$row->data_access.']',
                    (int) $row->aktif,
                    (int) $row->dihapus,
                    match (true) {
                        $row->data_access === User::DATA_ACCESS_SELECTED => AccessRoleService::AREA_ADMIN,
                        $row->data_access === User::DATA_ACCESS_ALL => AccessRoleService::SUPER_ADMIN,
                        default => AccessRoleService::SUPER_ADMIN.' (nilai tak biasa: dianggap seluruh badan usaha)',
                    },
                ])
                ->all();

            $this->tableOrNone(['data_access', 'Aktif', 'Dihapus', 'Diperlakukan sebagai'], $rows);
        });

        $this->requiredBlock('users.role_id yatim (Jabatan tidak ada)', function (): void {
            $orphans = DB::table('users')
                ->whereNotNull('role_id')
                ->whereNotIn('role_id', DB::table($this->jobLevelTable())->select('id'))
                ->orderBy('id');

            $this->line((clone $orphans)->count().' akun; tanpa Jabatan (role_id NULL): '
                .DB::table('users')->whereNull('role_id')->count().' akun.');

            $rows = $orphans->limit(50)->get(['id', 'username', 'role_id', 'deleted_at'])
                ->map(static fn (object $row): array => [$row->id, $row->username, $row->role_id, $row->deleted_at === null ? 'aktif' : 'dihapus'])
                ->all();

            if ($rows !== []) {
                $this->table(['ID', 'Username', 'role_id', 'Status'], $rows);
            }
        });

        $this->block('approval_rules yang menunjuk Jabatan ADMIN', function (): void {
            if (! Schema::hasTable('approval_rules') || ! Schema::hasColumn('approval_rules', 'role_id')) {
                throw new RuntimeException('tabel approval_rules atau kolom role_id tidak ada');
            }

            $rows = DB::table('approval_rules')
                ->whereIn('role_id', $this->adminJobLevelIds())
                ->orderBy('id')
                ->get(['id', 'name', 'is_active'])
                ->map(static fn (object $row): array => [$row->id, $row->name, $row->is_active ? 'aktif' : 'nonaktif'])
                ->all();

            $this->tableOrNone(['ID', 'Nama aturan', 'Status'], $rows);
        });

        $this->requiredBlock('Akun akses khusus (username darkini, user id 3)', function (): void {
            // Identitas akun tidak bergantung pada tabel spatie: sebelum migrasi pun dua akun ini harus terlihat.
            $grantsReadable = Schema::hasTable($this->permissionTable('permissions'))
                && Schema::hasTable($this->permissionTable('model_has_permissions'));

            // Username dibandingkan di PHP, sama dengan migrasinya: collation `_ci` MySQL menyamakan 'darkini '
            // dan 'darkíni' dengan 'darkini', jadi SQL hanya mengambil kandidat.
            $rows = DB::table('users')
                ->leftJoin($this->jobLevelTable().' as job_level', 'job_level.id', '=', 'users.role_id')
                ->where(fn (Builder $query) => $query
                    ->whereRaw('LOWER(users.username) LIKE ?', [self::ATTENDANCE_USERNAME.'%'])
                    ->orWhere('users.id', self::CUTPOINT_USER_ID))
                ->orderBy('users.id')
                ->get(['users.id', 'users.username', 'users.deleted_at', 'job_level.name as job_level'])
                ->filter(static fn (object $row): bool => (int) $row->id === self::CUTPOINT_USER_ID
                    || strtolower((string) $row->username) === self::ATTENDANCE_USERNAME)
                ->map(fn (object $row): array => [
                    $row->id,
                    $row->username,
                    $row->job_level ?? '-',
                    $row->deleted_at === null ? 'aktif' : 'dihapus',
                    $grantsReadable
                        ? (implode(', ', array_filter([
                            $this->holdsDirectly((int) $row->id, AttendancePolicy::MANAGE_ALL_PERMISSION),
                            $this->holdsDirectly((int) $row->id, CutpointPolicy::MANAGE_TEAM_PERMISSION),
                        ])) ?: '-')
                        : 'tabel permission belum ada',
                ])
                ->values()
                ->all();

            $this->tableOrNone(['ID', 'Username', 'Jabatan', 'Status', 'Permission khusus (langsung)'], $rows);
        });

        $this->block('Paritas proyeksi peran (sama dengan access:sync-roles --dry-run)', function () use ($accessRoles): void {
            if (! $accessRoles->tablesExist()) {
                throw new RuntimeException('tabel role spatie belum ada');
            }

            $result = $accessRoles->syncAll(dryRun: true);

            $this->table(['Akun', 'Jumlah'], [
                ['Diperiksa (termasuk yang dihapus)', $result['users']],
                [AccessRoleService::SUPER_ADMIN, $result['super_admin']],
                [AccessRoleService::AREA_ADMIN, $result['area_admin']],
                ['Tanpa role proyeksi', $result['none']],
                ['Selisih', count($result['differences'])],
            ]);

            if ($result['differences'] !== []) {
                $this->table(['ID', 'Username', 'Seharusnya', 'Terpasang'], array_map(static fn (array $row): array => [
                    $row['id'],
                    $row['username'],
                    $row['expected'] ?? '-',
                    $row['actual'] === [] ? '-' : implode(', ', $row['actual']),
                ], $result['differences']));
            }

            $this->line('Paritas: '.count($result['differences']).' selisih.');
        });

        $this->block('Database', function (): void {
            $connection = DB::connection();

            $this->line('Driver: '.$connection->getDriverName().'; versi server: '.$connection->getServerVersion());
        });

        $this->block('Collation job_levels.name', function (): void {
            $this->requireMySql();

            $column = DB::table('information_schema.COLUMNS')
                ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
                ->where('TABLE_NAME', $this->jobLevelTable())
                ->where('COLUMN_NAME', 'name')
                ->first(['COLLATION_NAME as collation', 'CHARACTER_SET_NAME as charset']);

            $this->line($column === null ? 'kolom tidak ditemukan' : "{$column->collation} (charset {$column->charset})");
        });

        $this->block('FK, view, trigger, dan routine yang merujuk roles / job_levels', function (): void {
            $this->requireMySql();

            $schema = DB::connection()->getDatabaseName();
            $rows = [];

            foreach (DB::table('information_schema.KEY_COLUMN_USAGE')
                ->where('TABLE_SCHEMA', $schema)
                ->whereIn('REFERENCED_TABLE_NAME', ['roles', 'job_levels'])
                ->orderBy('TABLE_NAME')
                ->get(['TABLE_NAME as t', 'COLUMN_NAME as c', 'CONSTRAINT_NAME as n', 'REFERENCED_TABLE_NAME as r']) as $row) {
                $rows[] = ['FK', "{$row->t}.{$row->c}", "{$row->n} -> {$row->r}"];
            }

            $mentions = static fn (Builder $query, string $column): Builder => $query->where(
                static fn (Builder $inner) => $inner->where($column, 'like', '%roles%')->orWhere($column, 'like', '%job_levels%'),
            );

            foreach ($mentions(DB::table('information_schema.VIEWS')->where('TABLE_SCHEMA', $schema), 'VIEW_DEFINITION')
                ->get(['TABLE_NAME as n']) as $row) {
                $rows[] = ['View', $row->n, 'definisinya menyebut roles/job_levels'];
            }

            foreach (DB::table('information_schema.TRIGGERS')
                ->where('TRIGGER_SCHEMA', $schema)
                ->where(static fn (Builder $query) => $query
                    ->whereIn('EVENT_OBJECT_TABLE', ['roles', 'job_levels'])
                    ->orWhere('ACTION_STATEMENT', 'like', '%roles%')
                    ->orWhere('ACTION_STATEMENT', 'like', '%job_levels%'))
                ->get(['TRIGGER_NAME as n', 'EVENT_OBJECT_TABLE as t']) as $row) {
                $rows[] = ['Trigger', $row->n, "pada tabel {$row->t}"];
            }

            foreach ($mentions(DB::table('information_schema.ROUTINES')->where('ROUTINE_SCHEMA', $schema), 'ROUTINE_DEFINITION')
                ->get(['ROUTINE_NAME as n', 'ROUTINE_TYPE as t']) as $row) {
                $rows[] = ['Routine', $row->n, (string) $row->t];
            }

            $this->tableOrNone(['Jenis', 'Nama', 'Keterangan'], $rows);
        });

        $this->block('Dicek manual di server', function (): void {
            $this->line('- Runtime: Nginx + PHP-FPM; periksa service PHP-FPM di server.');
            $this->line('- Redis/cache dipakai bersama staging dan production atau tidak: bandingkan prefix dan nomor database di atas pada kedua server.');
            $this->line('- Cron (schedule:run), supervisor Horizon, dan log server.');
        });

        if ($this->requiredCheckFailed) {
            $this->newLine();
            $this->error('Audit belum lengkap: ada pemeriksaan wajib yang gagal. Jangan lanjutkan migrasi sebelum diperbaiki.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  Closure(): mixed  $check
     */
    private function block(string $title, Closure $check): void
    {
        $this->newLine();
        $this->line("== {$title} ==");

        try {
            $check();
        } catch (Throwable $exception) {
            $this->line('dilewati: '.str($exception->getMessage())->squish()->limit(200));
        }
    }

    /**
     * Pemeriksaan yang harus jalan di skema lama maupun baru. Kegagalannya tidak boleh terlihat seperti lolos.
     *
     * @param  Closure(): mixed  $check
     */
    private function requiredBlock(string $title, Closure $check): void
    {
        $this->newLine();
        $this->line("== {$title} ==");

        try {
            $check();
        } catch (Throwable $exception) {
            $this->requiredCheckFailed = true;
            $this->error('GAGAL: '.str($exception->getMessage())->squish()->limit(200));
        }
    }

    /**
     * Tabel master Jabatan: `job_levels`, atau `roles` selama migrasi rename (2026_12_06_100000) belum jalan.
     * `roles` yang punya kolom guard_name adalah tabel spatie, bukan master Jabatan.
     */
    private function jobLevelTable(): string
    {
        if (Schema::hasTable('job_levels')) {
            return 'job_levels';
        }

        if (Schema::hasTable('roles') && ! Schema::hasColumn('roles', 'guard_name')) {
            return 'roles';
        }

        throw new RuntimeException('tabel master Jabatan tidak ditemukan (job_levels maupun roles lama)');
    }

    /**
     * @param  list<string>  $headers
     * @param  list<array<int, mixed>>  $rows
     */
    private function tableOrNone(array $headers, array $rows): void
    {
        if ($rows === []) {
            $this->line('Tidak ada.');

            return;
        }

        $this->table($headers, $rows);
    }

    private function show(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_scalar($value) => (string) $value,
            default => gettype($value),
        };
    }

    private function requireMySql(): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException("hanya untuk MySQL/MariaDB (driver sekarang: {$driver})");
        }
    }

    /**
     * Id Jabatan yang namanya persis ADMIN (dibandingkan di PHP: collation `_ci` menyamakan 'admin' dan 'ADMIN ').
     *
     * @return list<int|string>
     */
    private function adminJobLevelIds(): array
    {
        return DB::table($this->jobLevelTable())
            ->get(['id', 'name'])
            ->filter(static fn (object $level): bool => $level->name === User::ROLE_ADMIN)
            ->pluck('id')
            ->all();
    }

    private function roles(): Builder
    {
        return DB::table($this->permissionTable('roles'))->where('guard_name', AccessRoleService::GUARD);
    }

    private function rolePermissions(): Builder
    {
        $roles = $this->permissionTable('roles');
        $permissions = $this->permissionTable('permissions');
        $pivot = $this->permissionTable('role_has_permissions');

        return DB::table($pivot)
            ->join("{$roles} as roles", 'roles.id', '=', $pivot.'.'.$this->column('role_pivot_key', 'role_id'))
            ->join("{$permissions} as permissions", 'permissions.id', '=', $pivot.'.'.$this->column('permission_pivot_key', 'permission_id'))
            ->where('roles.guard_name', AccessRoleService::GUARD);
    }

    private function roleHolders(string $permission): string
    {
        return $this->rolePermissions()
            ->where('permissions.name', $permission)
            ->orderBy('roles.name')
            ->pluck('roles.name')
            ->implode(', ') ?: '-';
    }

    private function directHolders(string $permission): string
    {
        return $this->directGrants($permission)
            ->join('users', 'users.id', '=', 'grants.'.$this->column('model_morph_key', 'model_id'))
            ->orderBy('users.id')
            ->get(['users.id', 'users.username'])
            ->map(static fn (object $row): string => "{$row->id}:{$row->username}")
            ->implode(', ') ?: '-';
    }

    private function holdsDirectly(int $userId, string $permission): ?string
    {
        return $this->directGrants($permission)->where('grants.'.$this->column('model_morph_key', 'model_id'), $userId)->exists()
            ? $permission
            : null;
    }

    private function directGrants(string $permission): Builder
    {
        $permissions = $this->permissionTable('permissions');

        return DB::table($this->permissionTable('model_has_permissions').' as grants')
            ->join("{$permissions} as permissions", 'permissions.id', '=', 'grants.'.$this->column('permission_pivot_key', 'permission_id'))
            ->where('permissions.guard_name', AccessRoleService::GUARD)
            ->where('permissions.name', $permission)
            ->where('grants.model_type', (new User)->getMorphClass());
    }

    private function permissionTable(string $key): string
    {
        return (string) config("permission.table_names.{$key}", $key);
    }

    private function column(string $key, string $default): string
    {
        return config("permission.column_names.{$key}") ?: $default;
    }
}
