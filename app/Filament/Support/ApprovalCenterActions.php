<?php

namespace App\Filament\Support;

use App\Services\ApprovalCenter;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use InvalidArgumentException;

final class ApprovalCenterActions
{
    public static function approve(): Action
    {
        return Action::make('approveRequest')
            ->label('Setujui')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Setujui pengajuan')
            ->modalDescription(fn (array $arguments) => self::description($arguments))
            ->modalSubmitActionLabel('Setujui')
            ->form(fn (array $arguments) => ($arguments['type'] ?? null) === 'leave' ? [
                Forms\Components\Textarea::make('review_notes')
                    ->label('Catatan (opsional)')
                    ->rows(2)
                    ->maxLength(2000),
            ] : [])
            ->action(fn (array $arguments, array $data) => self::run($arguments, 'approved', $data['review_notes'] ?? null));
    }

    public static function reject(): Action
    {
        return Action::make('rejectRequest')
            ->label('Tolak')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->modalHeading('Tolak pengajuan')
            ->modalDescription(fn (array $arguments) => self::description($arguments))
            ->modalSubmitActionLabel('Tolak')
            ->form(fn (array $arguments) => ($arguments['type'] ?? null) === 'leave' ? [
                Forms\Components\Textarea::make('review_notes')
                    ->label('Alasan penolakan')
                    ->required()
                    ->rows(2)
                    ->maxLength(2000),
            ] : [])
            ->requiresConfirmation(fn (array $arguments) => ($arguments['type'] ?? null) !== 'leave')
            ->action(fn (array $arguments, array $data) => self::run($arguments, 'rejected', $data['review_notes'] ?? null));
    }

    private static function description(array $arguments): string
    {
        $type = ApprovalCenter::TYPES[$arguments['type'] ?? ''] ?? 'Pengajuan';

        return $type.($arguments['employee'] ?? null ? ' · '.$arguments['employee'] : '');
    }

    private static function run(array $arguments, string $decision, ?string $notes): void
    {
        try {
            app(ApprovalCenter::class)->decide(
                (string) ($arguments['type'] ?? ''),
                (string) ($arguments['id'] ?? ''),
                $decision,
                $notes,
            );
            Notification::make()->success()
                ->title($decision === 'approved' ? 'Pengajuan disetujui' : 'Pengajuan ditolak')
                ->send();
        } catch (InvalidArgumentException $e) {
            Notification::make()->warning()->title($e->getMessage())->send();
        }
    }
}
