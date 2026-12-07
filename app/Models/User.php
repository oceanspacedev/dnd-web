<?php

namespace App\Models;

use App\Services\DataAccessService;
use App\Support\MasterDataPermissions;
use App\Support\WhatsAppNumber;
use Database\Factories\UserFactory;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Traits\HasRoles;
use Throwable;

class User extends Authenticatable implements FilamentUser, HasName
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    // Role spatie: `roles()` (jamak). `role()` (tunggal) tetap Jabatan. Tanpa HasPanelShield: semua karyawan
    // boleh masuk panel. Role-nya proyeksi dari DataAccessService, lihat App\Services\AccessRoleService.
    use HasRoles;
    use Notifiable, SoftDeletes;

    public const ROLE_ADMIN = 'ADMIN';

    /** Admin melihat seluruh badan usaha. */
    public const DATA_ACCESS_ALL = 'all';

    /** Admin hanya melihat badan usaha di relasi dataAccessAreas. */
    public const DATA_ACCESS_SELECTED = 'selected';

    /** Permission Shield untuk aksi "Masuk sebagai" (sama di keempat aplikasi). */
    public const IMPERSONATE_PERMISSION = 'Impersonate:User';

    /** data_access diisi eksplisit sejak penyimpanan terakhir (fill, update, forceFill, atau assignment). */
    private bool $dataAccessAssigned = false;

    /** Setelah simpan, beri akses badan usaha milik karyawan ini (promosi ADMIN tanpa pilihan akses). */
    private bool $grantOwnAreaAfterSave = false;

    protected static function booted(): void
    {
        // Fail closed: karyawan lama yang dipromosikan menjadi ADMIN tanpa memilih akses data tidak
        // boleh diam-diam menjadi super admin (default kolom 'all'). Batasi ke badan usahanya sendiri.
        // User yang langsung dibuat sebagai ADMIN (factory, seeder) tidak tersentuh.
        static::saving(function (User $user): void {
            if (! $user->exists || $user->dataAccessAssigned || ! $user->isBeingPromotedToAdmin()) {
                return;
            }

            $user->data_access = self::DATA_ACCESS_SELECTED;
            $user->grantOwnAreaAfterSave = true;
        });

        static::saved(function (User $user): void {
            $user->dataAccessAssigned = false;

            if ($user->grantOwnAreaAfterSave) {
                $user->grantOwnAreaAfterSave = false;
                $user->grantOwnAreaAccess();
            }
        });

        static::updated(function (User $user): void {
            if (! $user->wasChanged('no_hp') || ! Schema::hasTable('whatsapp_otps')) {
                return;
            }

            WhatsappOtp::query()
                ->where('user_id', $user->getKey())
                ->whereNull('verified_at')
                ->update(['expires_at' => now()]);
        });

        static::updated(function (User $user): void {
            if (! $user->wasChanged('email') || ! Schema::hasTable('email_otps')) {
                return;
            }

            EmailOtp::query()
                ->where('user_id', $user->getKey())
                ->whereNull('verified_at')
                ->update(['expires_at' => now()]);
        });
    }

    /** @return Attribute<never, mixed> */
    protected function noHp(): Attribute
    {
        return Attribute::make(
            set: function (mixed $value): ?string {
                if ($value === null || (is_string($value) && trim($value) === '')) {
                    return null;
                }

                if (is_bool($value) || (! is_scalar($value) && ! $value instanceof \Stringable)) {
                    throw new InvalidArgumentException('No. HP tidak valid.');
                }

                $number = WhatsAppNumber::toLocal((string) $value);

                if (! $number) {
                    throw new InvalidArgumentException('No. HP harus berupa nomor WhatsApp Indonesia yang valid.');
                }

                return $number;
            },
        );
    }

    /**
     * Hanya menandai bahwa data_access diisi eksplisit pada penyimpanan ini; nilainya tidak diubah.
     *
     * @return Attribute<never, mixed>
     */
    protected function dataAccess(): Attribute
    {
        return Attribute::make(
            set: function (mixed $value): mixed {
                $this->dataAccessAssigned = true;

                return $value;
            },
        );
    }

    public static function isAdminRoleId(mixed $roleId): bool
    {
        if (blank($roleId) || ! is_scalar($roleId)) {
            return false;
        }

        return JobLevel::query()->whereKey($roleId)->value('name') === self::ROLE_ADMIN;
    }

    /**
     * Role berubah dari non-ADMIN menjadi ADMIN pada penyimpanan ini.
     */
    protected function isBeingPromotedToAdmin(): bool
    {
        return $this->isDirty('role_id')
            && self::isAdminRoleId($this->getAttribute('role_id'))
            && ! self::isAdminRoleId($this->getOriginal('role_id'));
    }

    /**
     * Akses data badan usaha milik karyawan ini (users.area_id) bila belum ada badan usaha yang dipilih.
     */
    public function grantOwnAreaAccess(): void
    {
        if (filled($this->area_id) && ! $this->dataAccessAreas()->exists()) {
            $this->dataAccessAreas()->attach((int) $this->area_id);
        }

        $this->unsetRelation('dataAccessAreas');
        DataAccessService::clearMemo();
    }

    /**
     * Ringkasan daftar badan usaha tersimpan untuk catatan import ADMIN Badan Usaha Tertentu,
     * mis. "ULS" atau "GMD; daftar area lama dipertahankan" bila bukan Area sendiri.
     */
    public function restrictedAccessSummary(): string
    {
        $areas = $this->dataAccessAreas()
            ->orderBy('areas.name')
            ->get(['areas.id', 'areas.name']);

        if ($areas->isEmpty()) {
            return 'belum ada area';
        }

        $names = $areas->pluck('name')->implode(', ');
        $isOwnAreaOnly = $areas->count() === 1 && (int) $areas->first()->getKey() === (int) $this->area_id;

        return $isOwnAreaOnly ? $names : "{$names}; daftar area lama dipertahankan";
    }

    public function getFilamentName(): string
    {
        return "{$this->nama_lengkap}";
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    /**
     * Nama role spatie yang memegang semua permission (lihat `php artisan permissions:sync-super-role`).
     */
    public static function superAdminRoleName(): string
    {
        return (string) config('filament-shield.super_admin.name');
    }

    /**
     * Permission Shield lewat role spatie (atau langsung), di kedua nilai config('access.driver'): role
     * `super_admin` diproyeksikan ke akun di kedua mode. Tidak ada Gate::before, jadi hanya baris permission
     * yang menentukan. False bila permission-nya belum dibuat atau tabel spatie belum ada (jeda deploy).
     */
    public function holdsPermission(string $permission): bool
    {
        try {
            return $this->checkPermissionTo($permission);
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * Permission master data (`Create:X`, `Update:X`, `Delete:X`; daftar di App\Support\MasterDataPermissions),
     * dipanggil policy setelah aturan jangkauan data lolos. Berbeda dari holdsPermission(): di masa transisi
     * deploy (antara `git pull` dan `migrate`) syarat ini belum berlaku, supaya admin tidak kehilangan hak tulis
     * master data di jeda itu. Masa transisi hanya dua keadaan yang dipastikan secara eksplisit:
     *
     * - baris permission-nya belum dibuat (PermissionDoesNotExist), atau
     * - tabel permission spatie belum ada (dicek ke skema, bukan disimpulkan dari query yang gagal).
     *
     * Kegagalan lain saat membaca permission (koneksi, kunci, tabel rusak) berarti tidak bisa dipastikan, jadi
     * ditolak. Begitu barisnya ada, hanya pemegangnya yang lolos. Kelonggaran ini hanya untuk key master data;
     * key lain dijawab holdsPermission().
     */
    public function holdsMasterDataPermission(string $permission): bool
    {
        if (! in_array($permission, MasterDataPermissions::keys(), true)) {
            return $this->holdsPermission($permission);
        }

        // Hanya keberadaan barisnya yang menentukan kelonggaran; pemegangnya tetap dijawab holdsPermission().
        try {
            $this->filterPermission($permission);
        } catch (PermissionDoesNotExist) {
            return true;
        } catch (QueryException) {
            return self::permissionTableIsMissing();
        }

        return $this->holdsPermission($permission);
    }

    /**
     * Tabel permission spatie belum dibuat (migrasi belum jalan). False bila skemanya sendiri tidak bisa dibaca.
     */
    private static function permissionTableIsMissing(): bool
    {
        try {
            return ! Schema::hasTable((string) config('permission.table_names.permissions', 'permissions'));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Masuk sebagai akun lain (Filament Impersonate): admin dengan akses seluruh badan usaha yang memegang
     * permission `Impersonate:User`.
     */
    public function canImpersonate(): bool
    {
        return DataAccessService::hasGlobalAccess($this) && $this->holdsPermission(self::IMPERSONATE_PERMISSION);
    }

    /**
     * Boleh dimasuki oleh akun yang sedang login: bukan akun ADMIN (termasuk admin area), bisa masuk panel,
     * jangkauan datanya berada di dalam jangkauan akun yang sedang login, dan semua permission-nya juga dipegang
     * akun yang sedang login. Tabel Karyawan memanggilnya per baris.
     */
    public function canBeImpersonated(): bool
    {
        return once(function (): bool {
            $impersonator = Filament::auth()->user();

            if (! $impersonator instanceof self || DataAccessService::isAdmin($this)) {
                return false;
            }

            return $this->canAccessPanel(Filament::getCurrentOrDefaultPanel())
                && DataAccessService::coversReachOf($impersonator, $this)
                && $this->hasNoPermissionBeyond($impersonator);
        });
    }

    /**
     * Semua permission akun ini (langsung maupun lewat role spatie) juga dipegang $impersonator. Tidak ada
     * Gate::before di dnd: permission role `super_admin` bisa dicabut di halaman Peran, jadi super admin pun
     * dibandingkan baris per baris. Bila permission tidak bisa dibaca, jawabannya tidak.
     */
    private function hasNoPermissionBeyond(self $impersonator): bool
    {
        try {
            return $this->getAllPermissions()
                ->pluck('name')
                ->diff($impersonator->getAllPermissions()->pluck('name'))
                ->isEmpty();
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var string[]
     */
    protected $guarded = [
        'id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'remember_token',
        'created_at',
        'updated_at',
    ];

    /** @param Builder<User> $query */
    #[Scope]
    protected function filter(Builder $query): void
    {
        if (request('search')) {
            $query->where('nama_lengkap', 'like', '%'.request('search').'%');
        }
    }

    /** @return BelongsTo<User, $this> */
    public function approval(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approval_id');
    }

    /** @return BelongsTo<Area, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /** @return BelongsTo<JobLevel, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(JobLevel::class, 'role_id');
    }

    /**
     * Badan usaha yang boleh diakses admin dengan akses data 'selected'.
     *
     * @return BelongsToMany<Area, $this>
     */
    public function dataAccessAreas(): BelongsToMany
    {
        return $this->belongsToMany(Area::class, 'user_area_access')->withTimestamps();
    }

    /**
     * Akun ADMIN (super admin atau admin badan usaha), mengikuti config('access.driver').
     */
    public function isAdmin(): bool
    {
        return DataAccessService::isAdmin($this);
    }

    /**
     * Jabatan akun ini bernama ADMIN (aturan lama; sumber proyeksi role spatie). Untuk hak akses pakai isAdmin().
     */
    public function hasAdminJobLevel(): bool
    {
        return $this->role?->name === self::ROLE_ADMIN;
    }

    /** @return BelongsTo<Divisi, $this> */
    public function divisi(): BelongsTo
    {
        return $this->belongsTo(Divisi::class);
    }

    /** @return HasMany<Daily, $this> */
    public function daily(): HasMany
    {
        return $this->hasMany(Daily::class);
    }

    /** @return HasMany<Weekly, $this> */
    public function weekly(): HasMany
    {
        return $this->hasMany(Weekly::class);
    }

    /** @return HasMany<Monthly, $this> */
    public function monthly(): HasMany
    {
        return $this->hasMany(Monthly::class);
    }

    /** @return HasMany<Request, $this> */
    public function request(): HasMany
    {
        return $this->hasMany(Request::class);
    }

    /** @return HasMany<Cutpoint, $this> */
    public function cutpoint(): HasMany
    {
        return $this->hasMany(Cutpoint::class);
    }

    /** @return HasMany<Overopen, $this> */
    public function overopen(): HasMany
    {
        return $this->hasMany(Overopen::class);
    }

    /** @return BelongsTo<Position, $this> */
    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    /** @return HasMany<WorkJournal, $this> */
    public function workJournals(): HasMany
    {
        return $this->hasMany(WorkJournal::class);
    }

    /** @return HasOne<Attendance, $this> */
    public function attendance(): HasOne
    {
        return $this->hasOne(Attendance::class);
    }

    /** @return HasOne<EmployeeReview, $this> */
    public function employeeReview(): HasOne
    {
        return $this->hasOne(EmployeeReview::class);
    }

    /** @return HasMany<Kpi, $this> */
    public function kpi(): HasMany
    {
        return $this->hasMany(Kpi::class);
    }

    protected function casts(): array
    {
        return [
            'd' => 'boolean',
            'dr' => 'boolean',
            'mn' => 'boolean',
            'mr' => 'boolean',
            'password' => 'hashed',
            'wn' => 'boolean',
            'wr' => 'boolean',
        ];
    }
}
