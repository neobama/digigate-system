<?php

namespace App\Filament\Pages;

use App\Filament\Resources\BudgetRequestResource;
use App\Filament\Resources\CashbonResource;
use App\Filament\Resources\ExpenseResource;
use App\Filament\Resources\IncomeResource;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\LeaveRequestResource;
use App\Filament\Resources\ReimbursementResource;
use App\Filament\Resources\TaskResource;
use App\Filament\Resources\WarrantyClaimResource;
use App\Filament\Widgets\StockSummaryWidget;
use App\Filament\Widgets\TaskCalendarWidget;
use App\Services\BusinessOverview;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    protected static string $view = 'filament.pages.dashboard';

    protected static ?string $navigationLabel = 'Beranda';

    protected static ?string $title = 'Ringkasan bisnis';

    public int $months = 6;

    public string $detail = '';

    public function getHeading(): string
    {
        return '';
    }

    protected function getViewData(): array
    {
        $today = now()->locale('id');
        $data = app(BusinessOverview::class)->snapshot($today, $this->months);
        $counts = $data['counts'];
        $range = [
            'date_from' => $today->copy()->startOfMonth()->toDateString(),
            'date_to' => $today->copy()->endOfMonth()->toDateString(),
        ];
        $pending = ['tableFilters' => ['status' => ['value' => 'pending']]];
        $filter = fn (string $key) => ['tableFilters' => [$key => ['isActive' => true]]];
        $incomeUrl = fn (string $source, array $dates) => IncomeResource::getUrl(parameters: [
            'tableFilters' => ['income_date' => $dates, 'source' => ['value' => $source]],
        ]);
        $lastMonth = $data['previous']['month'];

        return $data + [
            'today' => $today,
            'createUrl' => InvoiceResource::canCreate() ? InvoiceResource::getUrl('create') : null,
            'incomeUrl' => IncomeResource::getUrl(parameters: ['tableFilters' => ['income_date' => $range]]),
            'receiptsUrl' => $incomeUrl('invoice', $range),
            'manualUrl' => $incomeUrl('manual', $range),
            'previousUrl' => $incomeUrl('invoice', [
                'date_from' => $lastMonth->toDateString(),
                'date_to' => $lastMonth->copy()->endOfMonth()->toDateString(),
            ]),
            'expenseUrl' => ExpenseResource::getUrl(parameters: ['tableFilters' => ['expense_date' => $range]]),
            'reportUrl' => FinancialReport::getUrl(),
            'unpaidUrl' => InvoiceResource::getUrl(parameters: $filter('unpaid')),
            'issuedUrl' => InvoiceResource::getUrl(parameters: ['tableFilters' => [
                'invoice_date' => ['month' => $today->month, 'year' => $today->year],
            ]]),
            'approvals' => [
                ['Kasbon', $counts->cashbon, CashbonResource::getUrl(parameters: $pending)],
                ['Reimbursement', $counts->reimbursements, ReimbursementResource::getUrl(parameters: $pending)],
                ['Anggaran', $counts->budget, BudgetRequestResource::getUrl(parameters: $pending)],
                ['Izin, cuti & lembur', $counts->leave, LeaveRequestResource::getUrl(parameters: $pending)],
            ],
            'actions' => [
                ['Pesanan belum terkirim', $counts->awaiting_dispatch, InvoiceResource::getUrl(parameters: $filter('awaiting_dispatch')), 'truck', 'blue'],
                ['Perlu konfirmasi penerimaan', $counts->awaiting_receipt, InvoiceResource::getUrl(parameters: $filter('awaiting_receipt')), 'clipboard-document-check', 'teal'],
                ['Perakitan belum lengkap', $counts->assembly, InvoiceResource::getUrl(parameters: $filter('ready_for_assembly')), 'cpu-chip', 'blue'],
                ['Anggaran belum direalisasikan', $counts->unreported, BudgetRequestResource::getUrl(parameters: $filter('unreported')), 'wallet', 'violet'],
                ['Klaim garansi baru', $counts->claims, WarrantyClaimResource::getUrl(parameters: $pending), 'wrench-screwdriver', 'teal'],
                ['Pekerjaan lewat tenggat', $counts->overdue, TaskResource::getUrl(parameters: $filter('overdue')), 'clock', 'rose'],
            ],
            'details' => [
                'calendar' => ['Kalender pekerjaan', 'calendar-days', TaskCalendarWidget::class],
                'stock' => ['Stok komponen', 'cube', StockSummaryWidget::class],
            ],
        ];
    }
}
