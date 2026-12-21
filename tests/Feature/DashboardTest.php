<?php

namespace Tests\Feature;

use App\Filament\Employee\Pages\Dashboard as EmployeeDashboard;
use App\Filament\Employee\Pages\MyTasks;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\User;
use App\Services\BusinessOverview;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->travelTo(now()->setDate(2026, 12, 21)->setTime(11, 0));
        DB::statement('CREATE TABLE users (id TEXT PRIMARY KEY, name TEXT, email TEXT)');
        DB::statement('CREATE TABLE employees (id TEXT PRIMARY KEY, user_id TEXT, name TEXT, role TEXT, is_active INTEGER)');
        DB::statement('CREATE TABLE invoices (id TEXT PRIMARY KEY, invoice_number TEXT, amount_paid NUMERIC, total_amount NUMERIC,
            invoice_date TEXT, status TEXT, items TEXT, client_name TEXT)');
        (require database_path('migrations/2026_12_21_234100_add_assembly_completed_manually_to_invoices.php'))->up();
        (require database_path('migrations/2026_12_22_001000_add_delivery_receipt_to_invoices.php'))->up();
        DB::statement('CREATE TABLE assemblies (invoice_id TEXT)');
        DB::statement('CREATE TABLE incomes (id TEXT, invoice_id TEXT, description TEXT, amount NUMERIC, income_date TEXT)');
        DB::statement('CREATE TABLE invoice_payments (id TEXT, invoice_id TEXT, paid_at TEXT, amount NUMERIC)');
        DB::statement('CREATE TABLE expenses (amount NUMERIC, expense_date TEXT)');
        DB::statement('CREATE TABLE warranty_claims (status TEXT)');
        DB::statement('CREATE TABLE tasks (id TEXT PRIMARY KEY, title TEXT, status TEXT, start_date TEXT, end_date TEXT, start_time TEXT)');
        DB::statement('CREATE TABLE task_employee (employee_id TEXT, task_id TEXT, proof_images TEXT,
            notes TEXT, proof_uploaded_at TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE attendances (id TEXT, employee_id TEXT, recorded_at TEXT, type TEXT, status TEXT,
            is_within_radius INTEGER, change_request_note TEXT, proposed_recorded_at TEXT)');
        foreach (['budget_requests', 'cashbons', 'leave_requests', 'reimbursements'] as $table) {
            DB::statement("CREATE TABLE $table (id TEXT, employee_id TEXT, created_at TEXT, status TEXT, realization_submitted_at TEXT)");
        }
        (require database_path('migrations/2025_12_25_000003_create_documents_table.php'))->up();
        DB::table('users')->insert(['id' => 'u', 'name' => 'Raka Pratama', 'email' => 'raka@example.test']);
        $this->actingAs(User::firstOrFail());
    }

    protected function business(): void
    {
        DB::table('invoices')->insert([
            ['id' => 'a', 'invoice_number' => 'INV-001', 'amount_paid' => 8200000, 'total_amount' => 10000000, 'invoice_date' => '2026-11-01', 'status' => 'partially_paid'],
            ['id' => 'b', 'invoice_number' => 'INV-002', 'amount_paid' => 5000000, 'total_amount' => 5000000, 'invoice_date' => '2026-12-01', 'status' => 'paid'],
            ['id' => 'c', 'invoice_number' => 'INV-003', 'amount_paid' => 0, 'total_amount' => 9000000, 'invoice_date' => '2026-12-02', 'status' => 'cancelled'],
        ]);
        DB::table('invoice_payments')->insert([
            ['id' => 'dp', 'invoice_id' => 'a', 'paid_at' => '2026-11-30', 'amount' => 2500000],
            ['id' => 'p', 'invoice_id' => 'a', 'paid_at' => '2026-12-10', 'amount' => 5700000],
            ['id' => 'q', 'invoice_id' => 'b', 'paid_at' => '2026-12-12', 'amount' => 5000000],
            ['id' => 'r', 'invoice_id' => 'c', 'paid_at' => '2026-12-15', 'amount' => 9000000],
        ]);
        DB::table('incomes')->insert(['id' => 'linked', 'invoice_id' => 'a', 'amount' => 8200000, 'income_date' => '2026-12-10']);
        DB::table('incomes')->insert(['id' => 'manual', 'amount' => 200000, 'income_date' => '2026-12-01']);
        DB::table('expenses')->insert(['amount' => 3950000, 'expense_date' => '2026-12-21']);
        DB::table('expenses')->insert(['amount' => 2000000, 'expense_date' => '2027-01-01']);
        DB::table('budget_requests')->insert(['status' => 'paid']);
        DB::table('tasks')->insert(['id' => 'expired', 'status' => 'failed', 'end_date' => '2026-12-20']);
    }

    protected function employee(string $role = 'employee'): void
    {
        DB::table('employees')->insert(['id' => 'e', 'user_id' => 'u', 'name' => 'Raka Pratama', 'role' => $role, 'is_active' => 1]);
        auth()->user()->unsetRelation('employee');
        Filament::setCurrentPanel(Filament::getPanel('employee'));
        DB::table('tasks')->insert([
            ['id' => 'today', 'title' => 'Instalasi perangkat', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'status' => 'pending'],
            ['id' => 'other', 'title' => 'Pekerjaan orang lain', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'status' => 'pending'],
        ]);
        DB::table('task_employee')->insert(['employee_id' => 'e', 'task_id' => 'today']);
        DB::table('task_employee')->insert(['employee_id' => 'other', 'task_id' => 'other']);
        DB::table('leave_requests')->insert(['employee_id' => 'other', 'status' => 'pending']);
        DB::table('reimbursements')->insert(['employee_id' => 'other', 'status' => 'rejected']);
        DB::table('reimbursements')->insert(['employee_id' => 'e', 'status' => 'approved']);
    }

    public function test_admin_layout_loads_the_shared_theme_and_grouped_navigation(): void
    {
        $this->get(Dashboard::getUrl())->assertOk()->assertSee('digigate.css')->assertSee('Operasional')
            ->assertSee('Ringkasan bisnis')->assertSee('Perakitan');
    }

    public function test_employee_layout_loads_the_personal_dashboard(): void
    {
        $this->employee();
        $this->get(EmployeeDashboard::getUrl())->assertOk()->assertSee('digigate.css')
            ->assertSee('Tugas saya hari ini')->assertSee('Pengajuan')->assertDontSee('Laporan Keuangan')
            ->assertSee('Cek perakitan')->assertDontSee('/employee/technical-invoices', false);
    }

    public function test_technical_employee_has_assembly_and_read_only_invoice_shortcuts(): void
    {
        $this->employee('technical');
        $this->get(EmployeeDashboard::getUrl())->assertOk()
            ->assertSee('Cek perakitan')->assertSee('/employee/technical-invoices', false)
            ->assertDontSee('/employee/invoices', false)->assertDontSee('Pemasukan');
    }

    public function test_admin_sees_cash_basis_and_actionable_totals_in_three_queries(): void
    {
        $this->business();
        DB::enableQueryLog();
        $data = app(BusinessOverview::class)->snapshot(now());
        $this->assertCount(3, DB::getQueryLog());
        $this->assertSame(10900000.0, $data['current']['income']);
        $this->assertSame(3950000.0, $data['current']['expense']);
        $this->assertSame(2500000.0, $data['previous']['receipts']);
        $this->assertSame(1800000, $data['counts']->outstanding);
        $this->assertSame(1, $data['counts']->assembly);
        $this->assertSame(1, $data['counts']->unreported);
        $this->assertSame(1, $data['counts']->overdue);
        Livewire::test(Dashboard::class)->assertSee('Rp 6.950.000')->assertSee('Rp 1.800.000')
            ->assertSee('Juli 2026')->set('months', 12)->assertSee('Januari 2026');
    }

    public function test_dashboard_filters_match_invoice_lists(): void
    {
        $this->business();
        Livewire::withQueryParams(['tableFilters' => ['ready_for_assembly' => ['isActive' => '1']]])
            ->test(ListInvoices::class)->assertSee('INV-002')->assertDontSee('INV-001')->assertDontSee('INV-003');
        Livewire::withQueryParams(['tableFilters' => ['unpaid' => ['isActive' => '1']]])
            ->test(ListInvoices::class)->assertSee('INV-001')->assertDontSee('INV-002')->assertDontSee('INV-003');
        DB::table('invoices')->where('id', 'b')->update(['assembly_completed_manually' => true]);
        $this->assertSame(0, app(BusinessOverview::class)->snapshot(now())['counts']->assembly);
    }

    public function test_shipping_queues_match_filters_without_counting_cancelled_or_received_orders(): void
    {
        $this->business();
        DB::table('invoices')->where('id', 'b')->update(['status' => 'delivered']);
        $counts = app(BusinessOverview::class)->snapshot(now())['counts'];
        $this->assertSame(1, $counts->awaiting_dispatch);
        $this->assertSame(1, $counts->awaiting_receipt);
        Livewire::test(Dashboard::class)->assertSee('Pesanan belum terkirim')->assertSee('Perlu konfirmasi penerimaan');
        Livewire::test(ListInvoices::class)->filterTable('awaiting_dispatch')->assertCountTableRecords(1)->assertSee('INV-001')
            ->resetTableFilters()->filterTable('awaiting_receipt')->assertCountTableRecords(1)->assertSee('INV-002');
        DB::table('invoices')->where('id', 'b')->update(['delivery_received_on' => '2026-12-20']);
        $this->assertSame(0, app(BusinessOverview::class)->snapshot(now())['counts']->awaiting_receipt);
    }

    public function test_empty_business_has_no_fictitious_transactions(): void
    {
        Livewire::test(Dashboard::class)->assertSee('Belum ada transaksi')->assertSee('Rp 0')
            ->set('detail', 'stock')->assertSee('dg-detail-stock', false);
    }

    public function test_employee_only_sees_personal_work_and_next_attendance_action(): void
    {
        $this->employee();
        $page = Livewire::test(EmployeeDashboard::class)
            ->assertSee('Absen masuk')->assertSee('Instalasi perangkat')->assertSee('Perlu bukti')
            ->assertSee('Disetujui')->assertSee('tableAction=create', false)
            ->assertDontSee('Pekerjaan orang lain')->assertDontSee('Ditolak')
            ->assertDontSee('pengajuan tim')->assertDontSee('Pemasukan');
        DB::table('attendances')->insert(['id' => 'a', 'employee_id' => 'e', 'type' => 'tap_in', 'recorded_at' => '2026-12-21 08:00:00', 'status' => 'approved']);
        DB::table('task_employee')->where('task_id', 'today')->update(['proof_images' => '["private.jpg"]']);
        $page->call('$refresh')->assertSee('Absen pulang')->assertSee('Bukti terkirim')->assertDontSee('private.jpg');
        DB::table('attendances')->insert(['id' => 'b', 'employee_id' => 'e', 'type' => 'tap_out', 'recorded_at' => '2026-12-21 16:00:00', 'status' => 'approved']);
        $page->call('$refresh')->assertSee('8 jam')->assertSee('Lihat riwayat');
    }

    public function test_task_shortcut_opens_only_work_in_the_employees_calendar(): void
    {
        $this->employee();
        Livewire::withQueryParams(['task' => 'today'])->test(MyTasks::class)
            ->assertSee('Agenda bulan ini')->assertSet('showUploadModal', true)
            ->assertSee('Instalasi perangkat')->assertDontSee('Pekerjaan orang lain');
        Livewire::withQueryParams(['task' => 'other'])->test(MyTasks::class)
            ->assertSet('showUploadModal', false)->assertSet('selectedTask', null);
    }

    public function test_supervisor_gets_team_queue_but_not_finance_shortcuts(): void
    {
        $this->employee('supervisor');
        Livewire::test(EmployeeDashboard::class)->assertSee('1 pengajuan tim menunggu')->assertDontSee('Pemasukan');
    }

    public function test_finance_employee_gets_employee_panel_links_only(): void
    {
        $this->employee('finance');
        Livewire::test(EmployeeDashboard::class)->assertSee('Pemasukan')->assertSee('/employee/invoices', false)
            ->assertDontSee('pengajuan tim')->assertDontSee('Ringkasan bisnis');
    }
}
