<?php

namespace App\Filament\Widgets;

use App\Models\Area;
use App\Models\Attendance;
use App\Models\Divisi;
use App\Models\User;
use App\Services\KpiScoringService;
use App\Services\LeaderboardScoreService;
use App\Services\PerformanceScoreCalculator;
use App\Services\ScoringRuleService;
use App\Support\Periode;
use App\Support\Scoring\ScoringRuleData;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Schema;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Livewire\Attributes\Locked;

class LeaderboardKPI extends Widget implements HasForms
{
    use InteractsWithForms;

    protected static bool $isDiscovered = false;

    protected string $view = 'filament.widgets.leaderboard-kpi';

    protected int|string|array $columnSpan = 'full';

    #[Locked]
    public $user_id;

    public $month;

    public $area;

    public $division;

    /** Pencarian nama karyawan; hanya menyaring tampilan, peringkat tetap dari leaderboard lengkap. */
    public $search;

    /** @var list<int>|null */
    protected ?array $selectableAreaIdsMemo = null;

    /**
     * Opsi filter Area dan Divisi (per area terpilih), dimemo per request: Filament mengevaluasi opsi select
     * lebih dari sekali per render. Properti protected tidak ikut state Livewire.
     *
     * @var EloquentCollection<int, Area>|null
     */
    protected ?EloquentCollection $areasMemo = null;

    /** @var array<string, EloquentCollection<int, Divisi>> */
    protected array $divisionsMemo = [];

    public function mount($user_id = null, $month = null): void
    {
        $this->user_id = $user_id;
        $this->month = $month ?? now()->format('Y-m');
        $this->area = '';
        $this->division = '';
        $this->search = '';
    }

    /**
     * Filter leaderboard (bulan, area, divisi, nama) sebagai Filament schema tanpa statePath: state langsung
     * ke properti Livewire month/area/division/search, jadi enforceFilterScope() dan updatedArea() tetap berjalan.
     * Select searchable + preload supaya daftar panjang bisa dicari; opsi divisi mengikuti area terpilih.
     */
    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('month')
                    ->id('leaderboard-month')
                    ->label('Bulan')
                    ->type('month')
                    ->maxValue(now()->format('Y-m'))
                    ->live(),
                Select::make('area')
                    ->id('leaderboard-area')
                    ->label('Area')
                    ->placeholder('Semua area')
                    ->options(fn (): array => $this->getAreas()->pluck('name', 'id')->all())
                    ->searchable()
                    ->preload()
                    ->live(),
                Select::make('division')
                    ->id('leaderboard-division')
                    ->label('Divisi')
                    ->placeholder('Semua divisi')
                    ->options(fn (): array => $this->getDivisions()->pluck('name', 'id')->all())
                    ->searchable()
                    ->preload()
                    ->live(),
                TextInput::make('search')
                    ->id('leaderboard-search')
                    ->label('Cari Nama')
                    ->placeholder('Ketik nama karyawan')
                    ->prefixIcon('heroicon-m-magnifying-glass')
                    ->type('search')
                    ->maxLength(100)
                    ->autocomplete(false)
                    ->live(debounce: 500),
            ])
            ->columns(['default' => 1, 'sm' => 2, 'lg' => 4]);
    }

    protected function getAreas()
    {
        if ($this->areasMemo !== null) {
            return $this->areasMemo;
        }

        $scope = $this->viewerScope();

        if ($scope === null) {
            return $this->areasMemo = Area::all();
        }

        // Admin per badan usaha hanya bisa memilih badan usaha yang diizinkan
        // ditambah badan usaha tempat tim/dirinya berada.
        return $this->areasMemo = Area::query()->whereIn('id', $this->selectableAreaIds($scope))->get();
    }

    /**
     * Area diganti: divisi terpilih yang tidak ada di daftar divisi Area baru dikosongkan, supaya tidak ada
     * filter divisi tersembunyi (dropdown tidak lagi menampilkannya, tetapi query dan export masih memakainya).
     */
    public function updatedArea(): void
    {
        $division = is_scalar($this->division) ? (string) $this->division : '';

        if ($division === '') {
            return;
        }

        if (! ctype_digit($division) || ! $this->getDivisions()->contains(fn (Divisi $divisi): bool => (int) $divisi->getKey() === (int) $division)) {
            $this->division = '';
        }
    }

    protected function getDivisions()
    {
        $scope = $this->viewerScope();

        if ($scope !== null) {
            // Area di luar cakupan dikosongkan dulu, baru dipakai sebagai kunci memo.
            $this->enforceFilterScope();
        }

        $area = is_scalar($this->area) ? (string) $this->area : '';

        return $this->divisionsMemo[$area] ??= $this->loadDivisions($scope, $area);
    }

    /**
     * @param  array{area_ids: list<int>, user_ids: list<int>}|null  $scope
     * @return EloquentCollection<int, Divisi>
     */
    protected function loadDivisions(?array $scope, string $area): EloquentCollection
    {
        if ($scope !== null) {
            return $this->scopedDivisionsQuery($scope)->get();
        }

        if ($area !== '' && ctype_digit($area)) {
            // Divisi yang dipakai karyawan di badan usaha terpilih (users.area_id, bukan divisis.area_id).
            return Divisi::query()
                ->whereIn('id', User::query()
                    ->select('divisi_id')
                    ->whereNotNull('divisi_id')
                    ->where('area_id', (int) $area))
                ->get();
        }

        return Divisi::all();
    }

    /**
     * Cakupan leaderboard viewer: null = seluruh badan usaha (super admin & non-admin);
     * selain itu admin per badan usaha (area_ids) + tim approval line dan dirinya (user_ids).
     *
     * @return array{area_ids: list<int>, user_ids: list<int>}|null
     */
    protected function viewerScope(): ?array
    {
        $viewer = auth()->user();

        return LeaderboardScoreService::viewerScope($viewer instanceof User ? $viewer : null);
    }

    /**
     * @param  array{area_ids: list<int>, user_ids: list<int>}  $scope
     * @return list<int>
     */
    protected function selectableAreaIds(array $scope): array
    {
        // Memo per request (properti protected tidak ikut state Livewire).
        return $this->selectableAreaIdsMemo ??= LeaderboardScoreService::selectableAreaIds($scope);
    }

    /**
     * Divisi yang berisi karyawan terlihat di badan usaha terpilih (atau semua badan usaha yang diizinkan),
     * termasuk divisi tim/dirinya. Pakai users.area_id, bukan divisis.area_id, karena keduanya bisa berbeda.
     *
     * @param  array{area_ids: list<int>, user_ids: list<int>}  $scope
     * @return Builder<Divisi>
     */
    protected function scopedDivisionsQuery(array $scope): Builder
    {
        $selectedAreaId = filled($this->area) ? (int) $this->area : null;
        $areaIds = $selectedAreaId !== null
            ? array_values(array_intersect([$selectedAreaId], $scope['area_ids']))
            : $scope['area_ids'];

        $members = User::query()
            ->select('divisi_id')
            ->whereNotNull('divisi_id')
            ->where(function (Builder $visible) use ($areaIds, $scope, $selectedAreaId): void {
                $visible->whereIn('area_id', $areaIds)
                    ->orWhere(function (Builder $team) use ($scope, $selectedAreaId): void {
                        $team->whereIn('id', $scope['user_ids'])
                            ->when($selectedAreaId !== null, fn (Builder $query) => $query->where('area_id', $selectedAreaId));
                    });
            });

        return Divisi::query()->whereIn('id', $members);
    }

    /**
     * $area dan $division adalah prop publik Livewire yang bisa diubah klien:
     * validasi ulang terhadap cakupan admin per badan usaha, nilai di luar cakupan dikosongkan.
     */
    protected function enforceFilterScope(): void
    {
        // Nilai bukan skalar (mis. array dari payload yang diubah) dikosongkan untuk semua viewer.
        if ($this->area !== null && ! is_scalar($this->area)) {
            $this->area = '';
        }

        if ($this->division !== null && ! is_scalar($this->division)) {
            $this->division = '';
        }

        $scope = $this->viewerScope();

        if ($scope === null) {
            return;
        }

        $area = (string) ($this->area ?? '');

        if ($area !== '' && (! ctype_digit($area) || ! in_array((int) $area, $this->selectableAreaIds($scope), true))) {
            $this->area = '';
        }

        $division = (string) ($this->division ?? '');

        if ($division !== '' && (! ctype_digit($division) || ! $this->scopedDivisionsQuery($scope)->whereKey((int) $division)->exists())) {
            $this->division = '';
        }
    }

    /**
     * Bulan yang ditampilkan ('Y-m'); nilai tidak valid dari klien => bulan berjalan.
     */
    protected function selectedPeriod(): string
    {
        return is_string($this->month) && Periode::isValid($this->month)
            ? $this->month
            : Periode::current();
    }

    /**
     * Versi aturan penilaian bulan yang ditampilkan (bobot untuk judul kolom di blade).
     */
    protected function scoringRule(): ScoringRuleData
    {
        return ScoringRuleService::forPeriode($this->selectedPeriod());
    }

    protected function weightLabel(float $weight): string
    {
        return LeaderboardScoreService::weightLabel($weight);
    }

    protected function getLeaderboardData()
    {
        $this->enforceFilterScope();

        $period = $this->selectedPeriod();
        $area = (string) ($this->area ?? '');
        $division = (string) ($this->division ?? '');
        $ttl = max(1, (int) config('kpi.cache_ttl_seconds.leaderboard', 60));

        // Kunci cache tanpa cakupan viewer (dipakai bersama); batasi cakupan setelah dibaca.
        // Versi cache aturan ikut di kunci agar perubahan aturan/komponen langsung terlihat.
        // Payload cache hanya skalar (user_id/area_id + skor): config cache serializable_classes=false,
        // model Eloquent tidak bisa di-unserialize dari store non-array (pola LeaderboardScoreService).
        $rows = Cache::remember(
            "leaderboard:panel:{$period}:{$area}:{$division}:r".ScoringRuleService::cacheVersion(),
            $ttl,
            fn (): array => $this->computeLeaderboardData($period),
        );

        $scope = $this->viewerScope();

        if ($scope !== null) {
            $allowedAreas = array_flip($scope['area_ids']);
            $allowedUsers = array_flip($scope['user_ids']);

            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => isset($allowedUsers[(int) $row['user_id']])
                    || isset($allowedAreas[(int) $row['area_id']]),
            ));
        }

        // Model user dimuat ulang setelah cache dibaca; baris user yang sudah dihapus dibuang.
        $rows = resolve(LeaderboardScoreService::class)->hydrateUsers($rows);

        // Peringkat dihitung dari leaderboard dalam cakupan viewer (1..N) sebelum pencarian nama,
        // supaya hasil pencarian tetap menampilkan posisi asli karyawan, bukan dinomori ulang.
        foreach ($rows as $index => $row) {
            $rows[$index]['rank'] = $index + 1;
        }

        $search = $this->normalizedSearch();

        if ($search === '') {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => str_contains(mb_strtolower((string) $row['user']->nama_lengkap), $search),
        ));
    }

    /**
     * Kata kunci pencarian nama (huruf kecil, spasi dirapikan); nilai bukan string dari klien => ''.
     */
    protected function normalizedSearch(): string
    {
        if (! is_string($this->search)) {
            return '';
        }

        $search = preg_replace('/\s+/u', ' ', trim($this->search)) ?? '';

        return mb_strtolower(mb_substr($search, 0, 100));
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function computeLeaderboardData(string $period): array
    {
        $periodStart = Date::createFromFormat('!Y-m', $period)->startOfMonth();
        $periodEnd = $periodStart->copy()->addMonth();

        $query = User::query()
            ->select(['id', 'nama_lengkap', 'divisi_id', 'area_id'])
            ->with([
                'divisi:id,name',
                'area:id,name',
                'kpi' => function ($query) use ($periodStart, $periodEnd) {
                    $query->select('id', 'user_id', 'percentage', 'date')
                        ->where('kpi_type_id', 3)
                        ->where('date', '>=', $periodStart)
                        ->where('date', '<', $periodEnd)
                        ->orderBy('date', 'DESC')
                        ->with(['kpi_detail' => function ($query) {
                            $query->select('id', 'kpi_id', 'value_result')
                                ->whereNotNull('value_result')
                                ->where('value_result', '>=', 0);
                        }]);
                },
                'attendance' => function ($query) use ($period) {
                    // Kolom skor lengkap (termasuk component_counts) agar komponen baru ikut terhitung.
                    $query->select(['user_id', 'periode', ...Attendance::SCORING_COLUMNS])
                        ->where('periode', $period);
                },
                'employeeReview' => function ($query) use ($period) {
                    $query->select('user_id', 'responsiveness', 'problem_solver', 'helpfulness', 'initiative', 'periode')
                        ->where('periode', $period);
                },
            ])
            ->withSum([
                'cutpoint as period_cutpoint' => fn ($query) => $query->where('periode', $period),
            ], 'point');

        if ($this->area) {
            $query->where('area_id', $this->area);
        }

        if ($this->division) {
            $query->where('divisi_id', $this->division);
        }

        $users = $query->get();
        // Aturan bulan yang dihitung (bukan bulan berjalan); memo per request, tanpa query per baris.
        $rule = ScoringRuleService::forPeriode($period);
        $leaderboardData = [];

        foreach ($users as $user) {
            $kpiScore = $this->calculateKPIScore($user, $rule);
            $attendanceScore = $this->calculateAttendanceScore($user, $rule);
            $activityScore = $this->calculateActivityScore($user, $rule);

            $totalScore = ($kpiScore + $attendanceScore + $activityScore);

            $cutpointValue = (int) ($user->period_cutpoint ?? 0);
            $totalScore = max(0, $totalScore - $cutpointValue);

            $leaderboardData[] = [
                'user_id' => (int) $user->id,
                'area_id' => $user->area_id ? (int) $user->area_id : null,
                'kpiScore' => $kpiScore,
                'attendanceScore' => $attendanceScore,
                'activityScore' => $activityScore,
                'totalScore' => $totalScore,
                'cutpoint' => $cutpointValue,
            ];
        }

        return collect($leaderboardData)->sortByDesc('totalScore')->values()->all();
    }

    protected function calculateKPIScore($user, ScoringRuleData $rule)
    {
        $kpiScore = 0;

        foreach ($user->kpi as $kpi) {
            $result = KpiScoringService::calculateKpiScore($kpi);
            $kpiScore += $result['score'] * 100;
        }

        return KpiScoringService::calculateFinalKpiScore($kpiScore, $rule);
    }

    protected function calculateAttendanceScore($user, ScoringRuleData $rule)
    {
        return PerformanceScoreCalculator::attendanceFor($user->attendance, $rule)->score;
    }

    protected function calculateActivityScore($user, ScoringRuleData $rule)
    {
        return PerformanceScoreCalculator::reviewFor($user->employeeReview, $rule);
    }
}
