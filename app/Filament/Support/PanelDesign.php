<?php

namespace App\Filament\Support;

use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Storage;

final class PanelDesign
{
    public static function apply(Panel $panel): Panel
    {
        $assets = Storage::disk('s3_public');

        return $panel
            ->brandName('DigiGate System')
            ->brandLogo($assets->url('assets/digigate-logo.png'))
            ->darkModeBrandLogo($assets->url('assets/digigate-dark.png'))
            ->brandLogoHeight('2.4rem')
            ->favicon($assets->url('assets/favicon.png'))
            ->colors([
                'primary' => Color::hex('#265bdb'),
                'gray' => Color::Slate,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'danger' => Color::Rose,
            ])
            ->sidebarWidth('16rem')
            ->sidebarCollapsibleOnDesktop()
            ->bootUsing(fn () => app()->setLocale('id'))
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn () => view('filament.components.panel-styles'))
            ->renderHook(PanelsRenderHook::TOPBAR_START, fn () => view('filament.components.workspace'));
    }
}
