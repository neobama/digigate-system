<?php

namespace App\Filament\Pages;

use App\Exports\BackupAllDataExport;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Maatwebsite\Excel\Facades\Excel;

class BackupData extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-arrow-down-tray';
    protected static ?string $navigationLabel = 'Ekspor Data';
    protected static ?string $title = 'Ekspor Data Operasional';
    protected static ?string $navigationGroup = 'Settings';
    protected static string $view = 'filament.pages.backup-data';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadBackup')
                ->label('Unduh Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->action(function () {
                    $filename = 'ekspor-operasional-' . date('Y-m-d-His') . '.xlsx';
                    
                    return Excel::download(new BackupAllDataExport(), $filename);
                }),
        ];
    }
}
