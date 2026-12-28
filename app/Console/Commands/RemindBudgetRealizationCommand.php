<?php

namespace App\Console\Commands;

use App\Filament\Employee\Pages\MyBudgetRequest;
use App\Filament\Resources\BudgetRequestResource;
use App\Models\BudgetRequest;
use App\Services\TelegramService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class RemindBudgetRealizationCommand extends Command
{
    /** Anggaran yang dibayar sebelum tanggal ini tidak diingatkan. */
    public const STARTS_ON = '2026-12-28';

    protected $signature = 'budgets:remind-realization {--dry-run : Tampilkan pengingat tanpa mengirim ke Telegram} {--days=3 : Jumlah hari setelah dibayar sebelum diingatkan}';

    protected $description = 'Kirim pengingat Telegram untuk realisasi anggaran baru yang belum dilaporkan';

    public function handle(TelegramService $telegram): int
    {
        $days = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! $telegram->enabled()) {
            $this->warn('Telegram belum dikonfigurasi.');

            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days);
        $startsOn = self::STARTS_ON.' 00:00:00';
        $rows = BudgetRequest::query()
            ->with('employee:id,name,is_active,telegram_chat_id')
            ->where('status', 'paid')
            ->whereNull('realization_submitted_at')
            ->where(function ($query) use ($cutoff, $startsOn) {
                $query->where(function ($query) use ($cutoff, $startsOn) {
                    $query->where('paid_at', '>=', $startsOn)->where('paid_at', '<=', $cutoff);
                })->orWhere(function ($query) use ($cutoff, $startsOn) {
                    $query->whereNull('paid_at')
                        ->where('updated_at', '>=', $startsOn)
                        ->where('updated_at', '<=', $cutoff);
                });
            })
            ->orderBy('paid_at')
            ->get();

        $sent = 0;
        foreach ($rows->groupBy('employee_id') as $group) {
            $employee = $group->first()?->employee;
            if (! $employee || blank($employee->telegram_chat_id) || ! $employee->is_active) {
                continue;
            }
            $text = $this->employeeMessage($group, MyBudgetRequest::getUrl(panel: 'employee'));
            $sent += $this->deliver($telegram, (string) $employee->telegram_chat_id, $text, $dryRun, 'employee') ? 1 : 0;
        }

        if ($rows->isNotEmpty()) {
            $text = $this->adminMessage($rows, BudgetRequestResource::getUrl('index', [
                'tableFilters' => ['unreported' => ['isActive' => true]],
            ], panel: 'admin'));
            foreach ($telegram->adminChatIds() as $chatId) {
                $sent += $this->deliver($telegram, (string) $chatId, $text, $dryRun, 'admin') ? 1 : 0;
            }
        }

        $this->info($dryRun
            ? "Pratinjau selesai. {$sent} pengingat realisasi akan dikirim."
            : "{$sent} pengingat realisasi terkirim.");

        return self::SUCCESS;
    }

    private function employeeMessage(Collection $rows, string $url): string
    {
        $lines = ['⏰ <b>Realisasi anggaran belum dilaporkan</b>', '', 'Anggaran berikut sudah dibayar dan masih menunggu bukti serta nominal realisasi.', ''];
        foreach ($rows->take(8) as $row) {
            $lines[] = '• '.e($row->budget_name).' — Rp '.number_format((float) $row->amount, 0, ',', '.').' · '.$this->waiting($row);
        }
        if ($rows->count() > 8) {
            $lines[] = '• dan '.($rows->count() - 8).' anggaran lainnya';
        }
        $lines[] = '';
        $lines[] = '<a href="'.e($url).'">Buka anggaran saya</a>';

        return implode("\n", $lines);
    }

    private function adminMessage(Collection $rows, string $url): string
    {
        $lines = ['⏰ <b>Anggaran belum direalisasikan</b>', '', $rows->count().' anggaran sudah dibayar dan belum dilaporkan realisasinya.', ''];
        foreach ($rows->groupBy(fn (BudgetRequest $row) => $row->employee?->name ?: 'Tanpa nama') as $name => $group) {
            $lines[] = '• '.e((string) $name).': '.$group->count();
        }
        $lines[] = '';
        $lines[] = '<a href="'.e($url).'">Buka daftar anggaran</a>';

        return implode("\n", $lines);
    }

    private function waiting(BudgetRequest $row): string
    {
        $from = $row->paid_at ?? $row->updated_at ?? now();
        $days = max(0, (int) $from->copy()->startOfDay()->diffInDays(now()->startOfDay()));

        return $days === 0 ? 'dibayar hari ini' : 'menunggu '.$days.' hari';
    }

    private function deliver(TelegramService $telegram, string $chatId, string $text, bool $dryRun, string $audience): bool
    {
        if ($dryRun) {
            $this->line("Chat {$chatId}:");
            $this->line(strip_tags($text));

            return true;
        }

        $key = 'budget-realization-reminder:'.$audience.':'.now()->toDateString().':'.$chatId;
        if (! Cache::add($key, true, now()->endOfDay())) {
            return false;
        }

        if ($telegram->sendMessage($chatId, $text, [], false)) {
            return true;
        }

        Cache::forget($key);

        return false;
    }
}
