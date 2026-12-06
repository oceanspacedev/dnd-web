<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class JobLevel extends Model
{
    use HasFactory;

    /**
     * Master Jabatan. Tabelnya dulu bernama `roles`; kolom `users.role_id`
     * dan relasi `User::role()` sengaja tetap memakai nama lama (kontrak API).
     */
    protected $table = 'job_levels';

    protected $guarded = [
        'id',
    ];

    protected $hidden = [
        'created_at',
        'updated_at',
    ];

    /** @return HasMany<User, $this> */
    public function user(): HasMany
    {
        return $this->hasMany(User::class, 'role_id');
    }

    protected function casts(): array
    {
        return [
            'requires_approval' => 'boolean',
            'level' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (JobLevel $role): void {
            if ($role->level !== null && (int) $role->level < 0) {
                throw ValidationException::withMessages([
                    'level' => 'Level grade tidak boleh kurang dari 0.',
                ]);
            }
        });
    }
}
