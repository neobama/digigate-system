<?php

namespace App\Filament\Employee\Pages;

use App\Filament\Support\TaskMonitoringPage;
use App\Services\TaskMonitoring as Monitoring;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Pages\Page;

class TaskMonitoring extends Page implements HasActions
{
    use InteractsWithActions;
    use TaskMonitoringPage;

    protected static string $view = 'filament.pages.task-monitoring';

    protected static ?string $navigationIcon = 'heroicon-o-view-columns';

    protected static ?string $navigationLabel = 'Monitoring pekerjaan';

    protected static ?string $navigationGroup = 'Pekerjaan';

    protected static ?string $title = 'Monitoring pekerjaan tim';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'task-monitoring';

    public static function canAccess(): bool
    {
        return app(Monitoring::class)->isSupervisor();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->mountTaskMonitoring();
    }

    protected function getViewData(): array
    {
        return $this->taskMonitoringData();
    }
}
