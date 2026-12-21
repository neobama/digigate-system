<?php

namespace App\Filament\Widgets;

use App\Models\Expense;
use App\Models\Income;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class FinancialOverviewWidget extends BaseWidget
{
    protected static ?string $pollingInterval = '30s';

    protected function getStats(): array
    {
        $month = now()->startOfMonth();
        $start = $month->toDateString();
        $end = $month->copy()->addMonth()->toDateString();

        $totals = Income::cashLedger()
            ->where('income_date', '>=', $start)
            ->where('income_date', '<', $end)
            ->selectRaw('SUM(CASE WHEN invoice_id IS NOT NULL THEN amount ELSE 0 END) AS receipts')
            ->selectRaw('SUM(CASE WHEN invoice_id IS NULL THEN amount ELSE 0 END) AS manual')
            ->toBase()->first();

        $invoiceIncome = $totals->receipts ?? 0;
        $manualIncome = $totals->manual ?? 0;
        $totalIncome = $invoiceIncome + $manualIncome;

        // Pengeluaran: single source = expenses
        $totalExpense = Expense::where('expense_date', '>=', $start)
            ->where('expense_date', '<', $end)
            ->sum('amount');

        $profit = $totalIncome - $totalExpense;

        return [
            Stat::make('Total Pemasukan Bulan Ini', 'Rp '.number_format($totalIncome, 0, ',', '.'))
                ->description('Invoice: '.number_format($invoiceIncome, 0, ',', '.').' | Manual: '.number_format($manualIncome, 0, ',', '.'))
                ->descriptionIcon('heroicon-m-arrow-trending-up')
                ->color('success'),

            Stat::make('Total Pengeluaran Bulan Ini', 'Rp '.number_format($totalExpense, 0, ',', '.'))
                ->descriptionIcon('heroicon-m-arrow-trending-down')
                ->color('danger'),

            Stat::make('Selisih Bulan Ini', 'Rp '.number_format($profit, 0, ',', '.'))
                ->description('Pemasukan dikurangi pengeluaran')
                ->descriptionIcon($profit >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                ->color($profit >= 0 ? 'success' : 'danger'),
        ];
    }
}
