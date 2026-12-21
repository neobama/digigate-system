<?php

namespace App\Filament\Widgets;

use App\Models\Income;
use App\Models\Invoice;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class InvoiceStatsWidget extends BaseWidget
{
    protected static ?string $pollingInterval = '30s';

    protected function getStats(): array
    {
        $month = now()->startOfMonth();
        $lastMonth = $month->copy()->subMonth();
        $start = $month->toDateString();
        $end = $month->copy()->addMonth()->toDateString();

        // Cash basis: both months use the same ledger, including instalments.
        $payments = Income::cashLedger()
            ->whereNotNull('invoice_id')
            ->where('income_date', '>=', $lastMonth->toDateString())
            ->where('income_date', '<', $end)
            ->selectRaw('SUM(CASE WHEN income_date >= ? THEN amount ELSE 0 END) AS this_month', [$start])
            ->selectRaw('SUM(CASE WHEN income_date < ? THEN amount ELSE 0 END) AS last_month', [$start])
            ->toBase()->first();

        $pending = Invoice::whereIn('status', ['proforma', 'partially_paid'])->count();
        $issued = Invoice::where('invoice_date', '>=', $start)->where('invoice_date', '<', $end)->count();

        return [
            Stat::make('Pembayaran Invoice Bulan Ini', 'Rp '.number_format($payments->this_month ?? 0, 0, ',', '.'))
                ->description('Total pembayaran masuk (termasuk partial)')
                ->descriptionIcon('heroicon-m-arrow-trending-up')
                ->color('success'),

            Stat::make('Pembayaran Invoice Bulan Lalu', 'Rp '.number_format($payments->last_month ?? 0, 0, ',', '.'))
                ->description('Bulan '.$lastMonth->translatedFormat('F Y'))
                ->descriptionIcon('heroicon-m-calendar')
                ->color('info'),

            Stat::make('Menunggu Pelunasan', $pending)
                ->description('Proforma + partial')
                ->descriptionIcon('heroicon-m-clock')
                ->color('warning'),

            Stat::make('Total Invoice Bulan Ini', $issued)
                ->description('Semua status')
                ->descriptionIcon('heroicon-m-document-text')
                ->color('primary'),
        ];
    }
}
