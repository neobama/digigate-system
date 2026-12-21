<?php

namespace App\Services;

use App\Models\BudgetRequest;
use App\Models\Cashbon;
use App\Models\LeaveRequest;
use App\Models\Reimbursement;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ApprovalCenter
{
    public const TYPES = [
        'cashbon' => 'Kasbon',
        'reimbursement' => 'Reimbursement',
        'budget' => 'Anggaran',
        'leave' => 'Izin, cuti & lembur',
    ];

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

    /** @return list<string> */
    public function allowedTypes(?User $user = null): array
    {
        if ($this->isAdmin($user)) {
            return array_keys(self::TYPES);
        }

        return $this->isSupervisor($user) ? ['leave'] : [];
    }

    public function pendingQuery(string $type, ?User $user = null): Builder
    {
        $query = match ($type) {
            'cashbon' => Cashbon::query()->where('is_term_loan', false),
            'reimbursement' => Reimbursement::query(),
            'budget' => BudgetRequest::query(),
            'leave' => LeaveRequest::query(),
            default => throw new InvalidArgumentException('Jenis pengajuan tidak dikenal.'),
        };

        $query->where('status', 'pending')->with('employee:id,name');

        if ($type === 'leave' && ! $this->isAdmin($user) && $this->isSupervisor($user)) {
            $query->where('employee_id', '!=', $user?->employee?->id ?? auth()->user()?->employee?->id);
        }

        return $query;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function pending(?string $type = null, ?User $user = null): Collection
    {
        $types = $this->allowedTypes($user);
        if ($type !== null && $type !== '' && $type !== 'all') {
            $types = in_array($type, $types, true) ? [$type] : [];
        }

        $rows = collect();
        foreach ($types as $kind) {
            foreach ($this->pendingQuery($kind, $user)->orderBy('created_at')->get() as $record) {
                $rows->push($this->present($kind, $record));
            }
        }

        return $rows->sortBy('created_at')->values();
    }

    /**
     * Pending requests for scheduled reminders. Console commands have no signed-in user,
     * so this list follows the admin scope without checking panel access.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function pendingForAdminReminder(): Collection
    {
        $rows = collect();
        foreach (array_keys(self::TYPES) as $kind) {
            $query = match ($kind) {
                'cashbon' => Cashbon::query()->where('is_term_loan', false),
                'reimbursement' => Reimbursement::query(),
                'budget' => BudgetRequest::query(),
                'leave' => LeaveRequest::query(),
            };
            foreach ($query->where('status', 'pending')->with('employee:id,name')->orderBy('created_at')->get() as $record) {
                $rows->push($this->present($kind, $record));
            }
        }

        return $rows->sortBy('created_at')->values();
    }

    /** @return array<string, int> */
    public function counts(?User $user = null): array
    {
        $counts = [];
        foreach ($this->allowedTypes($user) as $type) {
            $counts[$type] = $this->pendingQuery($type, $user)->count();
        }

        return $counts;
    }

    public function canDecide(string $type, Model $record, ?User $user = null): bool
    {
        if (! in_array($type, $this->allowedTypes($user), true) || $record->status !== 'pending') {
            return false;
        }

        if ($type === 'cashbon' && $record instanceof Cashbon && $record->is_term_loan) {
            return false;
        }

        if ($type === 'leave' && ! $this->isAdmin($user)) {
            $employeeId = ($user ?? auth()->user())?->employee?->id;

            return $employeeId !== null && $record->employee_id !== $employeeId;
        }

        return true;
    }

    public function decide(string $type, string $id, string $decision, ?string $notes = null, ?User $user = null): void
    {
        $user ??= auth()->user();
        if (! in_array($decision, ['approved', 'rejected'], true) || ! Str::isUuid($id)) {
            throw new InvalidArgumentException('Keputusan pengajuan tidak valid.');
        }
        if (! in_array($type, $this->allowedTypes($user), true)) {
            abort(403);
        }
        if ($type === 'leave' && $decision === 'rejected' && blank(trim((string) $notes))) {
            throw new InvalidArgumentException('Isi alasan penolakan.');
        }

        $model = $this->model($type);
        $record = $model::query()->findOrFail($id);
        if (! $this->canDecide($type, $record, $user)) {
            throw new InvalidArgumentException('Pengajuan ini tidak dapat diproses oleh akun Anda, atau statusnya sudah berubah.');
        }

        if ($type !== 'leave') {
            app(PaymentRequestService::class)->transition($record, $decision);

            return;
        }

        $changed = DB::transaction(function () use ($id, $decision, $notes, $user) {
            $leave = LeaveRequest::query()->lockForUpdate()->findOrFail($id);
            if (! $this->canDecide('leave', $leave, $user)) {
                throw new InvalidArgumentException('Status pengajuan sudah berubah. Muat ulang data.');
            }

            $leave->update([
                'status' => $decision,
                'reviewed_by' => $user?->id,
                'reviewed_at' => now(),
                'review_notes' => filled($notes) ? trim((string) $notes) : null,
            ]);

            return $leave;
        });

        DB::afterCommit(fn () => rescue(fn () => app(TelegramNotifier::class)->leaveRequestStatusChanged($changed->fresh())));
    }

    /** @return class-string<Model> */
    public function model(string $type): string
    {
        return match ($type) {
            'cashbon' => Cashbon::class,
            'reimbursement' => Reimbursement::class,
            'budget' => BudgetRequest::class,
            'leave' => LeaveRequest::class,
            default => throw new InvalidArgumentException('Jenis pengajuan tidak dikenal.'),
        };
    }

    /** @return array<string, mixed> */
    private function present(string $type, Model $record): array
    {
        $created = $record->created_at ? Carbon::parse($record->created_at) : now();
        $disk = config('filesystems.default') === 's3' ? 's3_public' : 'public';
        $file = fn (?string $path) => filled($path) ? Storage::disk($disk)->url($path) : null;

        [$title, $detail, $amount, $attachments] = match ($type) {
            'cashbon' => [
                $record->reason,
                $record->request_date?->translatedFormat('d M Y'),
                (float) $record->amount,
                [],
            ],
            'reimbursement' => [
                $record->purpose,
                trim(($record->expense_date?->translatedFormat('d M Y') ?? '').($record->description ? ' · '.$record->description : '')),
                (float) $record->amount,
                array_filter(['Bukti pembayaran' => $file($record->proof_of_payment)]),
            ],
            'budget' => [
                $record->budget_name,
                trim((string) $record->budget_detail.($record->recipient_account ? ' · Rekening: '.$record->recipient_account : '')),
                (float) $record->amount,
                array_filter([
                    'Invoice' => $file($record->invoice),
                    'Bukti pembayaran' => $file($record->proof_of_payment),
                ]),
            ],
            'leave' => [
                ($record->type?->label() ?? 'Pengajuan').' · '.$record->start_date?->translatedFormat('d M Y')
                    .($record->end_date && ! $record->end_date->isSameDay($record->start_date) ? ' – '.$record->end_date->translatedFormat('d M Y') : ''),
                trim((string) $record->reason.($record->hours ? ' · '.$record->hours.' jam' : '')),
                null,
                [],
            ],
        };

        $hoursWaiting = (int) $created->diffInHours(now());

        return [
            'key' => $type.':'.$record->id,
            'type' => $type,
            'type_label' => self::TYPES[$type],
            'id' => (string) $record->id,
            'employee' => $record->employee?->name ?? 'Karyawan tidak ditemukan',
            'title' => $title ?: self::TYPES[$type],
            'detail' => $detail,
            'amount' => $amount,
            'attachments' => $attachments,
            'created_at' => $created,
            'waiting' => $hoursWaiting < 1
                ? 'kurang dari 1 jam'
                : ($hoursWaiting < 24 ? $hoursWaiting.' jam' : intdiv($hoursWaiting, 24).' hari'),
            'overdue' => $hoursWaiting >= 24,
        ];
    }
}
