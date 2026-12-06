<?php

namespace App\Providers;

use App\Filament\Auth\Pages\EmailLogin;
use App\Filament\Auth\Pages\PhoneLogin;
use App\Models\ApprovalRule;
use App\Models\AttendanceComponent;
use App\Models\Divisi;
use App\Models\KpiCategory;
use App\Models\KpiDescription;
use App\Models\ScoringRule;
use App\Models\User;
use App\Observers\KpiCategoryObserver;
use App\Observers\KpiDescriptionObserver;
use App\Observers\ScoringRuleCacheObserver;
use App\Services\ApprovalResolverService;
use App\Services\ApprovalScopeService;
use App\Services\DataAccessService;
use App\Services\ScoringRuleService;
use App\Support\AuditedImpersonateManager;
use App\Support\ObservabilityAccess;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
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
        // Octane resets scoped bindings between requests and queue jobs.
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
        ObservabilityAccess::register();
        $this->logImpersonation();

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
