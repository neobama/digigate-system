<?php

namespace App\Console\Commands;

use App\Filament\Employee\Pages\MyTasks;
use App\Models\Employee;
use App\Models\Task;
use App\Services\TaskMonitoring;
use App\Services\TelegramService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class RemindTaskDeadlinesCommand extends Command
{
    protected $signature = 'tasks:remind-deadlines {--dry-run : Tampilkan pengingat tanpa mengirim ke Telegram}';

    protected $description = 'Kirim pengingat Telegram untuk pekerjaan yang jatuh tempo hari ini, besok, atau baru melewati tenggat';

    public function handle(TaskMonitoring $monitoring, TelegramService $telegram): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! $telegram->enabled()) {
            $this->warn('Telegram belum dikonfigurasi.');

            return self::SUCCESS;
        }

        $today = today();
        $tasks = Task::query()
            ->whereIn('status', TaskMonitoring::OPEN_STATUSES)
            ->whereBetween('end_date', [$today->copy()->subDays(7)->toDateString(), $today->copy()->addDay()->toDateString()])
            ->with(['employees' => fn ($query) => $query->where('employees.is_active', true)->withPivot('proof_images', 'notes', 'proof_uploaded_at')])
            ->orderBy('end_date')
            ->get();

        $byEmployee = [];
        foreach ($tasks as $task) {
            $row = $monitoring->present($task);
            foreach ($task->employees as $employee) {
                if (blank($employee->telegram_chat_id)) {
                    continue;
                }
                $hasProof = $monitoring->images($employee->pivot->proof_images ?? null) !== [];
                if ($row['overdue'] && $hasProof) {
                    continue;
                }
                $byEmployee[$employee->id]['employee'] = $employee;
                $byEmployee[$employee->id]['tasks'][] = $row + ['own_proof' => $hasProof];
            }
        }

        $sent = 0;
        foreach ($byEmployee as $entry) {
            /** @var Employee $employee */
            $employee = $entry['employee'];
            $text = $this->message(collect($entry['tasks']));
            $sent += $this->deliver($telegram, (string) $employee->telegram_chat_id, $text, $dryRun) ? 1 : 0;
        }

        $this->info($dryRun
            ? "Pratinjau selesai. {$sent} pengingat tenggat akan dikirim."
            : "{$sent} pengingat tenggat terkirim.");

        return self::SUCCESS;
    }

    private function message(Collection $tasks): string
    {
        $lines = ['⏰ <b>Pengingat tenggat pekerjaan</b>', ''];
        foreach ($tasks->take(10) as $task) {
            $when = $task['overdue']
                ? 'lewat tenggat '.$task['overdue_days'].' hari'
                : strtolower((string) $task['due_label']);
            $proof = $task['own_proof'] ? '' : ' · bukti belum diunggah';
            $lines[] = '• '.e($task['title']).' — '.$when.' ('.$task['end'].')'.$proof;
        }
        if ($tasks->count() > 10) {
            $lines[] = '• dan '.($tasks->count() - 10).' pekerjaan lainnya';
        }
        $lines[] = '';
        $lines[] = '<a href="'.e(MyTasks::getUrl(panel: 'employee')).'">Buka kalender pekerjaan</a>';

        return implode("\n", $lines);
    }

    private function deliver(TelegramService $telegram, string $chatId, string $text, bool $dryRun): bool
    {
        if ($dryRun) {
            $this->line("Chat {$chatId}:");
            $this->line(strip_tags($text));

            return true;
        }

        $key = 'task-deadline-reminder:'.now()->toDateString().':'.$chatId;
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
