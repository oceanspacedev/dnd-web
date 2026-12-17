<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Dashboard;
use Apriansyahrs\MekayaTheme\MekayaPlugin;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->plugin(
                MekayaPlugin::make()
                    ->colors(['primary' => Color::Purple]),
            )
            // Halaman Peran (role spatie) di /admin/shield/roles, hanya super admin (App\Policies\RolePolicy).
            // Jabatan tetap di /admin/roles. Permission-nya hanya lima permission custom di config/filament-shield.php.
            ->plugin(
                FilamentShieldPlugin::make()
                    ->navigationGroup('Settings')
                    ->navigationLabel('Peran')
                    ->navigationIcon('heroicon-o-key')
                    ->activeNavigationIcon('heroicon-s-key')
                    ->navigationSort(5),
            )
            ->viteTheme('resources/css/app.css')
            // Keep username-based login after plugin so it wins over Mekaya's default auth pages
            ->login(Login::class)
            // Mekaya enables these by default; both are disabled for this internal panel.
            ->registration(null)
            ->passwordReset(null, null)
            ->databaseNotifications()
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([])
            // Tautan Horizon dan Log Viewer di footer sidebar Mekaya (hanya untuk yang berhak, lihat ObservabilityAccess).
            ->renderHook(
                PanelsRenderHook::SIDEBAR_FOOTER,
                fn () => view('filament.observability-sidebar-footer'),
            )
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn () => view('auth.login-extra'),
            )
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
