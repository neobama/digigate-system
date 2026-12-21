<?php

namespace App\Services;

use App\Models\Task;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TaskCalendarLoader
{
    /**
     * Load tasks overlapping a calendar month. Read-only — late/failed status
     * is updated by the scheduled `tasks:check-failed` command, not on UI mount.
     *
     * @param  callable(Builder): void|null  $constrain
     * @return Collection<int, Task>
     */
    public static function forMonth(int $year, int $month, ?callable $constrain = null): Collection
    {
        return self::monthQuery($year, $month, $constrain)->with('employees')->get();
    }

    private static function monthQuery(int $year, int $month, ?callable $constrain): Builder
    {
        $startOfMonth = Carbon::create($year, $month, 1)->startOfMonth();
        $nextMonth = $startOfMonth->copy()->addMonth();

        $query = Task::query()
            ->where('start_date', '<', $nextMonth->toDateString())
            ->where('end_date', '>=', $startOfMonth->toDateString());

        if ($constrain) {
            $constrain($query);
        }

        return $query;
    }

    /** Keep descriptions, proof images and notes out of the Livewire dashboard payload. */
    public static function dashboardRows(int $year, int $month, ?callable $constrain = null, bool $includeEmployees = false): array
    {
        $query = self::monthQuery($year, $month, $constrain)
            ->select(['id', 'title', 'start_date', 'end_date', 'status']);
        if ($includeEmployees) {
            $query->with('calendarEmployees');
        }

        return $query->get()->map(function (Task $task) use ($includeEmployees) {
            $row = self::baseRow($task);
            if ($includeEmployees) {
                $row['employees'] = $task->calendarEmployees->pluck('name')->all();
            }

            return $row;
        })->all();
    }

    private static function baseRow(Task $task): array
    {
        return [
            'id' => $task->id,
            'title' => $task->title,
            'start' => $task->start_date->format('Y-m-d'),
            'end' => $task->end_date->format('Y-m-d'),
            'status' => $task->status,
        ];
    }

    /**
     * @param  Collection<int, Task>  $tasks
     * @param  list<string>  $extraKeys  Additional model attributes to include (e.g. proof_images, notes)
     * @return list<array<string, mixed>>
     */
    public static function toCalendarRows(Collection $tasks, array $extraKeys = []): array
    {
        return $tasks->map(function (Task $task) use ($extraKeys) {
            $row = self::baseRow($task) + [
                'employees' => $task->employees->pluck('name')->toArray(),
                'description' => $task->description,
            ];

            foreach ($extraKeys as $key) {
                $value = $task->{$key};
                if ($key === 'proof_images') {
                    $row[$key] = $value ?? [];
                } elseif ($key === 'category') {
                    $row[$key] = $value instanceof \App\Enums\TaskCategory ? $value->value : $value;
                    $row['category_label'] = $value instanceof \App\Enums\TaskCategory ? $value->label() : null;
                } else {
                    $row[$key] = $value;
                }
            }

            return $row;
        })->values()->all();
    }

    /**
     * @param  array<int, array<int, array{row?: int}>>  $tasksByDay
     */
    public static function maxRowsFromTasksByDay(array $tasksByDay): int
    {
        $maxRow = 0;

        foreach ($tasksByDay as $dayTasks) {
            foreach ($dayTasks as $taskInfo) {
                if (isset($taskInfo['row']) && $taskInfo['row'] > $maxRow) {
                    $maxRow = $taskInfo['row'];
                }
            }
        }

        return $maxRow + 1;
    }
}
