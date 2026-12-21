<?php

namespace App\Filament\Support;

use App\Enums\TaskCategory;
use App\Models\Task;
use App\Services\TaskMonitoring;
use Filament\Actions\Action;
use Illuminate\Support\Carbon;

trait TaskMonitoringPage
{
    public string $month = '';

    public string $employee = '';

    public string $category = '';

    public bool $missingProofOnly = false;

    public function mountTaskMonitoring(): void
    {
        $this->month = now()->format('Y-m');
        $employee = request()->query('employee');
        if (is_string($employee) && array_key_exists($employee, app(TaskMonitoring::class)->employeeOptions())) {
            $this->employee = $employee;
        }
        $this->missingProofOnly = request()->boolean('missing_proof');
    }

    public function previousMonth(): void
    {
        $this->month = Carbon::createFromFormat('Y-m', $this->month)->subMonth()->format('Y-m');
    }

    public function nextMonth(): void
    {
        $this->month = Carbon::createFromFormat('Y-m', $this->month)->addMonth()->format('Y-m');
    }

    public function currentMonth(): void
    {
        $this->month = now()->format('Y-m');
    }

    public function updatedMonth(): void
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month)) {
            $this->month = now()->format('Y-m');
        }
    }

    public function filterEmployee(string $employeeId): void
    {
        $this->employee = $this->employee === $employeeId ? '' : $employeeId;
    }

    public function viewTaskAction(): Action
    {
        return Action::make('viewTask')
            ->label('Lihat bukti')
            ->modalHeading(fn (array $arguments) => Task::query()->whereKey($arguments['task'] ?? null)->value('title') ?? 'Bukti pekerjaan')
            ->modalContent(function (array $arguments) {
                $task = Task::query()
                    ->with(['employees' => fn ($query) => $query->withPivot('proof_images', 'notes', 'proof_uploaded_at')])
                    ->find($arguments['task'] ?? null);

                return view('filament.components.task-monitoring-detail', [
                    'task' => $task ? app(TaskMonitoring::class)->present($task) : null,
                ]);
            })
            ->modalWidth('3xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup');
    }

    protected function taskMonitoringData(): array
    {
        abort_unless(app(TaskMonitoring::class)->canAccess(), 403);
        $this->updatedMonth();
        $monitoring = app(TaskMonitoring::class);
        $tasks = $monitoring->tasks($this->month, $this->employee ?: null, $this->category ?: null, $this->missingProofOnly);
        $month = Carbon::createFromFormat('Y-m', $this->month)->locale('id');
        $admin = $monitoring->isAdmin();

        return [
            'tasks' => $tasks,
            'board' => $monitoring->board($tasks),
            'columns' => TaskMonitoring::COLUMNS,
            'progress' => $monitoring->progress($tasks),
            'employees' => $monitoring->employeeOptions(),
            'categories' => TaskCategory::options() + ['none' => 'Tanpa kategori'],
            'monthLabel' => $month->translatedFormat('F Y'),
            'summary' => [
                'open' => $tasks->filter(fn ($task) => in_array($task['status'], TaskMonitoring::OPEN_STATUSES, true))->count(),
                'overdue' => $tasks->where('overdue', true)->count(),
                'due_soon' => $tasks->where('due_soon', true)->count(),
                'missing_proof' => $tasks->where('missing_proof', true)->count(),
                'completed' => $tasks->where('status', 'completed')->count(),
            ],
            'taskUrl' => fn (string $id) => $admin
                ? \App\Filament\Resources\TaskResource::getUrl('edit', ['record' => $id])
                : \App\Filament\Employee\Pages\MyTasks::getUrl(['task' => $id]),
        ];
    }
}
