<?php

namespace App\Services;

use App\Models\BudgetRequest;
use App\Models\Cashbon;
use App\Models\Reimbursement;
use App\Models\SalaryPayment;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class PaymentRequestService
{
    public function transition(BudgetRequest|Cashbon|Reimbursement $request, string $status): void
    {
        $required = match ($status) {
            'approved', 'rejected' => 'pending',
            'paid' => 'approved',
            default => throw new InvalidArgumentException('Status pengajuan tidak valid.'),
        };

        DB::transaction(function () use ($request, $required, $status) {
            $current = $request->newQuery()->lockForUpdate()->findOrFail($request->id);
            if ($current->status !== $required) {
                throw new InvalidArgumentException('Status pengajuan sudah berubah: '.$current->status.'. Muat ulang data.');
            }

            // The observer writes the expense synchronously, before commit.
            $current->update($status === 'paid'
                ? ['status' => $status, 'paid_at' => now()]
                : ['status' => $status]);
        });
    }

    public function paySalary(SalaryPayment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $current = SalaryPayment::lockForUpdate()->findOrFail($payment->id);
            if ($current->status !== 'draft') {
                throw new InvalidArgumentException('Gaji sudah diproses. Periksa riwayat pembayaran.');
            }

            $current->update(['status' => 'paid', 'paid_at' => now()]);
            if (! app(ExpenseRecognitionService::class)->ensureForSalaryPayment($current)) {
                throw new RuntimeException('Pengeluaran gaji gagal dicatat.');
            }

            DB::afterCommit(fn () => rescue(fn () => app(TelegramNotifier::class)->salaryPaid($current)));
        });
    }
}
