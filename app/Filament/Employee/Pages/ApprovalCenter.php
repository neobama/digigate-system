<?php

namespace App\Filament\Employee\Pages;

use App\Filament\Support\ApprovalCenterActions;
use App\Services\ApprovalCenter as Approvals;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Pages\Page;

class ApprovalCenter extends Page implements HasActions
{
    use InteractsWithActions;

    protected static string $view = 'filament.pages.approval-center';

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $navigationLabel = 'Persetujuan izin';

    protected static ?string $navigationGroup = 'Pengajuan';

    protected static ?string $title = 'Persetujuan izin, cuti & lembur';

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'approval-center';

    public string $type = 'leave';

    public static function canAccess(): bool
    {
        return app(Approvals::class)->isSupervisor();
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }
        $count = array_sum(app(Approvals::class)->counts());

        return $count > 0 ? (string) $count : null;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function approveRequestAction(): Action
    {
        return ApprovalCenterActions::approve();
    }

    public function rejectRequestAction(): Action
    {
        return ApprovalCenterActions::reject();
    }

    protected function getViewData(): array
    {
        $approvals = app(Approvals::class);

        return [
            'rows' => $approvals->pending('leave'),
            'counts' => $approvals->counts(),
            'types' => ['leave' => Approvals::TYPES['leave']],
            'supervisor' => true,
        ];
    }
}
