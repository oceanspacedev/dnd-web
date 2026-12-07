<?php

namespace Tests\Feature;

use App\Filament\Resources\TeamMembers\Pages\EditTeamMember;
use App\Filament\Resources\TeamMembers\Pages\ListTeamMembers;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\Area;
use App\Models\User;
use App\Policies\AttendancePolicy;
use App\Services\AccessRoleService;
use App\Services\DataAccessService;
use App\Support\AuditedImpersonateManager;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\Facades\Impersonation;
use Tests\Concerns\CreatesDataAccessFixtures;
use Tests\TestCase;

class UserImpersonationTest extends TestCase
{
    use CreatesDataAccessFixtures;
    use RefreshDatabase;

    private Area $home;

    private Area $other;

    private User $super;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetAccessMemos();
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->home = $this->fixtureArea('COO');
        $this->other = $this->fixtureArea('ULS');
        $this->super = $this->fixtureGlobalAdmin('super_admin', $this->home);
        $this->staff = $this->fixtureUser('staff_home', 'STAFF', $this->home);
    }

    protected function tearDown(): void
    {
        $this->resetAccessMemos();

        parent::tearDown();
    }

    public function test_the_package_manager_is_the_audited_one(): void
    {
        $this->assertInstanceOf(AuditedImpersonateManager::class, Impersonation::getFacadeRoot());
    }

    public function test_texts_are_the_shared_ones_in_indonesian_and_english(): void
    {
        $this->assertSame('id', config('app.locale'));

        app()->setLocale('id');
        $this->assertSame('Masuk sebagai', __('filament-impersonate::action.label'));
        $this->assertSame('Kembali ke akun saya', __('filament-impersonate::banner.leave'));

        app()->setLocale('en');
        $this->assertSame('Sign in as', __('filament-impersonate::action.label'));
        $this->assertSame('Back to my account', __('filament-impersonate::banner.leave'));
    }

    public function test_only_accounts_with_global_access_may_impersonate(): void
    {
        $this->assertTrue($this->super->canImpersonate());
        $this->assertFalse($this->fixtureScopedAdmin('scoped_admin', $this->home, [$this->home])->canImpersonate());
        $this->assertFalse($this->fixtureUser('manager_home', 'MANAGER', $this->home)->canImpersonate());
        $this->assertFalse($this->staff->canImpersonate());
    }

    public function test_global_access_alone_is_not_enough_without_the_permission(): void
    {
        $superRole = Role::findByName(User::superAdminRoleName(), 'web');
        $this->assertTrue($superRole->hasPermissionTo(User::IMPERSONATE_PERMISSION));

        $superRole->revokePermissionTo(User::IMPERSONATE_PERMISSION);
        $super = $this->super->fresh();

        $this->assertTrue(DataAccessService::hasGlobalAccess($super));
        $this->assertFalse($super->canImpersonate());

        $this->actingAs($super);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$this->staff])
            ->assertActionHidden(TestAction::make('impersonate')->table($this->staff))
            ->mountAction(TestAction::make('impersonate')->table($this->staff))
            ->assertActionNotMounted()
            ->call('callMountedAction');

        Livewire::test(EditUser::class, ['record' => $this->staff->getRouteKey()])
            ->assertActionHidden('impersonate')
            ->mountAction('impersonate')
            ->assertActionNotMounted()
            ->call('callMountedAction');

        $this->assertFalse((new Impersonate('impersonate'))->impersonate($this->staff->fresh()));
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($super->getKey(), Filament::auth()->id());

        $superRole->givePermissionTo(User::IMPERSONATE_PERMISSION);
        $this->assertTrue($super->fresh()->canImpersonate());
    }

    public function test_the_permission_alone_is_not_enough_without_global_access(): void
    {
        // Admin badan usaha yang perannya dicentang di halaman Peran, dan karyawan dengan peran buatan sendiri.
        Role::findByName(AccessRoleService::AREA_ADMIN, 'web')->givePermissionTo(User::IMPERSONATE_PERMISSION);
        $scoped = $this->fixtureScopedAdmin('scoped_admin', $this->home, [$this->home]);
        $manager = $this->fixtureUser('manager_home', 'MANAGER', $this->home);
        $manager->assignRole(Role::create(['name' => 'Auditor', 'guard_name' => 'web'])->givePermissionTo(User::IMPERSONATE_PERMISSION));

        foreach ([$scoped->fresh(), $manager->fresh()] as $actor) {
            $this->assertTrue($actor->holdsPermission(User::IMPERSONATE_PERMISSION), $actor->username);
            $this->assertFalse($actor->canImpersonate(), $actor->username);

            $this->actingAs($actor);
            $this->assertFalse((new Impersonate('impersonate'))->impersonate($this->staff->fresh()));
            $this->assertSame($actor->getKey(), Filament::auth()->id());
        }
    }

    public function test_action_is_hidden_and_blocked_for_an_actor_without_global_access(): void
    {
        $scoped = $this->fixtureScopedAdmin('scoped_admin', $this->home, [$this->home]);
        $this->actingAs($scoped);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$this->staff])
            ->assertActionHidden(TestAction::make('impersonate')->table($this->staff))
            ->mountAction(TestAction::make('impersonate')->table($this->staff))
            ->assertActionNotMounted()
            ->call('callMountedAction');

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($scoped->getKey(), Filament::auth()->id());

        Livewire::test(EditUser::class, ['record' => $this->staff->getRouteKey()])
            ->assertActionHidden('impersonate')
            ->mountAction('impersonate')
            ->assertActionNotMounted()
            ->call('callMountedAction');

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($scoped->getKey(), Filament::auth()->id());

        // Aksi paket juga menolak bila dipanggil langsung.
        $this->assertFalse((new Impersonate('impersonate'))->impersonate($this->staff->fresh()));
        $this->assertSame($scoped->getKey(), Filament::auth()->id());
    }

    public function test_an_account_with_global_access_cannot_be_impersonated(): void
    {
        $otherSuper = $this->fixtureGlobalAdmin('super_admin_2', $this->home);
        $this->actingAs($this->super);

        $this->assertFalse($otherSuper->canBeImpersonated());
        $this->assertTrue($this->staff->canBeImpersonated());
        // Admin area juga tidak bisa dimasuki.
        $this->assertFalse($this->fixtureScopedAdmin('scoped_admin', $this->home, [$this->home])->canBeImpersonated());

        Livewire::test(ListUsers::class)
            ->assertActionHidden(TestAction::make('impersonate')->table($otherSuper))
            ->assertActionHidden(TestAction::make('impersonate')->table($this->super))
            ->mountAction(TestAction::make('impersonate')->table($otherSuper))
            ->assertActionNotMounted()
            ->call('callMountedAction');

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($this->super->getKey(), Filament::auth()->id());
    }

    public function test_an_account_that_may_not_enter_the_panel_cannot_be_impersonated(): void
    {
        $this->actingAs($this->super);

        $blocked = PanelBlockedUser::query()->findOrFail($this->staff->getKey());

        $this->assertFalse($blocked->canBeImpersonated());
        $this->assertFalse((new Impersonate('impersonate'))->impersonate($blocked));

        // Akun arsip tidak bisa login, jadi tidak bisa dimasuki juga.
        $this->staff->delete();
        $archived = User::withTrashed()->findOrFail($this->staff->getKey());

        $this->assertFalse((new Impersonate('impersonate'))->impersonate($archived));
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($this->super->getKey(), Filament::auth()->id());
    }

    public function test_an_actor_with_limited_reach_cannot_impersonate_an_account_with_unrestricted_reach(): void
    {
        $scoped = $this->fixtureScopedAdmin('scoped_admin', $this->home, [$this->home]);
        $this->actingAs($scoped);

        // Super admin se-badan-usaha: "terlihat" saja tidak cukup.
        $this->assertFalse(DataAccessService::coversReachOf($scoped, $this->super));
        $this->assertFalse($this->super->fresh()->canBeImpersonated());

        // User khusus kehadiran menjangkau data kehadiran seluruh badan usaha.
        $attendance = $this->fixtureUser('darkini', 'STAFF', $this->home);
        $this->assertTrue(DataAccessService::coversReachOf($scoped, $attendance), 'Username saja tidak memberi jangkauan.');
        $this->fixtureDirectPermission($attendance, AttendancePolicy::MANAGE_ALL_PERMISSION);
        $attendance = $attendance->fresh();
        $this->assertFalse(DataAccessService::coversReachOf($scoped, $attendance));
        $this->assertFalse($attendance->canBeImpersonated());

        $this->assertTrue(DataAccessService::coversReachOf($this->super, $attendance));
    }

    public function test_the_target_reach_must_lie_inside_the_actor_reach(): void
    {
        $scoped = $this->fixtureScopedAdmin('scoped_admin', $this->home, [$this->home]);
        $this->actingAs($scoped);

        // Di badan usaha actor, tanpa tim: jangkauannya hanya dirinya sendiri.
        $this->assertTrue(DataAccessService::coversReachOf($scoped, $this->staff));
        $this->assertTrue($this->staff->canBeImpersonated());

        // Di luar badan usaha actor.
        $outside = $this->fixtureUser('staff_other', 'STAFF', $this->other);
        $this->assertFalse(DataAccessService::coversReachOf($scoped, $outside));
        $this->assertFalse($outside->canBeImpersonated());

        // Di badan usaha actor, tetapi timnya berisi karyawan di luar badan usaha actor.
        $manager = $this->fixtureUser('manager_home', 'MANAGER', $this->home);
        $this->fixtureUser('member_other', 'STAFF', $this->other, $manager);
        $this->resetAccessMemos();
        $this->assertFalse(DataAccessService::coversReachOf($scoped, $manager));
        $this->assertFalse($manager->canBeImpersonated());

        // Admin lain yang menjangkau badan usaha di luar milik actor.
        $wider = $this->fixtureScopedAdmin('scoped_wider', $this->home, [$this->home, $this->other]);
        $this->assertFalse(DataAccessService::coversReachOf($scoped, $wider));
        $this->assertTrue(DataAccessService::coversReachOf($wider, $scoped));

        // Tanpa akses badan usaha dan tanpa tim, tidak ada yang terjangkau.
        $this->assertFalse(DataAccessService::coversReachOf($this->staff, $outside));
        $this->assertFalse(DataAccessService::coversReachOf(null, $this->staff));
    }

    public function test_the_target_may_not_hold_a_permission_the_actor_lacks(): void
    {
        $this->actingAs($this->super);
        $this->assertTrue($this->staff->canBeImpersonated());

        // Permission langsung yang tidak dipegang actor.
        $direct = $this->fixtureDirectPermission($this->fixtureUser('staff_direct', 'STAFF', $this->home), 'Khusus:Uji');
        $this->assertFalse($direct->fresh()->canBeImpersonated());
        $this->assertFalse((new Impersonate('impersonate'))->impersonate($direct->fresh()));
        $this->assertFalse(Impersonation::isImpersonating());

        // Permission lewat role buatan sendiri yang juga dipegang role actor: boleh.
        $role = Role::create(['name' => 'Pengelola Master', 'guard_name' => 'web']);
        $role->givePermissionTo('Update:Area');
        $viaRole = $this->fixtureUser('staff_role', 'STAFF', $this->home);
        $viaRole->assignRole($role);
        $this->assertTrue($viaRole->fresh()->canBeImpersonated());

        // Kotak itu dicabut dari role super_admin di halaman Peran: tidak ada Gate::before, jadi actor kini kurang.
        Role::findByName(User::superAdminRoleName(), 'web')->revokePermissionTo('Update:Area');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->resetAccessMemos();
        $this->actingAs($this->super->fresh());

        $this->assertTrue($this->super->fresh()->canImpersonate());
        $this->assertFalse($viaRole->fresh()->canBeImpersonated());
        $this->assertTrue($this->staff->fresh()->canBeImpersonated());
    }

    public function test_entering_switches_the_user_and_is_logged(): void
    {
        Log::spy();
        $this->actingAs($this->super);

        Livewire::test(ListUsers::class)
            ->assertActionVisible(TestAction::make('impersonate')->table($this->staff))
            ->callAction(TestAction::make('impersonate')->table($this->staff))
            ->assertRedirect(Filament::getPanel('admin')->getUrl());

        $this->assertSame($this->super->getKey(), session('impersonated_by'));
        $this->assertSame(UserResource::getUrl('index'), session('impersonate.back_to'));
        $this->assertSame($this->staff->getKey(), Filament::auth()->id());

        Log::shouldHaveReceived('info')->with('Impersonation started.', Mockery::on(
            fn (array $context): bool => $this->isImpersonationContext($context, $this->super, $this->staff)
        ))->once();
    }

    public function test_edit_page_header_action_impersonates_the_record(): void
    {
        $this->actingAs($this->super);

        Livewire::test(EditUser::class, ['record' => $this->staff->getRouteKey()])
            ->assertActionVisible('impersonate')
            ->callAction('impersonate')
            ->assertRedirect(Filament::getPanel('admin')->getUrl());

        $this->assertSame($this->super->getKey(), session('impersonated_by'));
        $this->assertSame($this->staff->getKey(), Filament::auth()->id());
    }

    public function test_action_is_hidden_and_blocked_on_tim_saya(): void
    {
        $member = $this->fixtureUser('member_home', 'STAFF', $this->home, $this->super);
        $this->resetAccessMemos();
        $this->actingAs($this->super);

        Livewire::test(ListTeamMembers::class)
            ->assertCanSeeTableRecords([$member])
            ->assertActionHidden(TestAction::make('impersonate')->table($member))
            ->mountAction(TestAction::make('impersonate')->table($member))
            ->assertActionNotMounted()
            ->call('callMountedAction');

        $this->assertFalse(Impersonation::isImpersonating());

        Livewire::test(EditTeamMember::class, ['record' => $member->getRouteKey()])
            ->assertActionHidden('impersonate')
            ->mountAction('impersonate')
            ->assertActionNotMounted()
            ->call('callMountedAction');

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($this->super->getKey(), Filament::auth()->id());

        // Akun yang sama tetap bisa dimasuki dari menu Karyawan.
        Livewire::test(ListUsers::class)
            ->assertActionVisible(TestAction::make('impersonate')->table($member));
    }

    public function test_leaving_returns_to_the_users_index_and_is_logged(): void
    {
        $this->impersonate($this->super, $this->staff);
        Log::spy();

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(UserResource::getUrl('index'));

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($this->super->getKey(), Filament::auth()->id());

        Log::shouldHaveReceived('info')->with('Impersonation ended.', Mockery::on(
            fn (array $context): bool => $this->isImpersonationContext($context, $this->super, $this->staff)
        ))->once();
    }

    public function test_leaving_logs_out_when_the_impersonator_was_deleted(): void
    {
        $this->impersonate($this->super, $this->staff);
        $this->super->delete();
        Log::spy();

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getPanel('admin')->getLoginUrl());

        $this->assertGuest();
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertNull(session('impersonate.back_to'));

        Log::shouldHaveReceived('warning')->with('Impersonation ended: the impersonator may not return.', Mockery::on(
            fn (array $context): bool => $this->isImpersonationContext($context, $this->super, $this->staff)
        ))->once();
    }

    public function test_leaving_logs_out_when_the_impersonator_lost_global_access(): void
    {
        $this->impersonate($this->super, $this->staff);
        $this->super->update(['data_access' => User::DATA_ACCESS_SELECTED]);
        $this->resetAccessMemos();

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getPanel('admin')->getLoginUrl());

        $this->assertGuest();
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertNull(session('impersonate.back_to'));
    }

    public function test_leaving_logs_out_when_the_impersonator_lost_the_permission(): void
    {
        $this->impersonate($this->super, $this->staff);
        Role::findByName(User::superAdminRoleName(), 'web')->revokePermissionTo(User::IMPERSONATE_PERMISSION);

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getPanel('admin')->getLoginUrl());

        $this->assertGuest();
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertNull(session('impersonate.back_to'));
    }

    public function test_leftover_keys_of_a_guest_are_cleared(): void
    {
        $this->withSession([
            'impersonated_by' => $this->super->getKey(),
            'impersonator_guard' => 'web',
            'impersonator_guard_using' => 'web',
        ])->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getPanel('admin')->getLoginUrl());

        $this->assertGuest();
        $this->assertFalse(session()->has('impersonated_by'));
    }

    public function test_logout_while_impersonating_is_logged_as_the_end(): void
    {
        $this->impersonate($this->super, $this->staff);
        Log::spy();

        Filament::auth()->logout();

        $this->assertFalse(Impersonation::isImpersonating());

        Log::shouldHaveReceived('info')->with('Impersonation ended.', Mockery::on(
            fn (array $context): bool => $context['impersonator_id'] === $this->super->getKey()
                && array_key_exists('impersonated_id', $context)
                && array_key_exists('ip', $context)
        ))->once();
    }

    public function test_banner_shows_both_accounts_while_impersonating(): void
    {
        $this->impersonate($this->super, $this->staff);

        app()->setLocale('id');
        $this->get(Filament::getPanel('admin')->getUrl())
            ->assertOk()
            ->assertSee('id="impersonate-banner"', false)
            ->assertSeeInOrder([
                'Anda sedang masuk sebagai',
                $this->staff->nama_lengkap,
                'Akun Anda:',
                $this->super->nama_lengkap,
                route('filament-impersonate.leave'),
                'Kembali ke akun saya',
            ], false);

        app()->setLocale('en');
        $this->get(Filament::getPanel('admin')->getUrl())
            ->assertOk()
            ->assertSeeInOrder([
                'You are signed in as',
                $this->staff->nama_lengkap,
                'Your account:',
                $this->super->nama_lengkap,
                'Back to my account',
            ], false);
    }

    public function test_banner_is_not_rendered_without_impersonation(): void
    {
        $this->actingAs($this->super)
            ->get(Filament::getPanel('admin')->getUrl())
            ->assertOk()
            ->assertDontSee('impersonate-banner', false);
    }

    private function impersonate(User $impersonator, User $target): void
    {
        $this->actingAs($impersonator);

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('impersonate')->table($target));

        $this->assertTrue(Impersonation::isImpersonating());
        $this->assertSame($target->getKey(), Filament::auth()->id());
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function isImpersonationContext(array $context, User $impersonator, User $target): bool
    {
        return $context['impersonator_id'] === $impersonator->getKey()
            && $context['impersonated_id'] === $target->getKey()
            && array_key_exists('ip', $context);
    }
}

class PanelBlockedUser extends User
{
    protected $table = 'users';

    public function canAccessPanel(Panel $panel): bool
    {
        return false;
    }
}
