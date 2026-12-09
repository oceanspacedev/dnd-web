<?php

namespace App\Providers;

use App\Filament\Auth\Pages\EmailLogin;
use App\Filament\Auth\Pages\PhoneLogin;
use App\Models\ApprovalRule;
use App\Models\AttendanceComponent;
use App\Models\Divisi;
use App\Models\JobLevel;
use App\Models\KpiCategory;
use App\Models\KpiDescription;
use App\Models\ScoringRule;
use App\Models\User;
use App\Observers\AccessRoleObserver;
use App\Observers\KpiCategoryObserver;
use App\Observers\KpiDescriptionObserver;
use App\Observers\ScoringRuleCacheObserver;
use App\Policies\RolePolicy;
use App\Services\AccessRoleService;
use App\Services\ApprovalResolverService;
use App\Services\ApprovalScopeService;
use App\Services\DataAccessService;
use App\Services\ScoringRuleService;
use App\Support\AuditedImpersonateManager;
use App\Support\ObservabilityAccess;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Tables\Table;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;
use Spatie\Permission\Models\Role;
use STS\FilamentImpersonate\Events\EnterImpersonation;
use STS\FilamentImpersonate\Events\LeaveImpersonation;
use STS\FilamentImpersonate\ImpersonateManager;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped bindings keep memoized state within one request or queue job.
        $this->app->scoped(AccessRoleService::class);
        $this->app->scoped(ApprovalResolverService::class);
        $this->app->scoped(ApprovalScopeService::class);
        $this->app->scoped(DataAccessService::class);
        $this->app->scoped(ScoringRuleService::class);

        // Logs the end of an impersonation that the package ends silently (logout, new login).
        $this->app->scoped(ImpersonateManager::class, AuditedImpersonateManager::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Livewire::component('phone-login', PhoneLogin::class);
        Livewire::component('email-login', EmailLogin::class);

        if (PHP_OS_FAMILY === 'Windows' && $this->app->runningInConsole()) {
            ServeCommand::$passthroughVariables = array_values(array_unique([
                ...ServeCommand::$passthroughVariables,
                'TEMP',
                'TMP',
                'TMPDIR',
            ]));
        }

        ObservabilityAccess::register();
        $this->logImpersonation();
        $this->registerAccessRoles();

        // Register observers for cache management
        KpiDescription::observe(KpiDescriptionObserver::class);
        KpiCategory::observe(KpiCategoryObserver::class);
        ScoringRule::observe(ScoringRuleCacheObserver::class);
        AttendanceComponent::observe(ScoringRuleCacheObserver::class);

        // Memo ApprovalResolverService (aturan aktif, atasan, dan kepala divisinya) hanya berlaku selama
        // datanya tidak berubah di request yang sama.
        foreach ([ApprovalRule::class, Divisi::class, User::class] as $model) {
            $model::saved(static fn () => ApprovalResolverService::clearMemo());
            $model::deleted(static fn () => ApprovalResolverService::clearMemo());
        }
        User::restored(static fn () => ApprovalResolverService::clearMemo());

        // Configure the application's Filament layout defaults.
        Table::configureUsing(fn (Table $table) => $table
            ->deferFilters(false));

        Fieldset::configureUsing(fn (Fieldset $fieldset) => $fieldset
            ->columnSpanFull());

        Grid::configureUsing(fn (Grid $grid) => $grid
            ->columnSpanFull());

        Section::configureUsing(fn (Section $section) => $section
            ->columnSpanFull());

        // Host Filament layout override must win over Mekaya's package views.
        // The published layout tracks Mekaya's Filament 5 chrome (Width enum, panel hooks).
        View::prependNamespace(
            'filament-panels',
            resource_path('views/vendor/filament-panels'),
        );
    }

    /**
     * Shield + spatie. Hak akses tetap dari DataAccessService; role spatie hanya proyeksinya. Permission
     * menambah syarat untuk Horizon, Log Viewer, "Masuk sebagai", dan menulis master data, serta memberi dua
     * akses khusus (kehadiran seluruh karyawan, potongan poin tim); daftarnya di config/filament-shield.php.
     */
    protected function registerAccessRoles(): void
    {
        // shield:setup menganggap Shield sudah terpasang dan shield:install --fresh men-drop tabel;
        // generate/publish/seeder/super-admin menimpa policy dan resource atau memberi role dengan tangan.
        // Semuanya ditolak di setiap environment. Config dan migrasi diterbitkan lewat vendor:publish --tag.
        // Baris permission dibuat `php artisan permissions:sync-super-role`, bukan shield:generate.
        FilamentShield::prohibitDestructiveCommands();

        // Tanpa policy ini setiap karyawan bisa mengelola role di /admin/shield/roles.
        Gate::policy(Role::class, RolePolicy::class);

        User::observe(AccessRoleObserver::class);
        JobLevel::observe(AccessRoleObserver::class);

        // Proyeksi adalah satu-satunya penulis dua role itu: pemberian/pencabutan lewat API spatie
        // (assignRole, removeRole, syncRoles) langsung disamakan lagi dengan aturan Jabatan + data_access.
        Event::listen(
            [RoleAttachedEvent::class, RoleDetachedEvent::class],
            function (RoleAttachedEvent|RoleDetachedEvent $event): void {
                if ($event->model instanceof User) {
                    app(AccessRoleService::class)->project($event->model);
                }
            },
        );

        // Mode 'spatie' mengenali dua role itu dari nama dan guard-nya: menggantinya mencabut akses semua pemegangnya.
        Role::updating(function (Role $role): void {
            if ($role->isDirty(['name', 'guard_name']) && AccessRoleService::isManagedRole((string) $role->getOriginal('name'))) {
                throw ValidationException::withMessages([
                    'data.name' => 'Nama role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.',
                ]);
            }
        });

        // Penjaga terakhir di model; di halaman Peran aksi hapusnya sudah disembunyikan RolePolicy.
        Role::deleting(fn (Role $role): bool => ! AccessRoleService::isManagedRole((string) $role->name));
    }

    protected function logImpersonation(): void
    {
        Event::listen(EnterImpersonation::class, function (EnterImpersonation $event): void {
            Log::info('Impersonation started.', [
                'impersonator_id' => $event->impersonator->getAuthIdentifier(),
                'impersonated_id' => $event->impersonated->getAuthIdentifier(),
                'ip' => request()->ip(),
            ]);
        });

        Event::listen(LeaveImpersonation::class, function (LeaveImpersonation $event): void {
            Log::info('Impersonation ended.', [
                'impersonator_id' => $event->impersonator->getAuthIdentifier(),
                'impersonated_id' => $event->impersonated?->getAuthIdentifier(),
                'ip' => request()->ip(),
            ]);
        });
    }
}
