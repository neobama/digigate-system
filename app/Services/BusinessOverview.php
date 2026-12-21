<?php

namespace App\Services;

use App\Models\BudgetRequest;
use App\Models\Cashbon;
use App\Models\Expense;
use App\Models\Income;
use App\Models\Invoice;
use App\Models\LeaveRequest;
use App\Models\Reimbursement;
use App\Models\Task;
use App\Models\WarrantyClaim;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class BusinessOverview
{
    /** Group the same cash ledger as the finance report; never count invoice summaries as receipts. */
    public function snapshot(Carbon $today, int $months = 6): array
    {
        $month = $today->copy()->startOfMonth();
        $first = $month->copy()->subMonths(($months === 12 ? 12 : 6) - 1);
        $start = $first->toDateString();
        $end = $month->copy()->addMonth()->toDateString();

        $income = Income::cashLedger()
            ->where('income_date', '>=', $start)->where('income_date', '<', $end)
            ->selectRaw('SUBSTR(income_date, 1, 7) AS period, SUM(amount) AS total')
            ->selectRaw('SUM(CASE WHEN invoice_id IS NOT NULL THEN amount ELSE 0 END) AS receipts')
            ->groupBy('period')->toBase()->get()->keyBy('period');
        $expenses = Expense::query()
            ->where('expense_date', '>=', $start)->where('expense_date', '<', $end)
            ->selectRaw('SUBSTR(expense_date, 1, 7) AS period, SUM(amount) AS total')
            ->groupBy('period')->toBase()->pluck('total', 'period');

        $series = [];
        for ($date = $first->copy(); $date <= $month; $date->addMonth()) {
            $key = $date->format('Y-m');
            $series[] = [
                'month' => $date->copy()->locale('id'),
                'income' => (float) ($income[$key]->total ?? 0),
                'expense' => (float) ($expenses[$key] ?? 0),
                'receipts' => (float) ($income[$key]->receipts ?? 0),
            ];
        }

        $unpaid = Invoice::awaitingPayment();
        $counts = DB::query()
            ->selectSub((clone $unpaid)->selectRaw('SUM(total_amount - COALESCE(amount_paid, 0))'), 'outstanding')
            ->selectSub($unpaid->selectRaw('COUNT(*)'), 'unpaid')
            ->selectSub(Invoice::where('invoice_date', '>=', $month->toDateString())->where('invoice_date', '<', $end)->selectRaw('COUNT(*)'), 'issued')
            ->selectSub(Invoice::withAssemblySlots()->selectRaw('COUNT(*)'), 'assembly')
            ->selectSub(Invoice::awaitingDispatch()->selectRaw('COUNT(*)'), 'awaiting_dispatch')
            ->selectSub(Invoice::awaitingReceipt()->selectRaw('COUNT(*)'), 'awaiting_receipt')
            ->selectSub(Task::overdue()->selectRaw('COUNT(*)'), 'overdue')
            ->selectSub(WarrantyClaim::where('status', 'pending')->selectRaw('COUNT(*)'), 'claims')
            ->selectSub(BudgetRequest::where('status', 'paid')->whereNull('realization_submitted_at')->selectRaw('COUNT(*)'), 'unreported')
            ->selectSub(BudgetRequest::where('status', 'pending')->selectRaw('COUNT(*)'), 'budget')
            ->selectSub(Reimbursement::where('status', 'pending')->selectRaw('COUNT(*)'), 'reimbursements')
            ->selectSub(Cashbon::where('status', 'pending')->selectRaw('COUNT(*)'), 'cashbon')
            ->selectSub(LeaveRequest::where('status', 'pending')->selectRaw('COUNT(*)'), 'leave')
            ->first();

        return [
            'series' => $series,
            'current' => $series[count($series) - 1],
            'previous' => $series[count($series) - 2],
            'counts' => $counts,
        ];
    }
}
