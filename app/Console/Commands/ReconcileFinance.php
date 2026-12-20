<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileFinance extends Command
{
    protected $signature = 'finance:reconcile {--details : Tampilkan ID yang perlu diperiksa}';

    protected $description = 'Periksa pembayaran, pemasukan dan pengeluaran tanpa mengubah data';

    public function handle(): int
    {
        $issues = 0;
        $payments = DB::table('invoice_payments')
            ->selectRaw('invoice_id, SUM(amount) AS received, MIN(amount) AS smallest')
            ->groupBy('invoice_id');

        $invoices = DB::table('invoices as i')
            ->leftJoinSub($payments, 'p', 'p.invoice_id', '=', 'i.id')
            ->leftJoin('incomes as inc', 'inc.invoice_id', '=', 'i.id')
            ->select('i.id', 'i.total_amount', 'i.amount_paid', 'i.status', 'p.received', 'p.smallest', 'inc.amount as income');

        foreach ($invoices->cursor() as $row) {
            $paid = round((float) $row->received, 2);
            $total = round((float) $row->total_amount, 2);
            $problems = [];
            if ($row->smallest !== null && $row->smallest <= 0) {
                $problems[] = 'nominal pembayaran tidak valid';
            }
            if ($paid > $total) {
                $problems[] = 'melebihi tagihan';
            }
            if ($paid !== (float) $row->amount_paid) {
                $problems[] = 'saldo pembayaran berbeda';
            }
            $validStatus = match ($row->status) {
                'proforma', 'cancelled' => $paid === 0.0,
                'partially_paid' => $paid > 0 && $paid < $total,
                'paid', 'delivered' => $paid === $total,
                default => false,
            };
            if (! $validStatus) {
                $problems[] = 'status tidak sesuai';
            }
            if ($paid > 0 ? (float) $row->income !== $paid : $row->income !== null) {
                $problems[] = 'ringkasan pemasukan tidak sesuai';
            }
            if ($problems !== []) {
                $issues++;
                $this->detail("invoice {$row->id}: ".implode('; ', $problems));
            }
        }
        $this->line("Invoice bermasalah: {$issues}");

        foreach ([
            'cashbons' => 'cashbon_id',
            'reimbursements' => 'reimbursement_id',
            'budget_requests' => 'budget_request_id',
            'salary_payments' => null,
        ] as $table => $foreignKey) {
            $sources = DB::table("{$table} as s")
                ->leftJoin('expenses as e', $foreignKey ? "e.{$foreignKey}" : 'e.id', '=', $foreignKey ? 's.id' : 's.expense_id')
                ->select('s.id', 's.status', 'e.amount as expense');
            if ($table === 'budget_requests') {
                $sources->selectRaw('CASE WHEN s.realization_submitted_at IS NOT NULL THEN COALESCE(s.realized_amount, s.amount) ELSE s.amount END AS expected');
            } else {
                $sources->addSelect($foreignKey ? 's.amount as expected' : 's.net_salary as expected');
            }

            $count = 0;
            foreach ($sources->cursor() as $source) {
                $expected = $source->status === 'paid' ? (float) $source->expected : null;
                $actual = $source->expense === null ? null : (float) $source->expense;
                if ($expected !== $actual) {
                    $count++;
                    $this->detail("{$table} {$source->id}: pengeluaran tidak sesuai");
                }
            }
            $this->line("{$table} bermasalah: {$count}");
            $issues += $count;
        }

        $this->info("Total temuan: {$issues}. Tidak ada data yang diubah.");

        return $issues === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function detail(string $message): void
    {
        if ($this->option('details')) {
            $this->warn($message);
        }
    }
}
