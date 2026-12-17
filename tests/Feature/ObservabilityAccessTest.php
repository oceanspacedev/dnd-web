<?php

namespace Tests\Feature;

use App\Models\JobLevel;
use App\Models\User;
use App\Services\AccessRoleService;
use App\Services\DataAccessService;
use App\Support\ObservabilityAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ObservabilityAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DataAccessService::clearMemo();
    }

    public function test_guests_cannot_access_horizon_or_log_viewer(): void
    {
        $this->assertFalse(ObservabilityAccess::allowed(null));
        $this->assertSame('horizon', config('horizon.path'));
        $this->assertSame('log-viewer', config('log-viewer.route_path'));
        $this->assertTrue(Gate::has('viewLogViewer'));
        $this->assertTrue(Gate::has('viewHorizon'));
    }

    public function test_filament_items_are_horizon_and_log_viewer_without_nav_group(): void
    {
        $items = ObservabilityAccess::filamentNavigationItems();

        $this->assertCount(2, $items);
        $this->assertSame('Horizon', $items[0]->getLabel());
        $this->assertSame('Log Viewer', $items[1]->getLabel());
        $this->assertNull($items[0]->getGroup());
        $this->assertNull($items[1]->getGroup());
        $this->assertStringContainsString('/horizon', $items[0]->getUrl());
        $this->assertStringContainsString('/log-viewer', $items[1]->getUrl());
    }

    public function test_permission_names_match_the_shared_standard(): void
    {
        $this->assertSame(
            ['View:Horizon', 'View:LogViewer', 'Download:LogViewer', 'Delete:LogViewer'],
            array_keys(ObservabilityAccess::shieldPermissions()),
        );
    }

    public function test_global_admin_can_use_every_tool_and_others_none(): void
    {
        $admin = $this->userWithRole('ADMIN', 'admin-obs');
        $staff = $this->userWithRole('STAFF', 'staff-obs');

        $this->assertTrue(ObservabilityAccess::allowed($admin));
        $this->assertTrue(ObservabilityAccess::canViewHorizon($admin));
        $this->assertTrue(ObservabilityAccess::canViewLogViewer($admin));
        $this->assertTrue(ObservabilityAccess::canDownloadLogs($admin));
        $this->assertTrue(ObservabilityAccess::canDeleteLogs($admin));

        $this->assertFalse(ObservabilityAccess::allowed($staff));
        $this->assertFalse(ObservabilityAccess::canDownloadLogs($staff));
        $this->assertFalse(ObservabilityAccess::canDeleteLogs($staff));

        foreach (['viewHorizon', 'viewLogViewer', 'downloadLogFile', 'downloadLogFolder', 'deleteLogFile', 'deleteLogFolder'] as $ability) {
            $this->assertTrue(Gate::forUser($admin)->allows($ability), $ability);
            $this->assertFalse(Gate::forUser($staff)->allows($ability), $ability);
        }
    }

    public function test_global_admin_without_the_permission_is_refused(): void
    {
        $admin = $this->userWithRole('ADMIN', 'admin-obs');
        $super = Role::findByName(User::superAdminRoleName(), 'web');

        $super->revokePermissionTo(ObservabilityAccess::VIEW_HORIZON);
        $admin = $admin->fresh();

        $this->assertTrue(DataAccessService::hasGlobalAccess($admin));
        $this->assertFalse(ObservabilityAccess::canViewHorizon($admin));
        $this->assertFalse(Gate::forUser($admin)->allows('viewHorizon'));
        $this->actingAs($admin)->get('/horizon')->assertForbidden();
        // Hanya Log Viewer: tetap diizinkan, dan tautan Horizon hilang dari sidebar.
        $this->assertTrue(ObservabilityAccess::allowed($admin));
        $this->assertTrue(ObservabilityAccess::canDeleteLogs($admin));
        $this->actingAs($admin)->get('/admin')
            ->assertOk()
            ->assertDontSee('href="'.url('/horizon').'"', false)
            ->assertSee('href="'.url('/log-viewer').'"', false);

        // Unduh dan hapus butuh permission-nya sendiri, dan juga permission lihat.
        $super->revokePermissionTo(ObservabilityAccess::DOWNLOAD_LOGS);
        $admin = $admin->fresh();
        $this->assertTrue(ObservabilityAccess::canViewLogViewer($admin));
        $this->assertFalse(ObservabilityAccess::canDownloadLogs($admin));
        $this->assertFalse(Gate::forUser($admin)->allows('downloadLogFile'));
        $this->assertTrue(ObservabilityAccess::canDeleteLogs($admin));

        $super->revokePermissionTo(ObservabilityAccess::VIEW_LOG_VIEWER);
        $admin = $admin->fresh();
        $this->assertFalse(ObservabilityAccess::canViewLogViewer($admin));
        $this->assertFalse(ObservabilityAccess::canDeleteLogs($admin));
        $this->assertFalse(ObservabilityAccess::allowed($admin));

        $super->givePermissionTo(ObservabilityAccess::VIEW_HORIZON);
        $admin = $admin->fresh();
        $this->assertTrue(ObservabilityAccess::canViewHorizon($admin));
        $this->actingAs($admin)->get('/horizon')->assertOk();
    }

    public function test_the_permission_without_global_data_access_is_refused(): void
    {
        $permissions = array_keys(ObservabilityAccess::shieldPermissions());

        // Peran buatan sendiri yang memegang semua permission, dipasang ke karyawan biasa.
        $staff = $this->userWithRole('STAFF', 'staff-obs');
        $staff->assignRole(Role::create(['name' => 'Auditor', 'guard_name' => 'web'])->givePermissionTo($permissions));

        // Admin badan usaha yang perannya dicentang semua di halaman Peran.
        $scoped = $this->userWithRole('ADMIN', 'scoped-obs', User::DATA_ACCESS_SELECTED);
        Role::findByName(AccessRoleService::AREA_ADMIN, 'web')->givePermissionTo($permissions);

        foreach ([$staff->fresh(), $scoped->fresh()] as $user) {
            $this->assertTrue($user->holdsPermission(ObservabilityAccess::VIEW_HORIZON), $user->username);
            $this->assertFalse(DataAccessService::hasGlobalAccess($user), $user->username);
            $this->assertFalse(ObservabilityAccess::allowed($user), $user->username);
            $this->assertFalse(ObservabilityAccess::canDownloadLogs($user), $user->username);
            $this->assertFalse(ObservabilityAccess::canDeleteLogs($user), $user->username);
            $this->actingAs($user)->get('/horizon')->assertForbidden();
        }
    }

    public function test_horizon_over_http_follows_global_data_access(): void
    {
        $this->get('/horizon')->assertForbidden();

        $this->actingAs($this->userWithRole('ADMIN', 'admin-obs'))->get('/horizon')->assertOk();
        $this->actingAs($this->userWithRole('STAFF', 'staff-obs'))->get('/horizon')->assertForbidden();
    }

    public function test_admin_sidebar_footer_shows_links_only_to_allowed_users(): void
    {
        $horizon = 'href="'.url('/horizon').'"';
        $logViewer = 'href="'.url('/log-viewer').'"';

        $this->actingAs($this->userWithRole('ADMIN', 'admin-obs'))
            ->get('/admin')
            ->assertOk()
            ->assertSee($horizon, false)
            ->assertSee($logViewer, false)
            ->assertDontSee('Observability');

        $this->actingAs($this->userWithRole('STAFF', 'staff-obs'))
            ->get('/admin')
            ->assertOk()
            ->assertDontSee($horizon, false)
            ->assertDontSee($logViewer, false);
    }

    private function userWithRole(string $roleName, string $username, string $dataAccess = User::DATA_ACCESS_ALL): User
    {
        $role = JobLevel::query()->firstOrCreate(['name' => $roleName]);

        return User::query()->create([
            'nama_lengkap' => $roleName.' User',
            'username' => $username,
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'area_id' => 1,
            'divisi_id' => 1,
            'data_access' => $dataAccess,
            'wn' => false,
            'wr' => false,
            'mn' => false,
            'mr' => false,
        ]);
    }
}
