<?php

namespace App\Providers\Filament;

use App\Filament\Support\PanelDesign;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $panel = PanelDesign::apply($panel)
            ->default()
            ->id('admin')
            ->path('/')
            ->login(\App\Filament\Pages\CustomLogin::class)
            ->navigationGroups([
                'Operational' => NavigationGroup::make('Operasional'),
                'Financial' => NavigationGroup::make('Keuangan'),
                'HR' => NavigationGroup::make('Karyawan & pengajuan'),
                'Settings' => NavigationGroup::make('Administrasi')->collapsed(),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                \App\Filament\Pages\Dashboard::class,
                \App\Filament\Pages\FinancialReport::class,
                \App\Filament\Pages\AttendanceWorkingHoursReport::class,
            ])
            ->profile(\App\Filament\Pages\EditProfile::class)
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                Widgets\AccountWidget::class,
                Widgets\FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                \App\Http\Middleware\InjectDonoWidget::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);

        // Jangan tangkap subdomain publik (repair.digigate.id, dll).
        if ($domain = config('app.filament_domain')) {
            $panel = $panel->domain($domain);
        }

        return $panel;
    }
}
