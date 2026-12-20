<?php

namespace App\Filament\Widgets;

use App\Models\Expense;
use App\Models\Income;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class FinancialOverviewWidget extends BaseWidget
{
    protected function getStats(): array
    {
        $now = now();
        $month = $now->month;
        $year = $now->year;

        $totals = Income::cashLedger()
            ->whereMonth('income_date', $month)
            ->whereYear('income_date', $year)
            ->selectRaw('SUM(CASE WHEN invoice_id IS NOT NULL THEN amount ELSE 0 END) AS receipts')
            ->selectRaw('SUM(CASE WHEN invoice_id IS NULL THEN amount ELSE 0 END) AS manual')
            ->first();

        $invoiceIncome = $totals->receipts ?? 0;
        $manualIncome = $totals->manual ?? 0;
        $totalIncome = $invoiceIncome + $manualIncome;

        // Pengeluaran: single source = expenses
        $totalExpense = Expense::whereMonth('expense_date', $month)
            ->whereYear('expense_date', $year)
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
