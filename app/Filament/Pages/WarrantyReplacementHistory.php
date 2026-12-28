<?php

namespace App\Filament\Pages;

use App\Filament\Support\WarrantyReplacementHistory as History;
use Filament\Pages\Page;

class WarrantyReplacementHistory extends Page
{
    use History;

    protected static string $view = 'filament.pages.warranty-replacement-history';

    protected static ?string $navigationIcon = 'heroicon-o-arrow-path';

    protected static ?string $navigationLabel = 'Riwayat ganti komponen';

    protected static ?string $navigationGroup = 'Operational';

    protected static ?string $title = 'Riwayat penggantian komponen';

    protected static ?string $slug = 'warranty-replacements';

    protected static ?int $navigationSort = 6;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && $user->canAccessPanel(\Filament\Facades\Filament::getPanel('admin'));
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return $this->replacementHistoryData();
    }
}
