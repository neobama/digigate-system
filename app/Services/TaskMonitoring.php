<?php

namespace App\Services;

use App\Enums\TaskCategory;
use App\Models\Employee;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

final class TaskMonitoring
{
    public const COLUMNS = [
        'pending' => 'Belum dimulai',
        'in_progress' => 'Sedang dikerjakan',
        'attention' => 'Lewat tenggat / tidak selesai',
        'completed' => 'Selesai',
    ];

    public const OPEN_STATUSES = ['pending', 'in_progress', 'late', 'failed'];

    public function isAdmin(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null
            && Filament::getCurrentPanel()?->getId() === 'admin'
            && $user->canAccessPanel(Filament::getPanel('admin'));
    }

    public function isSupervisor(?User $user = null): bool
    {
        $user ??= auth()->user();
        $employee = $user?->employee;

        return $employee !== null
            && $employee->isSupervisor()
            && ($employee->is_active === null || (bool) $employee->is_active)
            && Filament::getCurrentPanel()?->getId() === 'employee';
    }

    public function canAccess(?User $user = null): bool
    {
        return $this->isAdmin($user) || $this->isSupervisor($user);
    }

    /**
     * Unfinished work stays visible regardless of its month.
     * Completed work is limited to the selected month so the board stays readable.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function tasks(string $month, ?string $employeeId = null, ?string $category = null, bool $missingProofOnly = false): Collection
    {
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $tasks = Task::query()
            ->with(['employees' => fn ($query) => $query->withPivot('proof_images', 'notes', 'proof_uploaded_at')])
            ->where('status', '!=', 'cancelled')
            ->where(function ($query) use ($start, $end) {
                $query->whereIn('status', self::OPEN_STATUSES)
                    ->orWhereBetween('end_date', [$start->toDateString(), $end->toDateString()]);
            })
            ->when(filled($employeeId), fn ($query) => $query->whereHas('employees', fn ($query) => $query->where('employees.id', $employeeId)))
            ->when(filled($category) && $category !== 'none', fn ($query) => $query->where('category', $category))
            ->when($category === 'none', fn ($query) => $query->whereNull('category'))
            ->orderBy('end_date')
            ->orderBy('title')
            ->get()
            ->map(fn (Task $task) => $this->present($task));

        if ($missingProofOnly) {
            $tasks = $tasks->filter(fn (array $task) => $task['missing_proof']);
        }

        return $tasks->values();
    }

    /** @return array<string, Collection<int, array<string, mixed>>> */
    public function board(Collection $tasks): array
    {
        $board = [];
        foreach (array_keys(self::COLUMNS) as $column) {
            $board[$column] = $tasks->filter(fn (array $task) => $task['column'] === $column)->values();
        }

        return $board;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function progress(Collection $tasks): Collection
    {
        $people = [];
        foreach ($tasks as $task) {
            foreach ($task['assignees'] as $assignee) {
                $id = $assignee['id'];
                $people[$id] ??= [
                    'id' => $id,
                    'name' => $assignee['name'],
                    'total' => 0,
                    'completed' => 0,
                    'active' => 0,
                    'overdue' => 0,
                    'missing_proof' => 0,
                ];
                $people[$id]['total']++;
                if ($task['status'] === 'completed') {
                    $people[$id]['completed']++;
                } elseif (in_array($task['status'], ['pending', 'in_progress'], true) && ! $task['overdue']) {
                    $people[$id]['active']++;
                }
                if ($task['overdue']) {
                    $people[$id]['overdue']++;
                }
                if ($task['proof_due'] && ! $assignee['has_proof']) {
                    $people[$id]['missing_proof']++;
                }
            }
        }

        return collect($people)
            ->map(function (array $person) {
                $person['percent'] = $person['total'] > 0 ? (int) round($person['completed'] * 100 / $person['total']) : 0;

                return $person;
            })
            ->sortBy([['overdue', 'desc'], ['missing_proof', 'desc'], ['name', 'asc']])
            ->values();
    }

    /** @return array<string, string> */
    public function employeeOptions(): array
    {
        return Employee::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, mixed> */
    public function present(Task $task): array
    {
        $today = today();
        $disk = config('filesystems.default') === 's3' ? 's3_public' : 'public';
        $assignees = $task->employees->map(function (Employee $employee) use ($disk) {
            $images = $this->images($employee->pivot->proof_images ?? null);

            return [
                'id' => (string) $employee->id,
                'name' => $employee->name,
                'has_proof' => $images !== [],
                'proof_count' => count($images),
                'proof_urls' => array_map(fn ($image) => Storage::disk($disk)->url($image), array_slice($images, 0, 4)),
                'uploaded_at' => $employee->pivot->proof_uploaded_at
                    ? Carbon::parse($employee->pivot->proof_uploaded_at)->locale('id')->translatedFormat('d M Y, H:i')
                    : null,
                'notes' => $employee->pivot->notes,
            ];
        })->values()->all();

        $status = (string) $task->status;
        $end = $task->end_date ? Carbon::parse($task->end_date)->startOfDay() : null;
        $open = in_array($status, self::OPEN_STATUSES, true);
        $overdue = $open && $end && $end->lt($today);
        $dueSoon = $open && $end && ! $overdue && $end->lte($today->copy()->addDay());
        $proofDue = $status !== 'cancelled' && ($status === 'completed' || ($end && $end->lte($today)));
        $withoutProof = collect($assignees)->filter(fn (array $assignee) => ! $assignee['has_proof'])->pluck('name')->values()->all();

        $column = match ($status) {
            'pending' => 'pending',
            'in_progress' => 'in_progress',
            'completed' => 'completed',
            default => 'attention',
        };
        if ($overdue && in_array($status, ['pending', 'in_progress'], true)) {
            $column = 'attention';
        }

        return [
            'id' => (string) $task->id,
            'title' => $task->title,
            'category' => $task->category instanceof TaskCategory ? $task->category->label() : null,
            'status' => $status,
            'status_label' => match ($status) {
                'pending' => 'Belum dimulai',
                'in_progress' => 'Sedang dikerjakan',
                'completed' => 'Selesai',
                'late' => 'Terlambat',
                'failed' => 'Tidak selesai',
                'cancelled' => 'Dibatalkan',
                default => $status,
            },
            'column' => $column,
            'start' => $task->start_date?->locale('id')->translatedFormat('d M Y'),
            'end' => $end?->locale('id')->translatedFormat('d M Y'),
            'end_date' => $end?->toDateString(),
            'overdue' => $overdue,
            'overdue_days' => $overdue && $end ? (int) $end->diffInDays($today) : 0,
            'due_soon' => $dueSoon,
            'due_label' => $dueSoon && $end ? ($end->isSameDay($today) ? 'Jatuh tempo hari ini' : 'Jatuh tempo besok') : null,
            'proof_due' => $proofDue,
            'missing_proof' => $proofDue && ($assignees === [] || $withoutProof !== []),
            'without_proof' => $withoutProof,
            'assignees' => $assignees,
            'proof_done' => count($assignees) - count($withoutProof),
        ];
    }

    /** @return list<string> */
    public function images(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, fn ($image) => is_string($image) && $image !== ''));
    }
}
