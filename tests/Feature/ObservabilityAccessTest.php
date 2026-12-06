<?php

namespace Tests\Feature;

use App\Models\JobLevel;
use App\Models\User;
use App\Support\ObservabilityAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class ObservabilityAccessTest extends TestCase
{
    use RefreshDatabase;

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

    private function userWithRole(string $roleName, string $username): User
    {
        $role = JobLevel::query()->create(['name' => $roleName]);

        return User::query()->create([
            'nama_lengkap' => $roleName.' User',
            'username' => $username,
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'area_id' => 1,
            'divisi_id' => 1,
            'wn' => false,
            'wr' => false,
            'mn' => false,
            'mr' => false,
        ]);
    }
}
