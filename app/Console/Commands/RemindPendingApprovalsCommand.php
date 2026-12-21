<?php

namespace App\Console\Commands;

use App\Filament\Employee\Pages\ApprovalCenter as SupervisorApprovalCenter;
use App\Filament\Pages\ApprovalCenter;
use App\Models\Employee;
use App\Services\ApprovalCenter as Approvals;
use App\Services\TelegramService;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class RemindPendingApprovalsCommand extends Command
{
    protected $signature = 'approvals:remind {--dry-run : Tampilkan pengingat tanpa mengirim ke Telegram} {--hours=24 : Lama menunggu minimum sebelum diingatkan}';

    protected $description = 'Kirim pengingat Telegram untuk pengajuan yang masih menunggu persetujuan';

    public function handle(Approvals $approvals, TelegramService $telegram): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! $telegram->enabled()) {
            $this->warn('Telegram belum dikonfigurasi.');

            return self::SUCCESS;
        }

        $cutoff = now()->subHours($hours);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $adminRows = $approvals->pendingForAdminReminder()->filter(fn (array $row) => $row['created_at']->lte($cutoff))->values();

        $sent = 0;
        if ($adminRows->isNotEmpty()) {
            $text = $this->message($adminRows, ApprovalCenter::getUrl(panel: 'admin'), 'Ada pengajuan yang menunggu persetujuan Anda.');
            foreach ($telegram->adminChatIds() as $chatId) {
                $sent += $this->deliver($telegram, (string) $chatId, $text, $dryRun) ? 1 : 0;
            }
        }

        Filament::setCurrentPanel(Filament::getPanel('employee'));
        $supervisors = Employee::query()
            ->where('is_active', true)
            ->where('role', 'supervisor')
            ->whereNotNull('telegram_chat_id')
            ->where('telegram_chat_id', '!=', '')
            ->with('user')
            ->get()
            ->reject(fn (Employee $employee) => in_array((string) $employee->telegram_chat_id, $telegram->adminChatIds(), true));

        foreach ($supervisors as $supervisor) {
            if (! $supervisor->user) {
                continue;
            }
            $rows = $approvals->pending('leave', $supervisor->user)
                ->filter(fn (array $row) => $row['created_at']->lte($cutoff))
                ->values();
            if ($rows->isEmpty()) {
                continue;
            }
            $text = $this->message($rows, SupervisorApprovalCenter::getUrl(panel: 'employee'), 'Ada pengajuan izin, cuti, atau lembur yang menunggu keputusan Anda.');
            $sent += $this->deliver($telegram, (string) $supervisor->telegram_chat_id, $text, $dryRun) ? 1 : 0;
        }

        $this->info($dryRun
            ? "Pratinjau selesai. {$sent} pengingat akan dikirim."
            : "{$sent} pengingat persetujuan terkirim.");

        return self::SUCCESS;
    }

    private function message(Collection $rows, string $url, string $intro): string
    {
        $lines = ['⏰ <b>Pengingat persetujuan</b>', '', $intro, ''];
        foreach ($rows->countBy('type_label') as $label => $count) {
            $lines[] = '• '.e((string) $label).': '.$count;
        }

        $oldest = $rows->first();
        $lines[] = '';
        $lines[] = 'Terlama: '.e($oldest['employee']).' · '.e($oldest['type_label']).' · menunggu '.e($oldest['waiting']);
        $lines[] = '';
        $lines[] = '<a href="'.e($url).'">Buka pusat persetujuan</a>';

        return implode("\n", $lines);
    }

    private function deliver(TelegramService $telegram, string $chatId, string $text, bool $dryRun): bool
    {
        if ($dryRun) {
            $this->line("Chat {$chatId}:");
            $this->line(strip_tags($text));

            return true;
        }

        $key = 'approval-reminder:'.now()->toDateString().':'.$chatId;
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
