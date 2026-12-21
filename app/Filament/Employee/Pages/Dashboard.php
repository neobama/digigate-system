<?php

namespace App\Filament\Employee\Pages;

use App\Enums\EmployeeRole;
use App\Filament\Employee\Resources\ExpenseResource;
use App\Filament\Employee\Resources\IncomeResource;
use App\Filament\Employee\Resources\InvoiceResource;
use App\Filament\Employee\Widgets\CashbonAllowanceWidget;
use App\Filament\Employee\Widgets\EmployeeTaskCalendarWidget;
use App\Filament\Employee\Widgets\StockSummaryWidget;
use App\Filament\Employee\Widgets\UnassembledInvoicesWidget;
use App\Models\BudgetRequest;
use App\Models\Cashbon;
use App\Models\LeaveRequest;
use App\Models\Reimbursement;
use App\Services\AttendanceWorkingHoursService;
use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Support\Facades\DB;

class Dashboard extends BaseDashboard
{
    protected static string $view = 'filament.employee.pages.dashboard';

    protected static ?string $navigationLabel = 'Hari ini';

    protected static ?string $title = 'Hari ini';

    public string $detail = '';

    public function getHeading(): string
    {
        return '';
    }

    protected function getViewData(): array
    {
        $employee = auth()->user()?->employee;
        abort_unless($employee, 403);
        $today = now()->locale('id');
        $date = $today->toDateString();
        $tasks = $employee->tasks()
            ->withPivot('proof_images')
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)
            ->where('status', '!=', 'cancelled')
            ->orderByRaw("CASE WHEN status = 'completed' THEN 1 ELSE 0 END")
            ->orderBy('end_date')->orderBy('start_time')->orderBy('tasks.id')
            ->limit(6)->get(['tasks.id', 'title', 'start_time', 'end_date', 'status']);

        $latest = fn (string $model) => $model::where('employee_id', $employee->id)
            ->latest()->orderByDesc('id')->limit(1)->select('status');
        $requests = DB::query()
            ->selectSub($latest(LeaveRequest::class), 'leave_status')
            ->selectSub($latest(Reimbursement::class), 'reimbursement')
            ->selectSub($latest(BudgetRequest::class), 'budget')
            ->selectSub($latest(Cashbon::class), 'cashbon')
            ->first();
        $create = ['tableAction' => 'create'];

        return [
            'employee' => $employee,
            'today' => $today,
            'attendance' => app(AttendanceWorkingHoursService::class)->dailySummary($employee, $today),
            'attendanceUrl' => MyAttendance::getUrl(),
            'tasks' => $tasks,
            'calendarUrl' => MyTasks::getUrl(),
            'shortcuts' => [
                ['Logbook', 'pencil-square', 'blue', MyLogbook::getUrl($create)],
                ['Izin & cuti', 'calendar-days', 'teal', MyLeaveRequest::getUrl($create)],
                ['Reimbursement', 'receipt-percent', 'violet', MyReimbursement::getUrl($create)],
                ['Anggaran', 'wallet', 'orange', MyBudgetRequest::getUrl($create)],
            ],
            'requests' => [
                ['Izin, cuti & lembur', $requests->leave_status, MyLeaveRequest::getUrl()],
                ['Reimbursement', $requests->reimbursement, MyReimbursement::getUrl()],
                ['Anggaran', $requests->budget, MyBudgetRequest::getUrl()],
                ['Kasbon', $requests->cashbon, MyCashbon::getUrl()],
            ],
            'teamPending' => $employee->isSupervisor()
                ? LeaveRequest::where('employee_id', '!=', $employee->id)->where('status', 'pending')->count()
                : null,
            'roleLinks' => match ($employee->role) {
                EmployeeRole::Finance => [
                    'Pemasukan' => IncomeResource::getUrl(),
                    'Pengeluaran' => ExpenseResource::getUrl(),
                    'Invoice' => InvoiceResource::getUrl(),
                ],
                EmployeeRole::Technical => [
                    'Invoice' => TechnicalInvoices::getUrl(),
                    'Cek perakitan' => MyAssembly::getUrl(),
                ],
                EmployeeRole::Employee => ['Cek perakitan' => MyAssembly::getUrl()],
                default => [],
            },
            'details' => [
                'cashbon' => ['Jatah kasbon', 'banknotes', CashbonAllowanceWidget::class],
                'calendar' => ['Kalender', 'calendar-days', EmployeeTaskCalendarWidget::class],
                'stock' => ['Stok', 'cube', StockSummaryWidget::class],
                'assembly' => ['Siap dirakit', 'cpu-chip', UnassembledInvoicesWidget::class],
            ],
        ];
    }
}
