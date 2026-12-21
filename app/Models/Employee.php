<?php

namespace App\Models;

use App\Enums\EmployeeRole;
use App\Support\DonoPromptCache;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    use HasUuids, LogsActivity;

    protected $fillable = ['user_id', 'nik', 'name', 'birth_date', 'position', 'role', 'phone_number', 'telegram_chat_id', 'base_salary', 'bpjs_allowance', 'is_active'];

    protected $casts = [
        'birth_date' => 'date',
        'role' => EmployeeRole::class,
    ];

    protected static function booted(): void
    {
        static::saved(fn () => DonoPromptCache::forgetEmployeeNames());
        static::deleted(fn () => DonoPromptCache::forgetEmployeeNames());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class);
    }

    public function cashbons(): HasMany
    {
        return $this->hasMany(Cashbon::class);
    }

    public function logbooks(): HasMany
    {
        return $this->hasMany(Logbook::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'task_employee');
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    /**
     * Get maximum cashbon allowance per month (35% of base salary)
     */
    public function getMaxCashbonPerMonth(): float
    {
        return $this->base_salary * 0.35;
    }

    /**
     * Get total cashbon amount for current month (pending + approved + paid)
     */
    public function getCurrentMonthCashbonTotal(): float
    {
        $currentMonth = now()->startOfMonth();
        $currentMonthEnd = now()->endOfMonth();

        return $this->cashbons()
            ->where('is_term_loan', false)
            ->whereBetween('request_date', [$currentMonth, $currentMonthEnd])
            ->whereIn('status', ['pending', 'approved', 'paid'])
            ->sum('amount');
    }

    /**
     * Get remaining cashbon allowance for current month
     */
    public function getRemainingCashbonAllowance(): float
    {
        $maxAllowance = $this->getMaxCashbonPerMonth();
        $used = $this->getCurrentMonthCashbonTotal();
        $remaining = $maxAllowance - $used;

        return max(0, $remaining); // Don't return negative
    }

    /**
     * Check if cashbon amount exceeds monthly allowance
     */
    public function canRequestCashbon(float $amount): bool
    {
        $remaining = $this->getRemainingCashbonAllowance();

        return $amount <= $remaining;
    }

    public function isTechnical(): bool
    {
        return $this->role === EmployeeRole::Technical;
    }

    public function isFinance(): bool
    {
        return $this->role === EmployeeRole::Finance;
    }

    public function isSupervisor(): bool
    {
        return $this->role === EmployeeRole::Supervisor;
    }

    /**
     * Supervisor memantau seluruh karyawan aktif (tim lapangan).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Employee>
     */
    public function supervisedEmployees()
    {
        if (! $this->isSupervisor()) {
            return collect();
        }

        return static::query()
            ->where('is_active', true)
            ->where('id', '!=', $this->id)
            ->orderBy('name')
            ->get();
    }
}
