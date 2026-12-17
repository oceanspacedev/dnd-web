<?php

namespace App\Filament\Pages;

use App\Filament\Resources\EmployeeReviews\EmployeeReviewResource;
use App\Filament\Resources\Kpis\KpiResource;
use Filament\Pages\Page;

class KpiSupervisorGuide extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    protected static ?string $navigationLabel = 'Panduan KPI Manajerial';

    protected static string|\UnitEnum|null $navigationGroup = 'Panduan';

    protected static ?int $navigationSort = 80;

    protected static ?string $slug = 'panduan-kpi-atasan';

    protected static ?string $title = 'Panduan KPI Manajerial';

    protected string $view = 'filament.pages.kpi-supervisor-guide';

    /**
     * Atasan yang berhak menyusun KPI atau menilai tim, serta Admin.
     */
    public static function canAccess(): bool
    {
        if (! auth()->check()) {
            return false;
        }

        return KpiResource::canCreate()
            || EmployeeReviewResource::canViewAny()
            || EmployeeReviewResource::canCreate();
    }

    public function canCreateKpi(): bool
    {
        return KpiResource::canCreate();
    }

    public function canViewKpiList(): bool
    {
        return KpiResource::canViewAny();
    }

    public function canCreateReview(): bool
    {
        return EmployeeReviewResource::canCreate();
    }

    public function canViewReviewList(): bool
    {
        return EmployeeReviewResource::canViewAny();
    }

    public function getKpiListUrl(): string
    {
        return KpiResource::getUrl('index');
    }

    public function getKpiCreateUrl(): string
    {
        return KpiResource::getUrl('create');
    }

    public function getReviewListUrl(): string
    {
        return EmployeeReviewResource::getUrl('index');
    }

    public function getReviewCreateUrl(): string
    {
        return EmployeeReviewResource::getUrl('create');
    }
}
