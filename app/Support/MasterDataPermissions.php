<?php

namespace App\Support;

use App\Filament\Resources\ApprovalRules\ApprovalRuleResource;
use App\Filament\Resources\Areas\AreaResource;
use App\Filament\Resources\AttendanceComponents\AttendanceComponentResource;
use App\Filament\Resources\Divisis\DivisiResource;
use App\Filament\Resources\JobLevels\JobLevelResource;
use App\Filament\Resources\KpiCategories\KpiCategoryResource;
use App\Filament\Resources\KpiDescriptions\KpiDescriptionResource;
use App\Filament\Resources\Positions\PositionResource;
use App\Filament\Resources\ScoringRules\ScoringRuleResource;

/**
 * Permission Shield untuk master data: `Create:X`, `Update:X`, `Delete:X` per resource di bawah.
 *
 * Jangkauan data ("data mana") tetap diputuskan policy lewat DataAccessService; permission ini hanya syarat
 * tambahan untuk menulis ("boleh apa"). Melihat tidak diatur permission. Diperiksa policy lewat
 * App\Models\User::holdsMasterDataPermission().
 */
final class MasterDataPermissions
{
    /** Ability policy yang ditawarkan di halaman Peran (config/filament-shield.php resources.manage). */
    public const ABILITIES = ['create', 'update', 'delete'];

    /**
     * Resource master data => nama model (subjek permission).
     */
    private const RESOURCES = [
        ApprovalRuleResource::class => 'ApprovalRule',
        AreaResource::class => 'Area',
        AttendanceComponentResource::class => 'AttendanceComponent',
        DivisiResource::class => 'Divisi',
        JobLevelResource::class => 'JobLevel',
        KpiCategoryResource::class => 'KpiCategory',
        KpiDescriptionResource::class => 'KpiDescription',
        PositionResource::class => 'Position',
        ScoringRuleResource::class => 'ScoringRule',
    ];

    /**
     * Isi `resources.manage` di config/filament-shield.php.
     *
     * @return array<class-string, list<string>>
     */
    public static function shieldResources(): array
    {
        return array_fill_keys(array_keys(self::RESOURCES), self::ABILITIES);
    }

    /**
     * Semua key, mis. `Create:Area`. Sama dengan yang dibuat Shield dari `resources.manage`
     * (dijaga ShieldPermissionCatalogTest).
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        $keys = [];

        foreach (self::RESOURCES as $subject) {
            foreach (self::ABILITIES as $ability) {
                $keys[] = ucfirst($ability).':'.$subject;
            }
        }

        return $keys;
    }
}
