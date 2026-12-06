<?php

namespace Tests\Feature\AccessRoles;

use App\Filament\Resources\JobLevels\JobLevelResource;
use App\Models\Area;
use App\Models\JobLevel;
use App\Models\User;
use App\Policies\RolePolicy;
use App\Services\AccessRoleService;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ListRoles;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesDataAccessFixtures;
use Tests\TestCase;

class ShieldRolesPageTest extends TestCase
{
    use CreatesDataAccessFixtures;
    use RefreshDatabase;

    private Area $home;

    private User $super;

    private User $scoped;

    private User $staff;

    private Role $superRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetAccessMemos();
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->home = $this->fixtureArea('COO');
        $this->super = $this->fixtureGlobalAdmin('super', $this->home);
        $this->scoped = $this->fixtureScopedAdmin('scoped', $this->home, [$this->home]);
        $this->staff = $this->fixtureUser('staff', 'STAFF', $this->home);
        $this->superRole = Role::query()->where('name', AccessRoleService::SUPER_ADMIN)->firstOrFail();
    }

    protected function tearDown(): void
    {
        $this->resetAccessMemos();

        parent::tearDown();
    }

    public function test_shield_and_jabatan_resources_are_both_registered_on_their_own_urls(): void
    {
        $resources = Filament::getPanel('admin')->getResources();

        $this->assertContains(RoleResource::class, $resources, 'Shield melewatkan RoleResource miliknya.');
        $this->assertContains(JobLevelResource::class, $resources);

        $this->assertSame(Role::class, RoleResource::getModel());
        $this->assertSame(JobLevel::class, JobLevelResource::getModel());

        $this->assertSame('shield/roles', RoleResource::getSlug());
        $this->assertSame('roles', JobLevelResource::getSlug());
        $this->assertStringEndsWith('/admin/shield/roles', RoleResource::getUrl('index'));
        $this->assertStringEndsWith('/admin/roles', JobLevelResource::getUrl('index'));

        $this->assertSame('Peran', RoleResource::getNavigationLabel());
        $this->assertSame('Jabatan', JobLevelResource::getNavigationLabel());
        $this->assertSame(JobLevelResource::getNavigationGroup(), RoleResource::getNavigationGroup());
    }

    public function test_role_policy_is_the_hand_written_one(): void
    {
        $this->assertInstanceOf(RolePolicy::class, Gate::getPolicyFor(Role::class));
        $this->assertInstanceOf(RolePolicy::class, Gate::getPolicyFor($this->superRole));
    }

    public function test_only_the_super_role_reaches_the_shield_roles_pages(): void
    {
        $custom = Role::query()->create(['name' => 'Auditor', 'guard_name' => 'web']);

        $urls = [
            '/admin/shield/roles',
            '/admin/shield/roles/create',
            "/admin/shield/roles/{$custom->id}",
            "/admin/shield/roles/{$custom->id}/edit",
            "/admin/shield/roles/{$this->superRole->id}/edit",
        ];

        foreach ([$this->staff, $this->scoped] as $user) {
            $this->assertFalse($user->hasRole(AccessRoleService::SUPER_ADMIN));

            foreach ($urls as $url) {
                $this->actingAs($user)->get($url)->assertForbidden();
            }
        }

        $this->assertTrue($this->super->hasRole(AccessRoleService::SUPER_ADMIN));

        foreach ($urls as $url) {
            $this->actingAs($this->super)->get($url)->assertOk();
        }
    }

    public function test_the_jabatan_page_still_works_next_to_the_shield_page(): void
    {
        $this->actingAs($this->super)->get('/admin/roles')
            ->assertOk()
            ->assertSee('Jabatan')
            ->assertSee('STAFF');

        $this->actingAs($this->super)->get('/admin/shield/roles')
            ->assertOk()
            ->assertSee('Peran')
            ->assertSee(AccessRoleService::AREA_ADMIN);

        $this->actingAs($this->staff)->get('/admin/roles')->assertForbidden();
    }

    public function test_every_role_ability_is_closed_to_everyone_but_the_super_role(): void
    {
        $custom = Role::query()->create(['name' => 'Auditor', 'guard_name' => 'web']);

        $withoutModel = ['viewAny', 'create', 'restoreAny', 'reorder'];
        $withModel = ['view', 'update', 'delete', 'restore', 'forceDelete', 'replicate'];

        foreach ([$this->staff, $this->scoped] as $user) {
            foreach ([...$withoutModel, 'deleteAny', 'forceDeleteAny'] as $ability) {
                $this->assertFalse(Gate::forUser($user)->allows($ability, Role::class), "{$user->username} {$ability}");
            }

            foreach ($withModel as $ability) {
                $this->assertFalse(Gate::forUser($user)->allows($ability, $custom), "{$user->username} {$ability}");
            }
        }

        foreach ($withoutModel as $ability) {
            $this->assertTrue(Gate::forUser($this->super)->allows($ability, Role::class), $ability);
        }

        foreach ($withModel as $ability) {
            $this->assertTrue(Gate::forUser($this->super)->allows($ability, $custom), $ability);
        }

        $this->actingAs($this->staff);
        $this->assertFalse(RoleResource::canAccess());
        $this->assertFalse(RoleResource::canCreate());

        $this->actingAs($this->super);
        $this->assertTrue(RoleResource::canAccess());
        $this->assertTrue(RoleResource::canCreate());
    }

    public function test_the_two_projected_roles_cannot_be_deleted(): void
    {
        $custom = Role::query()->create(['name' => 'Auditor', 'guard_name' => 'web']);
        $areaRole = Role::query()->where('name', AccessRoleService::AREA_ADMIN)->firstOrFail();

        $gate = Gate::forUser($this->super);

        $this->assertFalse($gate->allows('delete', $this->superRole));
        $this->assertFalse($gate->allows('delete', $areaRole));
        $this->assertFalse($gate->allows('forceDelete', $this->superRole));
        $this->assertTrue($gate->allows('delete', $custom));
        // Hapus massal tidak memeriksa role satu per satu, jadi dimatikan.
        $this->assertFalse($gate->allows('deleteAny', Role::class));
        $this->assertFalse($gate->allows('forceDeleteAny', Role::class));

        $this->actingAs($this->super);

        Livewire::test(ListRoles::class)
            ->assertTableActionHidden(DeleteAction::class, $this->superRole)
            ->assertTableActionHidden(DeleteAction::class, $areaRole)
            ->assertTableActionVisible(DeleteAction::class, $custom);

        Livewire::test(EditRole::class, ['record' => $this->superRole->getKey()])
            ->assertActionHidden(DeleteAction::class);
    }

    public function test_saving_a_role_on_the_page_changes_no_access(): void
    {
        $this->actingAs($this->super);

        $areaRole = Role::query()->where('name', AccessRoleService::AREA_ADMIN)->firstOrFail();

        // Semua permission dicentang untuk Admin Badan Usaha.
        Livewire::test(EditRole::class, ['record' => $areaRole->getKey()])
            ->set('data.select_all', true)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertGreaterThan(0, $areaRole->permissions()->count());

        // Admin badan usaha tetap tidak boleh membuka master data maupun halaman Peran.
        $scoped = $this->scoped->refresh();
        $this->assertFalse(Gate::forUser($scoped)->allows('viewAny', JobLevel::class));
        $this->assertFalse(Gate::forUser($scoped)->allows('viewAny', Role::class));
        $this->actingAs($scoped)->get('/admin/shield/roles')->assertForbidden();
        $this->actingAs($scoped)->get('/admin/roles')->assertForbidden();
    }
}
