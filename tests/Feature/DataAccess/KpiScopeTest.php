<?php

namespace Tests\Feature\DataAccess;

use App\Exports\KpiMonthlyDetailSheet;
use App\Exports\KpiMonthlyExport;
use App\Exports\KpiMonthlySummarySheet;
use App\Exports\KpiPerDivisionDetailSheet;
use App\Exports\KpiPerDivisionExport;
use App\Exports\KpiPerDivisionSummarySheet;
use App\Filament\Resources\Kpis\KpiResource;
use App\Filament\Resources\Kpis\Pages\CreateKpi;
use App\Filament\Resources\Kpis\Pages\EditKpi;
use App\Filament\Resources\Kpis\Pages\ListKpis;
use App\Filament\Widgets\ChecklistKPI;
use App\Models\Area;
use App\Models\Kpi;
use App\Models\KpiCategory;
use App\Models\KpiDescription;
use App\Models\KpiDetail;
use App\Models\KpiType;
use App\Models\Position;
use App\Models\User;
use App\Services\KpiCacheService;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use ReflectionMethod;
use Tests\Concerns\CreatesDataAccessFixtures;
use Tests\TestCase;

class KpiScopeTest extends TestCase
{
    use CreatesDataAccessFixtures;
    use RefreshDatabase;

    private Area $coo;

    private Area $uls;

    private Area $gmd;

    private User $superAdmin;

    private User $scopedAdmin;

    private User $ulsStaff;

    private User $gmdStaff;

    private User $cooStaff;

    private User $cooTeam;

    private User $gmdInUlsDivision;

    private User $manager;

    private User $managerTeam;

    private Position $sharedPosition;

    private Kpi $ownKpi;

    private Kpi $ulsKpi;

    private Kpi $gmdKpi;

    private Kpi $cooStaffKpi;

    private Kpi $cooTeamKpi;

    private Kpi $gmdInUlsDivisionKpi;

    private Kpi $managerTeamKpi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetAccessMemos();
        KpiCacheService::clearKpiCache();

        foreach ([1 => 'ADMINISTRATION', 2 => 'REPORTING', 3 => 'MAIN JOB'] as $id => $name) {
            KpiCategory::query()->forceCreate(['id' => $id, 'name' => $name]);
        }

        foreach ([1 => 'DAILY', 2 => 'WEEKLY', 3 => 'MONTHLY'] as $id => $name) {
            KpiType::query()->forceCreate(['id' => $id, 'name' => $name]);
        }

        $this->coo = $this->fixtureArea('COO');
        $this->uls = $this->fixtureArea('ULS');
        $this->gmd = $this->fixtureArea('GMD');

        $this->sharedPosition = Position::query()->create(['name' => 'SALES']);

        $this->superAdmin = $this->fixtureGlobalAdmin('super_admin', $this->coo);
        $this->scopedAdmin = $this->fixtureScopedAdmin('ojan', $this->coo, [$this->uls]);

        $this->ulsStaff = $this->fixtureUser('uls_staff', 'STAFF', $this->uls, null, ['position_id' => $this->sharedPosition->id]);
        $this->gmdStaff = $this->fixtureUser('gmd_staff', 'STAFF', $this->gmd, null, ['position_id' => $this->sharedPosition->id]);
        $this->cooStaff = $this->fixtureUser('coo_staff', 'STAFF', $this->coo);
        $this->cooTeam = $this->fixtureUser('coo_team', 'STAFF', $this->coo, $this->scopedAdmin, ['position_id' => $this->sharedPosition->id]);

        // users.area_id menentukan badan usaha, walaupun divisinya milik ULS.
        $this->gmdInUlsDivision = $this->fixtureUser('gmd_in_uls_div', 'STAFF', $this->gmd, null, [
            'divisi_id' => $this->fixtureDivisi($this->uls)->id,
        ]);

        $this->manager = $this->fixtureUser('gmd_manager', 'MANAGER', $this->gmd);
        $this->managerTeam = $this->fixtureUser('gmd_manager_team', 'STAFF', $this->gmd, $this->manager);
        $this->resetAccessMemos();

        $this->ownKpi = $this->makeKpi($this->scopedAdmin);
        $this->ulsKpi = $this->makeKpi($this->ulsStaff);
        $this->gmdKpi = $this->makeKpi($this->gmdStaff);
        $this->cooStaffKpi = $this->makeKpi($this->cooStaff);
        $this->cooTeamKpi = $this->makeKpi($this->cooTeam);
        $this->gmdInUlsDivisionKpi = $this->makeKpi($this->gmdInUlsDivision);
        $this->managerTeamKpi = $this->makeKpi($this->managerTeam);
    }

    protected function tearDown(): void
    {
        $this->resetAccessMemos();
        parent::tearDown();
    }

    public function test_resource_query_scopes_kpis_by_badan_usaha_team_and_self(): void
    {
        $this->actingAs($this->superAdmin);
        $this->assertEqualsCanonicalizing(
            Kpi::query()->pluck('id')->all(),
            KpiResource::getEloquentQuery()->pluck('kpis.id')->all(),
        );

        $this->actingAs($this->scopedAdmin);
        $this->assertEqualsCanonicalizing(
            [$this->ownKpi->id, $this->ulsKpi->id, $this->cooTeamKpi->id],
            KpiResource::getEloquentQuery()->pluck('kpis.id')->all(),
        );

        // Non-admin tetap memakai approval line (diri sendiri + tim).
        $managerKpi = $this->makeKpi($this->manager);
        $this->actingAs($this->manager);
        $this->assertEqualsCanonicalizing(
            [$managerKpi->id, $this->managerTeamKpi->id],
            KpiResource::getEloquentQuery()->pluck('kpis.id')->all(),
        );

        // Non-admin tanpa bawahan tetap tidak melihat apa pun di daftar (perilaku lama).
        $this->actingAs($this->ulsStaff);
        $this->assertSame([], KpiResource::getEloquentQuery()->pluck('kpis.id')->all());
    }

    public function test_list_page_table_only_shows_scoped_records_for_area_scoped_admin(): void
    {
        $this->actingAs($this->scopedAdmin);
        Livewire::actingAs($this->scopedAdmin);

        Livewire::test(ListKpis::class)
            ->loadTable()
            ->assertCanSeeTableRecords([$this->ownKpi, $this->ulsKpi, $this->cooTeamKpi])
            ->assertCanNotSeeTableRecords([$this->gmdKpi, $this->cooStaffKpi, $this->gmdInUlsDivisionKpi]);
    }

    public function test_kpi_policy_scopes_area_admins_and_keeps_non_admin_rules(): void
    {
        $scoped = Gate::forUser($this->scopedAdmin);

        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertTrue($scoped->allows($ability, $this->ulsKpi), $ability);
            $this->assertTrue($scoped->allows($ability, $this->cooTeamKpi), $ability);
            $this->assertTrue($scoped->allows($ability, $this->ownKpi), $ability);
            $this->assertFalse($scoped->allows($ability, $this->gmdKpi), $ability);
            $this->assertFalse($scoped->allows($ability, $this->cooStaffKpi), $ability);
            $this->assertFalse($scoped->allows($ability, $this->gmdInUlsDivisionKpi), $ability);
        }

        // Target sintetis (API store/update/userSummary) di-resolve lewat users.area_id.
        $this->assertTrue($scoped->allows('view', new Kpi(['user_id' => $this->ulsStaff->id])));
        $this->assertFalse($scoped->allows('view', new Kpi(['user_id' => $this->gmdStaff->id])));
        $this->assertFalse($scoped->allows('view', new Kpi(['user_id' => 999999])));
        $this->assertTrue($scoped->allows('create', Kpi::class));

        $super = Gate::forUser($this->superAdmin);
        $this->assertTrue($super->allows('update', $this->gmdKpi));
        $this->assertTrue($super->allows('view', new Kpi(['user_id' => 999999])));
        $this->assertTrue($super->allows('create', Kpi::class));

        // Admin terbatas tanpa badan usaha dan tanpa tim tidak boleh membuat KPI.
        $emptyAdmin = $this->fixtureScopedAdmin('empty_admin', $this->coo, []);
        $this->assertFalse(Gate::forUser($emptyAdmin)->allows('create', Kpi::class));
        $this->assertTrue(Gate::forUser($emptyAdmin)->allows('view', $this->makeKpi($emptyAdmin)));
        $this->assertFalse(Gate::forUser($emptyAdmin)->allows('view', $this->ulsKpi));

        // Atasan non-admin mengelola KPI timnya.
        $managerGate = Gate::forUser($this->manager);
        $this->assertTrue($managerGate->allows('update', $this->managerTeamKpi));
        $this->assertFalse($managerGate->allows('update', $this->gmdKpi));
        $this->assertTrue($managerGate->allows('create', Kpi::class));

        // Semua role atasan (bukan hanya MANAGER/COORDINATOR) mengelola KPI timnya, tidak di luar tim.
        $teamLeader = $this->fixtureUser('team_leader', 'TEAM LEADER', $this->gmd);
        $teamLeaderMember = $this->fixtureUser('team_leader_member', 'STAFF', $this->gmd, $teamLeader);
        $this->resetAccessMemos();
        $teamLeaderKpi = $this->makeKpi($teamLeaderMember);
        $teamLeaderGate = Gate::forUser($teamLeader);
        $this->assertTrue($teamLeaderGate->allows('view', $teamLeaderKpi));
        $this->assertTrue($teamLeaderGate->allows('update', $teamLeaderKpi));
        $this->assertTrue($teamLeaderGate->allows('create', Kpi::class));
        $this->assertFalse($teamLeaderGate->allows('update', $this->gmdKpi));

        // Atasan tanpa bawahan tidak bisa membuat KPI untuk orang lain.
        $lonelyLeader = $this->fixtureUser('lonely_leader', 'TEAM LEADER', $this->gmd);
        $this->resetAccessMemos();
        $this->assertFalse(Gate::forUser($lonelyLeader)->allows('create', Kpi::class));
    }

    public function test_checklist_lock_is_bypassed_by_any_admin_only(): void
    {
        $locked = $this->makeKpi($this->ulsStaff, '2020-01-15');

        $this->assertFalse($locked->isChecklistLockedFor($this->scopedAdmin));
        $this->assertFalse($locked->isChecklistLockedFor($this->superAdmin));
        $this->assertTrue($locked->isChecklistLockedFor($this->ulsStaff));
        $this->assertTrue($locked->isChecklistLockedFor($this->manager));
    }

    public function test_api_endpoints_respect_area_scope(): void
    {
        Sanctum::actingAs($this->scopedAdmin);

        $index = $this->getJson('/api/v1/kpis?per_page=100')->assertOk();
        $this->assertEqualsCanonicalizing(
            [$this->ownKpi->id, $this->ulsKpi->id, $this->cooTeamKpi->id],
            collect($index->json('data'))->pluck('id')->all(),
        );

        $this->getJson('/api/v1/kpis/'.$this->ulsKpi->id)->assertOk();
        $this->getJson('/api/v1/kpis/'.$this->gmdKpi->id)->assertForbidden();
        $this->putJson('/api/v1/kpis/'.$this->gmdKpi->id, ['percentage' => 50])->assertForbidden();
        $this->deleteJson('/api/v1/kpis/'.$this->gmdKpi->id)->assertForbidden();
        $this->putJson('/api/v1/kpis/'.$this->ulsKpi->id, ['user_id' => $this->gmdStaff->id])->assertForbidden();

        $payload = [
            'kpi_category_id' => 3,
            'kpi_type_id' => 3,
            'date' => '2026-10-01',
            'percentage' => 100,
        ];
        $this->postJson('/api/v1/kpis', $payload + ['user_id' => $this->gmdStaff->id])->assertForbidden();
        $this->postJson('/api/v1/kpis', $payload + ['user_id' => $this->ulsStaff->id])->assertCreated();

        $gmdDetail = $this->gmdKpi->kpi_detail()->firstOrFail();
        $this->putJson('/api/v1/kpi-details/'.$gmdDetail->id, ['value_actual' => 1])->assertForbidden();
        $this->deleteJson('/api/v1/kpi-details/'.$gmdDetail->id)->assertForbidden();
        $this->postJson('/api/v1/kpis/'.$this->gmdKpi->id.'/details', [
            'kpi_description_id' => $gmdDetail->kpi_description_id,
            'value_plan' => 1,
        ])->assertForbidden();

        // Periode terkunci tetap bisa diubah admin badan usaha, asalkan karyawannya dalam cakupan.
        $lockedDetail = $this->makeKpi($this->ulsStaff, '2020-01-15')->kpi_detail()->firstOrFail();
        $this->putJson('/api/v1/kpi-details/'.$lockedDetail->id, ['value_actual' => 1])->assertOk();

        // Ringkasan: otorisasi sebelum 404 agar keberadaan karyawan di luar cakupan tidak bocor.
        $this->getJson('/api/v1/kpis/user/'.$this->ulsStaff->id.'/summary')->assertOk();
        $this->getJson('/api/v1/kpis/user/'.$this->gmdStaff->id.'/summary')->assertForbidden();
        $this->getJson('/api/v1/kpis/user/999999/summary')->assertForbidden();

        Sanctum::actingAs($this->superAdmin);
        $this->getJson('/api/v1/kpis/user/999999/summary')->assertNotFound();
        $this->assertSame(Kpi::query()->count(), $this->getJson('/api/v1/kpis?per_page=100')->assertOk()->json('meta.total'));
    }

    public function test_kpis_of_soft_deleted_employees_stay_visible_to_area_admin(): void
    {
        $this->ulsStaff->delete();
        $this->resetAccessMemos();

        $this->actingAs($this->scopedAdmin);
        $this->assertContains($this->ulsKpi->id, KpiResource::getEloquentQuery()->pluck('kpis.id')->all());

        Sanctum::actingAs($this->scopedAdmin);
        $index = $this->getJson('/api/v1/kpis?per_page=100')->assertOk();
        $this->assertContains($this->ulsKpi->id, collect($index->json('data'))->pluck('id')->all());
        $this->getJson('/api/v1/kpis/'.$this->ulsKpi->id)->assertOk();
    }

    public function test_api_store_rejects_detail_parent_from_another_kpi(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $foreignDetail = $this->gmdKpi->kpi_detail()->firstOrFail();

        $payload = [
            'user_id' => $this->ulsStaff->id,
            'kpi_category_id' => 3,
            'kpi_type_id' => 3,
            'date' => '2026-10-01',
            'percentage' => 100,
        ];
        $kpiCount = Kpi::query()->count();

        // Ditolak lewat validasi FormRequest: envelope API standar dengan errors per detail.
        $this->postJson('/api/v1/kpis', $payload + ['details' => [[
            'kpi_description_id' => $foreignDetail->kpi_description_id,
            'parent_id' => $foreignDetail->id,
            'value_plan' => 1,
        ]]])->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Validasi gagal.')
            ->assertJsonValidationErrors(['details.0.parent_id']);

        $this->assertSame(0, KpiDetail::query()->where('parent_id', $foreignDetail->id)->count());
        $this->assertSame($kpiCount, Kpi::query()->count());

        // parent_id null tetap diterima seperti sebelumnya.
        $this->postJson('/api/v1/kpis', $payload + ['details' => [[
            'kpi_description_id' => $foreignDetail->kpi_description_id,
            'parent_id' => null,
            'value_plan' => 1,
        ]]])->assertCreated();
    }

    public function test_api_index_for_non_admin_is_unchanged(): void
    {
        $managerKpi = $this->makeKpi($this->manager);
        Sanctum::actingAs($this->manager);

        $index = $this->getJson('/api/v1/kpis?per_page=100')->assertOk();
        $this->assertEqualsCanonicalizing(
            [$managerKpi->id, $this->managerTeamKpi->id],
            collect($index->json('data'))->pluck('id')->all(),
        );

        Sanctum::actingAs($this->ulsStaff);
        $own = $this->getJson('/api/v1/kpis')->assertOk();
        $this->assertSame([$this->ulsKpi->id], collect($own->json('data'))->pluck('id')->all());
    }

    public function test_position_options_are_scoped_and_cached_per_scope(): void
    {
        $this->actingAs($this->scopedAdmin);
        $options = KpiCacheService::getPositionsForUser();

        $this->assertArrayHasKey($this->sharedPosition->id, $options);
        $this->assertStringContainsString($this->ulsStaff->nama_lengkap, $options[$this->sharedPosition->id]);
        $this->assertStringContainsString($this->cooTeam->nama_lengkap, $options[$this->sharedPosition->id]);
        $this->assertStringNotContainsString($this->gmdStaff->nama_lengkap, $options[$this->sharedPosition->id]);

        // Akses badan usaha diubah: kunci cache ikut berubah sehingga daftar lama tidak dipakai.
        $this->scopedAdmin->dataAccessAreas()->sync([$this->uls->id, $this->gmd->id]);
        $this->resetAccessMemos();

        $widened = KpiCacheService::getPositionsForUser();
        $this->assertStringContainsString($this->gmdStaff->nama_lengkap, $widened[$this->sharedPosition->id]);

        $this->actingAs($this->superAdmin);
        $all = KpiCacheService::getPositionsForUser();
        $this->assertStringContainsString($this->gmdStaff->nama_lengkap, $all[$this->sharedPosition->id]);
    }

    public function test_create_by_position_only_fans_out_to_visible_users(): void
    {
        $description = KpiDescription::query()->create([
            'kpi_category_id' => 3,
            'description' => 'Target penjualan',
            'is_negative' => false,
        ]);
        // KPI lain di bulan yang sama (fixture setUp ikut jatuh di sini saat jam berada di November 2026):
        // assertion hanya boleh melihat KPI yang dibuat form ini.
        $this->makeKpi($this->cooStaff, '2026-11-03');

        $this->actingAs($this->scopedAdmin);
        Livewire::actingAs($this->scopedAdmin);
        $undoRepeaterFake = Repeater::fake();

        try {
            Livewire::test(CreateKpi::class)
                ->fillForm([
                    'position_id' => $this->sharedPosition->id,
                    'date' => '2026-11-01',
                    'percentageMain' => 100,
                    'percentageAdm' => 0,
                    'percentageRep' => 0,
                    'kpi_details_main' => [[
                        'kpi_description_id_main' => $description->id,
                        'count_typeMain' => 'NON',
                    ]],
                ])
                ->call('create')
                ->assertHasNoFormErrors();
        } finally {
            $undoRepeaterFake();
        }

        $created = Kpi::query()
            ->whereHas('kpi_detail', fn ($query) => $query->where('kpi_description_id', $description->id))
            ->get();

        $this->assertEqualsCanonicalizing([$this->ulsStaff->id, $this->cooTeam->id], $created->pluck('user_id')->all());
        $this->assertSame(['2026-11-01', '2026-11-01'], $created->map(fn (Kpi $kpi): string => substr((string) $kpi->date, 0, 10))->all());
    }

    public function test_inline_kpi_description_creation_is_available_to_authorized_kpi_editors(): void
    {
        $this->managerTeam->update(['position_id' => $this->sharedPosition->id]);
        $asstManager = $this->fixtureUser('gmd_asst_mgr', 'ASSISTANT MANAGER', $this->gmd);
        $this->fixtureUser('gmd_asst_sub', 'STAFF', $this->gmd, $asstManager);
        $ulsAdmin = $this->fixtureScopedAdmin('uls_other_admin', $this->uls, [$this->uls]);
        $ulsAdminKpi = $this->makeKpi($ulsAdmin);
        $lonelyManager = $this->fixtureUser('lonely_manager', 'MANAGER', $this->gmd);
        $this->resetAccessMemos();

        $mainAction = TestAction::make('createOption')->schemaComponent('kpi_details_main.0.kpi_description_id_main');
        $admAction = TestAction::make('createOption')->schemaComponent('kpi_details_adm.0.kpi_description_id_adm');
        $repAction = TestAction::make('createOption')->schemaComponent('kpi_details_rep.0.kpi_description_id_rep');
        $createFormState = [
            'kpi_details_main' => [['count_typeMain' => 'NON']],
            'kpi_details_adm' => [['count_type' => 'NON']],
            'kpi_details_rep' => [['count_typeRep' => 'NON']],
        ];

        $undoRepeaterFake = Repeater::fake();

        try {
            $this->actingAs($this->manager);
            Livewire::actingAs($this->manager);

            Livewire::test(CreateKpi::class)
                ->fillForm($createFormState)
                ->assertActionVisible($mainAction)
                ->callAction($mainAction, ['description' => 'Indikator Main Manager', 'is_negative' => true])
                ->assertHasNoActionErrors()
                ->assertActionVisible($admAction)
                ->callAction($admAction, ['description' => 'Indikator Adm Manager', 'is_negative' => false])
                ->assertHasNoActionErrors()
                ->assertActionVisible($repAction)
                ->callAction($repAction, ['description' => 'Indikator Rep Manager', 'is_negative' => false])
                ->assertHasNoActionErrors();

            $this->assertDatabaseHas('kpi_descriptions', [
                'description' => 'Indikator Main Manager',
                'kpi_category_id' => 3,
                'is_negative' => true,
            ]);
            $this->assertDatabaseHas('kpi_descriptions', [
                'description' => 'Indikator Adm Manager',
                'kpi_category_id' => 1,
                'is_negative' => false,
            ]);
            $this->assertDatabaseHas('kpi_descriptions', [
                'description' => 'Indikator Rep Manager',
                'kpi_category_id' => 2,
                'is_negative' => false,
            ]);

            $this->actingAs($asstManager);
            Livewire::actingAs($asstManager);

            Livewire::test(CreateKpi::class)
                ->fillForm(['kpi_details_main' => [['count_typeMain' => 'NON']]])
                ->assertActionVisible($mainAction)
                ->callAction($mainAction, ['description' => 'Indikator Asst Manager', 'is_negative' => false])
                ->assertHasNoActionErrors();

            $this->assertDatabaseHas('kpi_descriptions', [
                'description' => 'Indikator Asst Manager',
                'kpi_category_id' => 3,
                'is_negative' => false,
            ]);

            $this->actingAs($this->scopedAdmin);
            Livewire::actingAs($this->scopedAdmin);

            Livewire::test(CreateKpi::class)
                ->fillForm(['kpi_details_main' => [['count_typeMain' => 'NON']]])
                ->assertActionVisible($mainAction)
                ->callAction($mainAction, ['description' => 'Indikator Admin Area', 'is_negative' => false])
                ->assertHasNoActionErrors();

            $this->assertDatabaseHas('kpi_descriptions', [
                'description' => 'Indikator Admin Area',
                'kpi_category_id' => 3,
                'is_negative' => false,
            ]);

            $this->actingAs($this->superAdmin);
            Livewire::actingAs($this->superAdmin);

            Livewire::test(CreateKpi::class)
                ->fillForm(['kpi_details_main' => [['count_typeMain' => 'NON']]])
                ->assertActionVisible($mainAction)
                ->callAction($mainAction, ['description' => 'Indikator Super Admin', 'is_negative' => false])
                ->assertHasNoActionErrors();

            $this->assertDatabaseHas('kpi_descriptions', [
                'description' => 'Indikator Super Admin',
                'kpi_category_id' => 3,
                'is_negative' => false,
            ]);
        } finally {
            $undoRepeaterFake();
        }

        $this->actingAs($this->manager);
        Livewire::actingAs($this->manager);
        $managerDetail = $this->managerTeamKpi->kpi_detail()->firstOrFail();
        $managerEditAction = TestAction::make('createOption')->schemaComponent("kpi_detail.record-{$managerDetail->id}.kpi_description_id");

        Livewire::test(EditKpi::class, ['record' => $this->managerTeamKpi->getRouteKey()])
            ->assertActionVisible($managerEditAction)
            ->callAction($managerEditAction, ['description' => 'Indikator Edit Manager', 'is_negative' => false])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('kpi_descriptions', [
            'description' => 'Indikator Edit Manager',
            'kpi_category_id' => $this->managerTeamKpi->kpi_category_id,
            'is_negative' => false,
        ]);

        $this->actingAs($this->scopedAdmin);
        Livewire::actingAs($this->scopedAdmin);
        $ulsDetail = $this->ulsKpi->kpi_detail()->firstOrFail();
        $ulsEditAction = TestAction::make('createOption')->schemaComponent("kpi_detail.record-{$ulsDetail->id}.kpi_description_id");

        Livewire::test(EditKpi::class, ['record' => $this->ulsKpi->getRouteKey()])
            ->assertActionVisible($ulsEditAction)
            ->callAction($ulsEditAction, ['description' => 'Indikator Edit Admin Area', 'is_negative' => false])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('kpi_descriptions', [
            'description' => 'Indikator Edit Admin Area',
            'kpi_category_id' => $this->ulsKpi->kpi_category_id,
            'is_negative' => false,
        ]);

        $this->assertTrue(Gate::forUser($this->scopedAdmin)->allows('view', $ulsAdminKpi));
        $this->assertFalse(Gate::forUser($this->scopedAdmin)->allows('update', $ulsAdminKpi));
        $this->assertFalse($this->invokeResource('canCreateKpiDescriptions', $ulsAdminKpi));
        $this->assertTrue($this->invokeResource('canCreateKpiDescriptions', $this->ulsKpi));

        $this->actingAs($this->ulsStaff);
        $this->assertFalse($this->invokeResource('canCreateKpiDescriptions'));

        $this->actingAs($lonelyManager);
        $this->assertFalse($this->invokeResource('canCreateKpiDescriptions'));
    }

    public function test_export_options_are_scoped_for_area_admin(): void
    {
        $this->actingAs($this->scopedAdmin);

        $divisionOptions = $this->invokeListKpis('exportDivisionOptions');
        $this->assertEqualsCanonicalizing(
            [$this->fixtureDivisi($this->uls)->id, $this->fixtureDivisi($this->coo)->id],
            array_keys($divisionOptions),
        );

        $userOptions = $this->invokeListKpis('exportUserOptions');
        $this->assertEqualsCanonicalizing(
            [$this->ulsStaff->id, $this->cooTeam->id, $this->scopedAdmin->id],
            array_keys($userOptions),
        );

        // Pencarian user di form edit KPI juga dibatasi.
        $this->assertEqualsCanonicalizing(
            [$this->ulsStaff->id, $this->cooTeam->id, $this->scopedAdmin->id],
            $this->invokeResource('visibleUsersQuery')->pluck('users.id')->all(),
        );

        $copyOptions = $this->invokeListKpis('copyUserOptions');
        $this->assertEqualsCanonicalizing(
            [$this->ulsStaff->id, $this->cooTeam->id, $this->scopedAdmin->id],
            array_keys($copyOptions),
        );

        $this->actingAs($this->superAdmin);
        $this->assertArrayHasKey($this->fixtureDivisi($this->gmd)->id, $this->invokeListKpis('exportDivisionOptions'));
        $this->assertArrayHasKey($this->gmdStaff->id, $this->invokeListKpis('exportUserOptions'));

        // Non-admin: opsi user tetap bawahan langsung + satu level (tanpa diri sendiri).
        $this->actingAs($this->manager);
        $this->assertSame([$this->managerTeam->id], array_keys($this->invokeListKpis('exportUserOptions')));
        $this->assertSame([], $this->invokeListKpis('exportDivisionOptions'));
    }

    public function test_division_export_only_contains_users_visible_to_area_admin(): void
    {
        Excel::fake();
        $month = now()->format('Y-m');
        $ulsDivision = $this->fixtureDivisi($this->uls);

        $this->actingAs($this->scopedAdmin);
        Livewire::actingAs($this->scopedAdmin);

        Livewire::test(ListKpis::class)
            ->callAction('export', [
                'periode' => 'month',
                'export_by' => 'division',
                'divisi' => $ulsDivision->id,
                'bulan' => $month,
            ])
            ->assertHasNoActionErrors();

        Excel::assertDownloaded("KPI_UMUM_{$month}.xlsx", function (KpiPerDivisionExport $export): bool {
            $names = collect($export->sheets()[0]->array())->pluck('name')->all();

            return $names === [$this->ulsStaff->nama_lengkap];
        });

        // Divisi tanpa karyawan dalam cakupan ditolak di server.
        Livewire::test(ListKpis::class)
            ->callAction('export', [
                'periode' => 'month',
                'export_by' => 'division',
                'divisi' => $this->fixtureDivisi($this->gmd)->id,
                'bulan' => $month,
            ])
            ->assertHasActionErrors(['divisi']);

        Livewire::test(ListKpis::class)
            ->callAction('export', [
                'periode' => 'month',
                'export_by' => 'user',
                'user_id' => $this->gmdStaff->id,
                'bulan' => $month,
            ])
            ->assertHasActionErrors(['user_id']);
    }

    public function test_super_admin_division_export_is_unrestricted(): void
    {
        Excel::fake();
        $month = now()->format('Y-m');

        $this->actingAs($this->superAdmin);
        Livewire::actingAs($this->superAdmin);

        Livewire::test(ListKpis::class)
            ->callAction('export', [
                'periode' => 'month',
                'export_by' => 'division',
                'divisi' => $this->fixtureDivisi($this->uls)->id,
                'bulan' => $month,
            ])
            ->assertHasNoActionErrors();

        Excel::assertDownloaded("KPI_UMUM_{$month}.xlsx", function (KpiPerDivisionExport $export): bool {
            $names = collect($export->sheets()[0]->array())->pluck('name')->all();

            return $names === [$this->gmdInUlsDivision->nama_lengkap, $this->ulsStaff->nama_lengkap];
        });
    }

    public function test_non_admin_export_without_user_no_longer_leaks_whole_division(): void
    {
        Excel::fake();
        $month = now()->format('Y-m');

        $this->actingAs($this->cooStaff);
        Livewire::actingAs($this->cooStaff);

        Livewire::test(ListKpis::class)
            ->callAction('export', [
                'periode' => 'month',
                'export_by' => 'user',
                'bulan' => $month,
            ])
            ->assertHasNoActionErrors();

        // Sebelumnya seluruh divisi COO (termasuk coo_team dan ojan) ikut terekspor.
        Excel::assertDownloaded("KPI_Semua_{$month}.xlsx", function (KpiPerDivisionExport $export): bool {
            $names = collect($export->sheets()[0]->array())->pluck('name')->all();

            return $names === [$this->cooStaff->nama_lengkap];
        });
    }

    public function test_export_job_level_filter_narrows_both_sheets_for_super_admin(): void
    {
        Excel::fake();
        $month = now()->format('Y-m');
        $year = now()->format('Y');
        $ulsDivision = $this->fixtureDivisi($this->uls);
        $ulsFieldLead = $this->fixtureUser('uls_field_lead', 'KOORDINATOR LAPANGAN', $this->uls);
        $ulsManager = $this->fixtureUser('uls_manager', 'MANAGER', $this->uls);
        $this->makeKpi($ulsFieldLead);
        $this->makeKpi($ulsManager);

        $this->actingAs($this->superAdmin);
        Livewire::actingAs($this->superAdmin);

        $export = function (string $periode, array $jobLevelIds) use ($ulsDivision, $month, $year): void {
            Livewire::test(ListKpis::class)
                ->callAction('export', [
                    'periode' => $periode,
                    'export_by' => 'division',
                    'divisi' => $ulsDivision->id,
                    'job_level_ids' => $jobLevelIds,
                    'bulan' => $month,
                    'tahun' => $year,
                ])
                ->assertHasNoActionErrors();
        };

        $export('month', []);
        $this->assertExportedNames("KPI_UMUM_{$month}.xlsx", [
            $this->gmdInUlsDivision->nama_lengkap,
            $ulsFieldLead->nama_lengkap,
            $ulsManager->nama_lengkap,
            $this->ulsStaff->nama_lengkap,
        ]);

        $export('month', [$this->ulsStaff->role_id, $ulsFieldLead->role_id]);
        $this->assertExportedNames("KPI_UMUM_{$month}.xlsx", [
            $this->gmdInUlsDivision->nama_lengkap,
            $ulsFieldLead->nama_lengkap,
            $this->ulsStaff->nama_lengkap,
        ]);

        $export('year', [$ulsFieldLead->role_id]);
        $this->assertExportedNames("KPI_UMUM_{$year}.xlsx", [$ulsFieldLead->nama_lengkap]);

        $export('year', [$this->fixtureRole('BOD')->id]);
        $this->assertExportedNames("KPI_UMUM_{$year}.xlsx", []);
    }

    public function test_export_job_level_filter_keeps_division_within_area_access(): void
    {
        Excel::fake();
        $month = now()->format('Y-m');
        $ulsManager = $this->fixtureUser('uls_manager', 'MANAGER', $this->uls);
        $this->makeKpi($ulsManager);

        $this->actingAs($this->scopedAdmin);
        Livewire::actingAs($this->scopedAdmin);

        Livewire::test(ListKpis::class)
            ->callAction('export', [
                'periode' => 'month',
                'export_by' => 'division',
                'divisi' => $this->fixtureDivisi($this->uls)->id,
                'job_level_ids' => [$this->ulsStaff->role_id],
                'bulan' => $month,
            ])
            ->assertHasNoActionErrors();

        $this->assertExportedNames("KPI_UMUM_{$month}.xlsx", [$this->ulsStaff->nama_lengkap]);
    }

    public function test_export_without_division_or_user_covers_every_division_for_super_admin(): void
    {
        Excel::fake();
        $month = now()->format('Y-m');
        $year = now()->format('Y');
        $this->makeKpi($this->superAdmin);
        $this->makeKpi($this->manager);
        $staffNames = [
            $this->cooStaff->nama_lengkap,
            $this->cooTeam->nama_lengkap,
            $this->gmdInUlsDivision->nama_lengkap,
            $this->managerTeam->nama_lengkap,
            $this->gmdStaff->nama_lengkap,
            $this->ulsStaff->nama_lengkap,
        ];
        $allNames = collect([
            ...$staffNames,
            $this->superAdmin->nama_lengkap,
            $this->scopedAdmin->nama_lengkap,
            $this->manager->nama_lengkap,
        ])->sort()->values()->all();

        $this->exportWithoutDivisionOrUser($this->superAdmin, 'month', 'division');
        $this->assertExportedNames("KPI_Semua_{$month}.xlsx", $allNames);

        $this->exportWithoutDivisionOrUser($this->superAdmin, 'month', 'user', [$this->ulsStaff->role_id]);
        $this->assertExportedNames("KPI_Semua_{$month}.xlsx", $staffNames);

        $this->exportWithoutDivisionOrUser($this->superAdmin, 'year', 'division', [$this->ulsStaff->role_id]);
        $this->assertExportedNames("KPI_Semua_{$year}.xlsx", $staffNames);
    }

    public function test_export_without_division_or_user_stays_within_actor_access(): void
    {
        Excel::fake();
        $month = now()->format('Y-m');
        $year = now()->format('Y');
        $ulsTeam = $this->fixtureUser('uls_team', 'STAFF', $this->uls, $this->manager, [
            'divisi_id' => $this->fixtureDivisi($this->uls)->id,
        ]);
        $this->makeKpi($ulsTeam);
        $this->makeKpi($this->manager);
        $this->resetAccessMemos();

        $areaAdminNames = [
            $this->cooTeam->nama_lengkap,
            $this->scopedAdmin->nama_lengkap,
            $this->ulsStaff->nama_lengkap,
            $ulsTeam->nama_lengkap,
        ];
        $this->exportWithoutDivisionOrUser($this->scopedAdmin, 'month', 'division');
        $this->assertExportedNames("KPI_Semua_{$month}.xlsx", $areaAdminNames);

        $this->exportWithoutDivisionOrUser($this->scopedAdmin, 'year', 'user');
        $this->assertExportedNames("KPI_Semua_{$year}.xlsx", $areaAdminNames);

        $this->exportWithoutDivisionOrUser($this->manager, 'month', 'user');
        $this->assertExportedNames("KPI_Semua_{$month}.xlsx", [
            $this->manager->nama_lengkap,
            $this->managerTeam->nama_lengkap,
            $ulsTeam->nama_lengkap,
        ]);
    }

    public function test_export_lists_all_job_levels_and_keeps_only_matching_visible_users(): void
    {
        Excel::fake();
        $month = now()->format('Y-m');
        $unusedLevel = $this->fixtureRole('KEPALA REGU');
        Livewire::actingAs($this->scopedAdmin);

        Livewire::test(ListKpis::class)
            ->mountAction('export')
            ->assertFormFieldExists('job_level_ids', fn (CheckboxList $field): bool => $field->getLabel() === 'Jabatan'
                && $field->getOptions()[$unusedLevel->id] === 'KEPALA REGU'
                && $field->getOptions()[$this->scopedAdmin->role_id] === 'ADMIN')
            ->fillForm([
                'periode' => 'month',
                'export_by' => 'user',
                'user_id' => $this->ulsStaff->id,
                'bulan' => $month,
            ])
            ->fillForm(['job_level_ids' => [$this->ulsStaff->role_id]])
            ->assertFormFieldExists('user_id', fn (Select $field): bool => $field->getOptions() === [
                $this->cooTeam->id => $this->cooTeam->nama_lengkap,
                $this->ulsStaff->id => $this->ulsStaff->nama_lengkap,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertExportedNames("KPI_UMUM_{$month}_{$this->ulsStaff->nama_lengkap}.xlsx", [$this->ulsStaff->nama_lengkap]);
    }

    public function test_export_rejects_a_user_outside_the_selected_job_levels(): void
    {
        Excel::fake();
        Livewire::actingAs($this->scopedAdmin);

        Livewire::test(ListKpis::class)
            ->callAction('export', [
                'periode' => 'month',
                'export_by' => 'user',
                'user_id' => $this->ulsStaff->id,
                'job_level_ids' => [$this->manager->role_id],
                'bulan' => now()->format('Y-m'),
            ])
            ->assertHasActionErrors(['user_id']);
    }

    public function test_export_sheets_apply_optional_user_constraint(): void
    {
        $month = now()->format('Y-m');
        $year = now()->format('Y');
        $ulsDivisionId = (string) $this->fixtureDivisi($this->uls)->id;
        $expectedAll = [$this->gmdInUlsDivision->nama_lengkap, $this->ulsStaff->nama_lengkap];
        $expectedScoped = [$this->ulsStaff->nama_lengkap];
        $allowed = [$this->ulsStaff->id];

        $names = fn (array $rows): array => collect($rows)->pluck('name')->all();
        $detailNames = fn (array $rows): array => collect($rows)->pluck(1)->unique()->sort()->values()->all();

        $this->assertSame($expectedAll, $names((new KpiPerDivisionSummarySheet($month, $ulsDivisionId))->array()));
        $this->assertSame($expectedScoped, $names((new KpiPerDivisionSummarySheet($month, $ulsDivisionId, null, $allowed))->array()));
        $this->assertSame($expectedAll, $names((new KpiMonthlySummarySheet($year, $ulsDivisionId))->array()));
        $this->assertSame($expectedScoped, $names((new KpiMonthlySummarySheet($year, $ulsDivisionId, null, $allowed))->array()));
        $this->assertSame($expectedAll, $detailNames((new KpiPerDivisionDetailSheet($month, $ulsDivisionId))->array()));
        $this->assertSame($expectedScoped, $detailNames((new KpiPerDivisionDetailSheet($month, $ulsDivisionId, null, $allowed))->array()));
        $this->assertSame($expectedAll, $detailNames((new KpiMonthlyDetailSheet($year, $ulsDivisionId))->array()));
        $this->assertSame($expectedScoped, $detailNames((new KpiMonthlyDetailSheet($year, $ulsDivisionId, null, $allowed))->array()));

        // Batas eksplisit juga berlaku saat userId diminta.
        $this->assertSame([], (new KpiPerDivisionSummarySheet($month, $ulsDivisionId, $this->gmdInUlsDivision->id, $allowed))->array());
    }

    public function test_copy_action_is_limited_to_visible_users_for_area_admin(): void
    {
        $from = now()->format('Y-m');
        $to = now()->addMonth()->format('Y-m');
        $target = now()->addMonth();

        $this->actingAs($this->scopedAdmin);
        Livewire::actingAs($this->scopedAdmin);

        // Mode posisi: posisi dipakai lintas badan usaha, tetapi hanya karyawan terlihat yang disalin.
        Livewire::test(ListKpis::class)
            ->callAction('copy', [
                'copy_mode' => 'position',
                'position' => $this->sharedPosition->id,
                'tanggal1' => $from,
                'tanggal2' => $to,
            ])
            ->assertHasNoActionErrors();

        $this->assertEqualsCanonicalizing(
            [$this->ulsStaff->id, $this->cooTeam->id],
            Kpi::query()->whereYear('date', $target->year)->whereMonth('date', $target->month)->pluck('user_id')->all(),
        );

        // Target di luar cakupan ditolak oleh validasi opsi dan tidak ada KPI yang dibuat.
        Livewire::test(ListKpis::class)
            ->callAction('copy', [
                'copy_mode' => 'individual',
                'source_users' => $this->ulsStaff->id,
                'target_users' => [$this->gmdStaff->id],
                'tanggal1' => $from,
                'tanggal2' => $to,
            ])
            ->assertHasActionErrors(['target_users.0']);

        $this->assertFalse(Kpi::query()
            ->where('user_id', $this->gmdStaff->id)
            ->whereYear('date', $target->year)
            ->whereMonth('date', $target->month)
            ->exists());
    }

    public function test_send_reminder_requires_admin_and_visible_owner(): void
    {
        $this->actingAs($this->scopedAdmin);
        $this->assertTrue($this->invokeResource('canSendReminder', $this->ulsKpi));
        $this->assertTrue($this->invokeResource('canSendReminder', $this->cooTeamKpi));
        $this->assertFalse($this->invokeResource('canSendReminder', $this->gmdKpi));

        $this->actingAs($this->superAdmin);
        $this->assertTrue($this->invokeResource('canSendReminder', $this->gmdKpi));

        $this->actingAs($this->manager);
        $this->assertFalse($this->invokeResource('canSendReminder', $this->managerTeamKpi));
    }

    public function test_checklist_user_picker_and_user_id_are_scoped_for_area_admin(): void
    {
        $this->actingAs($this->scopedAdmin);
        Livewire::actingAs($this->scopedAdmin);

        $component = Livewire::test(ChecklistKPI::class)
            ->assertSeeHtml('for="checklist-user"')
            ->assertSee('Tugas ojan');

        // Searchable selects keep option labels out of the initial HTML in Filament 5.
        $userOptions = collect($component->instance()->getSchema('filtersForm')->getFlatFields(withHidden: true))
            ->first(fn ($field): bool => $field instanceof Select && $field->getName() === 'user_id')
            ->getOptions();
        $this->assertContains($this->ulsStaff->nama_lengkap, $userOptions);
        $this->assertContains($this->cooTeam->nama_lengkap, $userOptions);
        $this->assertNotContains($this->gmdStaff->nama_lengkap, $userOptions);

        $component->set('user_id', $this->ulsStaff->id)
            ->assertSee('Tugas uls_staff')
            ->assertDontSee('Tugas ojan');

        // user_id di luar cakupan (diubah dari klien) kembali ke diri sendiri.
        $component->set('user_id', $this->gmdStaff->id)
            ->assertSet('user_id', null)
            ->assertDontSee('Tugas gmd_staff')
            ->assertSee('Tugas ojan');
    }

    public function test_checklist_blocks_staff_from_reading_other_users(): void
    {
        $this->actingAs($this->cooStaff);
        Livewire::actingAs($this->cooStaff);

        Livewire::test(ChecklistKPI::class)
            ->assertDontSeeHtml('for="checklist-user"')
            ->set('user_id', $this->ulsStaff->id)
            ->assertSet('user_id', null)
            ->assertDontSee('Tugas uls_staff')
            ->assertSee('Tugas coo_staff');

        // Atasan dengan tim tetap bisa memilih anggota timnya.
        $this->actingAs($this->manager);
        Livewire::actingAs($this->manager);

        Livewire::test(ChecklistKPI::class)
            ->assertSeeHtml('for="checklist-user"')
            ->set('user_id', $this->managerTeam->id)
            ->assertSee('Tugas gmd_manager_team');
    }

    public function test_checklist_mutations_are_limited_to_viewable_owners(): void
    {
        $foreignDetail = $this->ulsKpi->kpi_detail()->firstOrFail();
        $foreignExtra = $this->makeExtraTask($foreignDetail);

        $this->actingAs($this->cooStaff);
        Livewire::actingAs($this->cooStaff);

        Livewire::test(ChecklistKPI::class)->call('changeKpiStatus', $foreignDetail->id, 'monthly')->assertForbidden();
        Livewire::test(ChecklistKPI::class)->call('openUpdateModal', $foreignDetail->id)->assertForbidden();
        Livewire::test(ChecklistKPI::class)->call('openExtraTaskModal', $foreignDetail->id)->assertForbidden();
        Livewire::test(ChecklistKPI::class)->call('deleteExtraTask', $foreignExtra->id)->assertForbidden();
        Livewire::test(ChecklistKPI::class)
            ->set('parent_id', $foreignDetail->id)
            ->set('description', 'Disusupkan')
            ->set('count_type', 'NON')
            ->call('submitExtraTask')
            ->assertForbidden();

        $this->assertNull($foreignDetail->fresh()->value_result);
        $this->assertNotNull($foreignExtra->fresh());
        $this->assertSame(1, KpiDetail::query()->where('parent_id', $foreignDetail->id)->count());

        // Detail milik sendiri tetap bisa diubah.
        $ownDetail = $this->cooStaffKpi->kpi_detail()->firstOrFail();
        Livewire::test(ChecklistKPI::class)->call('changeKpiStatus', $ownDetail->id, 'monthly')->assertOk();
        $this->assertEquals(1, $ownDetail->fresh()->value_result);
    }

    public function test_checklist_area_admin_can_edit_in_scope_details_past_lock_but_not_outside_scope(): void
    {
        $lockedDetail = $this->makeKpi($this->ulsStaff, '2020-01-15')->kpi_detail()->firstOrFail();
        $outsideDetail = $this->gmdKpi->kpi_detail()->firstOrFail();

        $this->actingAs($this->scopedAdmin);
        Livewire::actingAs($this->scopedAdmin);

        Livewire::test(ChecklistKPI::class)->call('changeKpiStatus', $lockedDetail->id, 'monthly')->assertOk();
        $this->assertEquals(1, $lockedDetail->fresh()->value_result);

        Livewire::test(ChecklistKPI::class)->call('changeKpiStatus', $outsideDetail->id, 'monthly')->assertForbidden();
        $this->assertNull($outsideDetail->fresh()->value_result);
    }

    public function test_team_leader_can_edit_team_kpi_and_checklist_but_not_outside_team(): void
    {
        $teamLeader = $this->fixtureUser('team_leader', 'TEAM LEADER', $this->gmd);
        $member = $this->fixtureUser('team_leader_member', 'STAFF', $this->gmd, $teamLeader);
        $this->resetAccessMemos();

        $memberDetail = $this->makeKpi($member)->kpi_detail()->firstOrFail();
        $outsideDetail = $this->gmdKpi->kpi_detail()->firstOrFail();

        // Menu KPI / API: TEAM LEADER mengelola KPI anggota timnya seperti MANAGER/COORDINATOR.
        $this->assertTrue(Gate::forUser($teamLeader)->allows('update', $memberDetail->kpi));
        $this->assertFalse(Gate::forUser($teamLeader)->allows('update', $outsideDetail->kpi));

        Sanctum::actingAs($teamLeader);
        $this->putJson('/api/v1/kpis/'.$memberDetail->kpi_id, ['percentage' => 80])->assertOk();
        $this->putJson('/api/v1/kpis/'.$outsideDetail->kpi_id, ['percentage' => 80])->assertForbidden();

        $this->actingAs($teamLeader);
        Livewire::actingAs($teamLeader);

        // Checklist dashboard: atasan mengisi checklist anggota timnya.
        Livewire::test(ChecklistKPI::class)
            ->set('user_id', $member->id)
            ->assertSee('Tugas team_leader_member')
            ->assertSeeHtml("changeKpiStatus('{$memberDetail->id}', 'monthly')")
            ->call('changeKpiStatus', $memberDetail->id, 'monthly')
            ->assertOk();
        $this->assertEquals(1, $memberDetail->fresh()->value_result);

        Livewire::test(ChecklistKPI::class)->call('changeKpiStatus', $outsideDetail->id, 'monthly')->assertForbidden();
        $this->assertNull($outsideDetail->fresh()->value_result);
    }

    public function test_delete_extra_task_keeps_kpi_description_shared_with_other_details(): void
    {
        $gmdDetail = $this->gmdKpi->kpi_detail()->with('kpi_description')->firstOrFail();
        $sharedDescriptionId = $gmdDetail->kpi_description_id;
        $ownDetail = $this->cooStaffKpi->kpi_detail()->firstOrFail();

        // Staf COO menempelkan deskripsi milik KPI karyawan GMD ke ekstra task KPI-nya sendiri lewat API.
        Sanctum::actingAs($this->cooStaff);
        $extraId = $this->postJson('/api/v1/kpis/'.$this->cooStaffKpi->id.'/details', [
            'kpi_description_id' => $sharedDescriptionId,
            'parent_id' => $ownDetail->id,
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->cooStaff);
        Livewire::actingAs($this->cooStaff);
        Livewire::test(ChecklistKPI::class)->call('deleteExtraTask', $extraId)->assertOk();

        // Ekstra task terhapus, tetapi deskripsi master yang dipakai karyawan lain tetap ada.
        $this->assertSoftDeleted('kpi_details', ['id' => $extraId]);
        $this->assertNotSoftDeleted('kpi_descriptions', ['id' => $sharedDescriptionId]);
        $this->assertSame('Tugas gmd_staff', $gmdDetail->fresh()->kpi_description?->description);

        // Deskripsi yang hanya dipakai ekstra task itu sendiri tetap ikut dihapus (perilaku lama).
        $privateDescription = KpiDescription::query()->create([
            'kpi_category_id' => 3,
            'description' => 'Ekstra pribadi',
            'is_negative' => false,
        ]);
        $privateExtra = KpiDetail::query()->create([
            'kpi_id' => $ownDetail->kpi_id,
            'parent_id' => $ownDetail->id,
            'kpi_description_id' => $privateDescription->id,
            'count_type' => 'NON',
            'is_extra_task' => 1,
        ]);

        Livewire::test(ChecklistKPI::class)->call('deleteExtraTask', $privateExtra->id)->assertOk();

        $this->assertSoftDeleted('kpi_details', ['id' => $privateExtra->id]);
        $this->assertSoftDeleted('kpi_descriptions', ['id' => $privateDescription->id]);
    }

    public function test_list_page_reuses_eager_loaded_owner_for_scope_checks(): void
    {
        $owners = [$this->ulsStaff->id, $this->cooTeam->id];
        foreach (range(1, 4) as $i) {
            $staff = $this->fixtureUser("uls_extra_{$i}", 'STAFF', $this->uls);
            $this->makeKpi($staff);
            $owners[] = $staff->id;
        }

        $this->actingAs($this->scopedAdmin);
        Livewire::actingAs($this->scopedAdmin);
        $this->resetAccessMemos();

        $areaLookups = 0;
        DB::listen(function (QueryExecuted $query) use (&$areaLookups, $owners): void {
            if (preg_match('/select\s+["`]?area_id["`]?\s+from\s+["`]?users["`]?/i', $query->sql)
                && in_array((int) ($query->bindings[0] ?? 0), $owners, true)) {
                $areaLookups++;
            }
        });

        Livewire::test(ListKpis::class)
            ->loadTable()
            ->assertCanSeeTableRecords(Kpi::query()->whereIn('user_id', $owners)->get())
            ->assertSeeText('Kirim Pengingat');

        // Policy (view/edit) dan send_reminder memakai relasi user yang sudah dimuat: tanpa query area per baris.
        $this->assertSame(0, $areaLookups);
    }

    private function makeKpi(User $owner, ?string $date = null): Kpi
    {
        $description = KpiDescription::query()->create([
            'kpi_category_id' => 3,
            'description' => 'Tugas '.$owner->username,
            'is_negative' => false,
        ]);

        $kpi = Kpi::query()->create([
            'user_id' => $owner->id,
            'kpi_category_id' => 3,
            'kpi_type_id' => 3,
            'date' => $date ?? now()->startOfMonth()->addDays(2)->toDateString(),
            'percentage' => 100,
        ]);

        $kpi->kpi_detail()->create([
            'kpi_description_id' => $description->id,
            'count_type' => 'NON',
        ]);

        return $kpi;
    }

    /**
     * @param  list<int>  $jobLevelIds
     */
    private function exportWithoutDivisionOrUser(User $actor, string $periode, string $exportBy, array $jobLevelIds = []): void
    {
        $this->resetAccessMemos();
        $this->actingAs($actor);
        Livewire::actingAs($actor);

        Livewire::test(ListKpis::class)
            ->callAction('export', [
                'periode' => $periode,
                'export_by' => $exportBy,
                'job_level_ids' => $jobLevelIds,
                'bulan' => now()->format('Y-m'),
                'tahun' => now()->format('Y'),
            ])
            ->assertHasNoActionErrors();
    }

    /**
     * @param  list<string>  $expectedNames
     */
    private function assertExportedNames(string $filename, array $expectedNames): void
    {
        Excel::assertDownloaded($filename, function (KpiMonthlyExport|KpiPerDivisionExport $export) use ($expectedNames): bool {
            [$summary, $detail] = $export->sheets();

            $this->assertSame($expectedNames, collect($summary->array())->pluck('name')->all());
            $this->assertSame($expectedNames, collect($detail->array())->pluck(1)->unique()->sort()->values()->all());

            return true;
        });
    }

    private function makeExtraTask(KpiDetail $parent): KpiDetail
    {
        return KpiDetail::query()->create([
            'kpi_id' => $parent->kpi_id,
            'parent_id' => $parent->id,
            'kpi_description_id' => $parent->kpi_description_id,
            'count_type' => 'NON',
            'is_extra_task' => 1,
        ]);
    }

    public function test_table_filters_narrow_wrongly_assigned_kpis_for_bulk_delete(): void
    {
        $cashier = Position::query()->create(['name' => 'CASHIER']);
        $this->cooStaff->update(['position_id' => $cashier->id]);
        $oldPeriod = now()->subMonthsNoOverflow(2)->startOfMonth()->addDays(2);
        $oldUlsKpi = $this->makeKpi($this->ulsStaff, $oldPeriod->toDateString());

        $this->actingAs($this->superAdmin);
        Livewire::actingAs($this->superAdmin);

        // Per posisi: semua KPI pemegang posisi SALES, lintas periode.
        Livewire::test(ListKpis::class)
            ->loadTable()
            ->filterTable('position', [$this->sharedPosition->id])
            ->assertCanSeeTableRecords([$this->ulsKpi, $oldUlsKpi, $this->gmdKpi, $this->cooTeamKpi])
            ->assertCanNotSeeTableRecords([$this->cooStaffKpi, $this->ownKpi, $this->managerTeamKpi]);

        // Per karyawan (boleh lebih dari satu).
        Livewire::test(ListKpis::class)
            ->loadTable()
            ->filterTable('user', [$this->ulsStaff->id, $this->cooStaff->id])
            ->assertCanSeeTableRecords([$this->ulsKpi, $oldUlsKpi, $this->cooStaffKpi])
            ->assertCanNotSeeTableRecords([$this->gmdKpi, $this->cooTeamKpi]);

        // Posisi + periode, lalu hapus massal hanya yang tersaring.
        Livewire::test(ListKpis::class)
            ->loadTable()
            ->filterTable('position', [$this->sharedPosition->id])
            ->filterTable('period', $oldPeriod->format('Y-m'))
            ->assertCanSeeTableRecords([$oldUlsKpi])
            ->assertCanNotSeeTableRecords([$this->ulsKpi, $this->gmdKpi, $this->cooTeamKpi])
            ->callTableBulkAction('delete', [$oldUlsKpi]);

        $this->assertSoftDeleted($oldUlsKpi);
        $this->assertNotSoftDeleted($this->ulsKpi);
    }

    public function test_table_filter_options_only_cover_kpis_listed_for_the_actor(): void
    {
        $cashier = Position::query()->create(['name' => 'CASHIER']);
        $this->cooStaff->update(['position_id' => $cashier->id]);
        $oldPeriod = now()->subMonthsNoOverflow(2)->startOfMonth()->addDays(2);
        $this->makeKpi($this->gmdStaff, $oldPeriod->toDateString());
        $current = now()->format('Y-m');

        $this->actingAs($this->superAdmin);
        $this->assertSame(
            [$cashier->id => 'CASHIER', $this->sharedPosition->id => 'SALES'],
            $this->invokeResource('positionFilterOptions'),
        );
        $this->assertSame([$current, $oldPeriod->format('Y-m')], array_keys($this->invokeResource('periodFilterOptions')));

        // Admin badan usaha tertentu: posisi/periode/karyawan di luar cakupannya tidak muncul sebagai opsi.
        $this->actingAs($this->scopedAdmin);
        Livewire::actingAs($this->scopedAdmin);
        $this->assertSame([$this->sharedPosition->id => 'SALES'], $this->invokeResource('positionFilterOptions'));
        $this->assertSame([$current], array_keys($this->invokeResource('periodFilterOptions')));

        // Nilai filter di luar cakupan tidak membuka KPI di luar cakupan.
        Livewire::test(ListKpis::class)
            ->loadTable()
            ->filterTable('position', [$cashier->id])
            ->assertCanNotSeeTableRecords([$this->cooStaffKpi])
            ->removeTableFilters()
            ->filterTable('user', [$this->gmdStaff->id])
            ->assertCanNotSeeTableRecords([$this->gmdKpi]);
    }

    public function test_supervisor_filter_covers_all_levels_below_the_supervisor(): void
    {
        // gmd_manager -> gmd_manager_team -> gmd_staff -> uls_staff (tiga tingkat di bawah manager).
        $this->gmdStaff->update(['approval_id' => $this->managerTeam->id]);
        $this->ulsStaff->update(['approval_id' => $this->gmdStaff->id]);
        // Approval line melingkar tidak membuat penelusuran berulang tanpa henti.
        $this->manager->update(['approval_id' => $this->ulsStaff->id]);
        $managerKpi = $this->makeKpi($this->manager);
        $this->resetAccessMemos();

        $this->actingAs($this->superAdmin);
        Livewire::actingAs($this->superAdmin);

        $options = $this->invokeResource('supervisorFilterOptions');
        $this->assertArrayHasKey($this->manager->id, $options);
        $this->assertArrayHasKey($this->scopedAdmin->id, $options);
        $this->assertArrayNotHasKey($this->cooStaff->id, $options);

        Livewire::test(ListKpis::class)
            ->loadTable()
            ->filterTable('supervisor', $this->manager->id)
            ->assertCanSeeTableRecords([$this->managerTeamKpi, $this->gmdKpi, $this->ulsKpi])
            ->assertCanNotSeeTableRecords([$managerKpi, $this->cooTeamKpi, $this->cooStaffKpi, $this->ownKpi])
            ->removeTableFilters()
            ->filterTable('supervisor', $this->gmdStaff->id)
            ->assertCanSeeTableRecords([$this->ulsKpi, $managerKpi, $this->managerTeamKpi])
            ->assertCanNotSeeTableRecords([$this->gmdKpi, $this->cooTeamKpi]);

        // Admin badan usaha tertentu: filter atasan tidak membuka KPI di luar cakupannya.
        $this->actingAs($this->scopedAdmin);
        Livewire::actingAs($this->scopedAdmin);

        Livewire::test(ListKpis::class)
            ->loadTable()
            ->filterTable('supervisor', $this->manager->id)
            ->assertCanSeeTableRecords([$this->ulsKpi])
            ->assertCanNotSeeTableRecords([$this->managerTeamKpi, $this->gmdKpi]);
    }

    private function invokeListKpis(string $method): mixed
    {
        return (new ReflectionMethod(ListKpis::class, $method))->invoke(null);
    }

    private function invokeResource(string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod(KpiResource::class, $method))->invoke(null, ...$arguments);
    }
}
