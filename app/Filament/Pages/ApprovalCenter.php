<?php

namespace App\Filament\Pages;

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

    protected static ?string $navigationLabel = 'Pusat persetujuan';

    protected static ?string $navigationGroup = 'HR';

    protected static ?string $title = 'Pusat persetujuan';

    protected static ?int $navigationSort = -1;

    protected static ?string $slug = 'approval-center';

    public string $type = 'all';

    public static function canAccess(): bool
    {
        return app(Approvals::class)->isAdmin();
    }

    public static function getNavigationBadge(): ?string
    {
        $count = array_sum(app(Approvals::class)->counts());

        return $count > 0 ? (string) $count : null;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $requested = request()->query('type');
        if (is_string($requested) && array_key_exists($requested, Approvals::TYPES)) {
            $this->type = $requested;
        }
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
        if ($this->type !== 'all' && ! array_key_exists($this->type, Approvals::TYPES)) {
            $this->type = 'all';
        }

        return [
            'rows' => $approvals->pending($this->type),
            'counts' => $approvals->counts(),
            'types' => Approvals::TYPES,
            'supervisor' => false,
        ];
    }
}
