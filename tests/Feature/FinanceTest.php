<?php

namespace Tests\Feature;

use App\Exports\FinancialReportExport;
use App\Filament\Resources\IncomeResource\Pages\ListIncomes;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Widgets\FinancialOverviewWidget;
use App\Filament\Widgets\InvoiceStatsWidget;
use App\Models\BudgetRequest;
use App\Models\Cashbon;
use App\Models\Income;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Reimbursement;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Services\AgentApiService;
use App\Services\BudgetRealizationService;
use App\Services\InvoicePaymentService;
use App\Services\PaymentRequestService;
use App\Services\TelegramBotHandler;
use App\Services\TelegramNotifier;
use App\Services\TelegramService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class FinanceTest extends TestCase
{
    private InvoicePaymentService $payments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->travelTo(now()->setDate(2026, 12, 31)->startOfDay());
        $this->mock(TelegramNotifier::class)->shouldIgnoreMissing();
        $this->payments = app(InvoicePaymentService::class);

        // Production migrations use MySQL-only ALTER ... ENUM. Exercise the
        // real Eloquent events, constraints and transactions on isolated tables.
        DB::statement('CREATE TABLE users (id TEXT PRIMARY KEY, name TEXT)');
        (require database_path('migrations/2026_02_24_164404_create_activity_logs_table.php'))->up();
        DB::statement('CREATE TABLE invoices (id TEXT PRIMARY KEY, invoice_number TEXT UNIQUE, client_name TEXT,
            total_amount NUMERIC, amount_paid NUMERIC DEFAULT 0, items TEXT, status TEXT, paid_date TEXT, invoice_date TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE invoice_payments (id TEXT PRIMARY KEY, invoice_id TEXT REFERENCES invoices(id),
            amount NUMERIC, paid_at TEXT, method TEXT, reference TEXT, notes TEXT, created_by TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE incomes (id TEXT PRIMARY KEY, invoice_id TEXT UNIQUE REFERENCES invoices(id),
            description TEXT, income_date TEXT, amount NUMERIC, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE employees (id TEXT PRIMARY KEY, name TEXT, user_id TEXT)');
        DB::table('employees')->insert(['id' => 'employee', 'name' => 'Test']);
        DB::statement('CREATE TABLE expenses (id TEXT PRIMARY KEY, budget_request_id TEXT UNIQUE, cashbon_id TEXT UNIQUE,
            reimbursement_id TEXT UNIQUE, amount NUMERIC, expense_date TEXT, description TEXT, fund_source TEXT,
            account_code TEXT, proof_of_payment TEXT, vendor_invoice_number TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE budget_requests (id TEXT PRIMARY KEY, status TEXT, amount NUMERIC, paid_at TEXT,
            employee_id TEXT, budget_name TEXT, invoice TEXT, proof_of_payment TEXT, realized_amount NUMERIC, realization_submitted_at TEXT, realization_notes TEXT,
            realization_proof_images TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE cashbons (id TEXT PRIMARY KEY, status TEXT, amount NUMERIC, paid_at TEXT,
            employee_id TEXT, reason TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE reimbursements (id TEXT PRIMARY KEY, status TEXT, amount NUMERIC, paid_at TEXT,
            employee_id TEXT, purpose TEXT, expense_date TEXT, proof_of_payment TEXT, created_at TEXT, updated_at TEXT)');
        (require database_path('migrations/2026_04_01_000001_create_salary_payments_table.php'))->up();
        (require database_path('migrations/2025_12_25_000003_create_documents_table.php'))->up();
    }

    private function invoice(): Invoice
    {
        return Invoice::create([
            'invoice_number' => 'INV-TEST',
            'client_name' => 'Simulasi',
            'status' => 'proforma',
            'items' => [['quantity' => 1, 'price' => 10000000]],
        ]);
    }

    public function test_cash_receipts_keep_their_month_across_dashboard_export_and_api(): void
    {
        $invoice = $this->invoice();
        $this->payments->recordPayment($invoice, ['amount' => 3000000, 'paid_at' => '2026-11-28']);
        $this->payments->markFullyPaid($invoice, '2026-12-05');
        Income::create(['amount' => 50000, 'income_date' => '2026-12-01', 'description' => 'Manual']);

        $this->assertSame('2026-11-28', $invoice->fresh()->paid_date->toDateString());
        $this->assertSame('10000000.00', $invoice->income->amount);
        $this->assertSame(3, Income::cashLedger()->count());
        $api = app(AgentApiService::class);
        foreach ([11 => 3000000, 12 => 7050000] as $month => $expected) {
            $this->assertEquals($expected, (new FinancialReportExport($month, 2026))->collection()->sum('debit'));
            $this->assertEquals($expected, $api->financialSummary($month, 2026)['total_income']);
        }
        $this->assertEquals(3000000, $api->incomes('2026-11-01', '2026-11-30')[0]['amount']);
        $this->assertSame('INV-TEST', $api->incomes('2026-11-01', '2026-11-30')[0]['invoice_number']);
        $invoiceStats = (new \ReflectionMethod(InvoiceStatsWidget::class, 'getStats'))->invoke(new InvoiceStatsWidget);
        $financeStats = (new \ReflectionMethod(FinancialOverviewWidget::class, 'getStats'))->invoke(new FinancialOverviewWidget);
        $this->assertSame('Rp 7.000.000', $invoiceStats[0]->getValue());
        $this->assertSame('Rp 3.000.000', $invoiceStats[1]->getValue());
        $this->assertSame('Rp 7.050.000', $financeStats[0]->getValue());
        $this->artisan('finance:reconcile')->expectsOutputToContain('Total temuan: 0')->assertSuccessful();
    }

    public function test_removing_receipts_restores_the_correct_balance_across_years(): void
    {
        $invoice = $this->invoice();
        $dp = $this->payments->recordPayment($invoice, ['amount' => 100.25, 'paid_at' => '2026-12-31']);
        $last = $this->payments->markFullyPaid($invoice, '2027-01-01');
        $this->assertSame('9999899.75', $last->amount);
        $this->assertNull($this->payments->markFullyPaid($invoice));
        $this->payments->deletePayment($last);
        $this->assertSame('partially_paid', $invoice->fresh()->status);
        $this->assertSame(0.0, app(AgentApiService::class)->financialSummary(1, 2027)['total_income']);
        $this->assertSame('100.25', $invoice->fresh()->income->amount);
        $this->payments->deletePayment($dp);
        $this->assertSame('proforma', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->paid_date);
        $this->assertDatabaseCount('incomes', 0);
    }

    public function test_stale_copy_cannot_overpay_or_replay_a_partial_payment(): void
    {
        $invoice = $this->invoice();
        $oldCopy = $invoice->fresh();
        $data = ['amount' => 3000000, 'payment_id' => (string) Str::uuid()];
        $this->payments->recordPayment($invoice, $data);
        foreach ([$data, ['amount' => 10000000], ['amount' => 0]] as $invalid) {
            try {
                $this->payments->recordPayment($oldCopy, $invalid);
                $this->fail('Payment should have been rejected');
            } catch (InvalidArgumentException) {
                $this->assertDatabaseCount('invoice_payments', 1);
            }
        }
        $this->assertSame('7000000.00', $this->payments->markFullyPaid($oldCopy)->amount);
        $this->assertSame('10000000.00', $invoice->fresh()->amount_paid);
    }

    public function test_payment_rolls_back_when_income_cannot_be_written(): void
    {
        $invoice = $this->invoice();
        DB::statement("CREATE TRIGGER reject_income BEFORE INSERT ON incomes BEGIN SELECT RAISE(ABORT, 'test'); END");
        try {
            $this->payments->markFullyPaid($invoice);
            $this->fail('Expected database error');
        } catch (QueryException) {
            $this->assertDatabaseCount('invoice_payments', 0);
            $this->assertSame('proforma', $invoice->fresh()->status);
        }
    }

    public function test_price_changes_recalculate_status_without_reposting_the_receipt(): void
    {
        $invoice = $this->invoice();
        $this->payments->markFullyPaid($invoice);
        $invoice->refresh()->update(['items' => [['quantity' => 2, 'price' => 10000000]]]);
        $this->assertSame('partially_paid', $invoice->fresh()->status);
        $this->assertSame('10000000.00', $invoice->fresh()->income->amount);
        $this->assertDatabaseCount('invoice_payments', 1);
    }

    public function test_telegram_retry_after_panel_approval_cannot_post_twice(): void
    {
        DB::statement('CREATE TABLE telegram_chats (chat_id TEXT, is_admin INTEGER)');
        config(['services.telegram.admin_chat_ids' => '123']);
        $request = Cashbon::create(['employee_id' => 'employee', 'amount' => 100, 'status' => 'pending']);
        app(PaymentRequestService::class)->transition($request, 'approved');
        $notifier = $this->app->make(TelegramNotifier::class);
        $notifier->shouldReceive('resolveRequest')->twice()->andReturn($request);
        $notifier->shouldReceive('paymentRequestStatusChanged')->once();
        $telegram = $this->mock(TelegramService::class);
        $telegram->shouldReceive('answerCallbackQuery')->once()->with('first', 'Berhasil: Paid');
        $telegram->shouldReceive('answerCallbackQuery')->once()->with('second', \Mockery::type('string'), true);
        $handler = app(TelegramBotHandler::class);
        foreach (['first', 'second'] as $id) {
            $handler->handle(['callback_query' => [
                'id' => $id, 'data' => 'pay:cb:'.$request->id, 'message' => ['chat' => ['id' => '123']],
            ]]);
        }
        $this->assertSame('paid', $request->fresh()->status);
        $this->assertDatabaseCount('expenses', 1);
    }

    public function test_cancelled_and_delivered_invoices_are_locked_for_payment_changes(): void
    {
        $invoice = $this->invoice();
        $payment = $this->payments->markFullyPaid($invoice);
        $payment->load('invoice');
        $invoice->fresh()->update(['status' => 'delivered']);
        try {
            $this->payments->deletePayment($payment);
            $this->fail('Cannot delete after delivery');
        } catch (InvalidArgumentException) {
            $this->assertDatabaseCount('invoice_payments', 1);
        }
        DB::table('invoices')->update(['status' => 'cancelled']);
        $this->assertSame(0, Income::cashLedger()->count());
        $this->expectException(InvalidArgumentException::class);
        $this->payments->recordPayment($invoice, ['amount' => 1]);
    }

    public function test_paid_requests_and_salary_create_one_expense_and_realization_updates_it(): void
    {
        $service = app(PaymentRequestService::class);
        $data = ['employee_id' => 'employee', 'amount' => 500, 'status' => 'pending'];
        $budget = BudgetRequest::create($data + ['budget_name' => 'Test']);
        $cashbon = Cashbon::create($data + ['reason' => 'Test']);
        $reimbursement = Reimbursement::create($data + ['purpose' => 'Test', 'expense_date' => '2026-12-20']);
        foreach ([$budget, $cashbon, $reimbursement] as $request) {
            $service->transition($request, 'approved');
            $service->transition($request, 'paid');
        }
        $salary = SalaryPayment::create(['employee_id' => 'employee', 'month' => 12, 'year' => 2026,
            'base_salary' => 5000, 'net_salary' => 4500, 'status' => 'draft']);
        $service->paySalary($salary);
        $this->assertSame('4500.00', $salary->fresh()->expense->amount);
        $expense = BudgetRealizationService::submit($budget->fresh(), [
            'realized_amount' => 400, 'expense_date' => '2026-12-30', 'realization_proof_images' => ['test.jpg'],
        ]);
        $this->assertSame('400.00', $expense->amount);
        $this->assertSame('2026-12-30', $expense->expense_date->toDateString());
        $this->assertDatabaseCount('expenses', 4);
        $this->artisan('finance:reconcile')->assertSuccessful();
        $this->expectException(InvalidArgumentException::class);
        $service->transition($cashbon, 'paid');
    }

    public function test_failed_posting_rolls_back_status_and_suppresses_paid_notification(): void
    {
        $request = BudgetRequest::create(['employee_id' => 'employee', 'amount' => 500, 'status' => 'approved']);
        $this->app->make(TelegramNotifier::class)->shouldNotReceive('paymentRequestStatusChanged');
        DB::statement("CREATE TRIGGER reject_expense BEFORE INSERT ON expenses BEGIN SELECT RAISE(ABORT, 'test'); END");
        try {
            app(PaymentRequestService::class)->transition($request, 'paid');
            $this->fail('Expected expense posting to fail');
        } catch (\RuntimeException $e) {
            $this->assertSame('approved', $request->fresh()->status);
            $this->assertNull($request->fresh()->paid_at);
            $this->assertDatabaseCount('expenses', 0);
        }
    }

    public function test_salary_expense_failure_leaves_the_slip_as_a_draft(): void
    {
        $salary = SalaryPayment::create(['employee_id' => 'employee', 'month' => 12, 'year' => 2026,
            'base_salary' => 5000, 'net_salary' => 4500, 'status' => 'draft']);
        $this->app->make(TelegramNotifier::class)->shouldNotReceive('salaryPaid');
        DB::statement("CREATE TRIGGER reject_salary BEFORE INSERT ON expenses BEGIN SELECT RAISE(ABORT, 'test'); END");
        try {
            app(PaymentRequestService::class)->paySalary($salary);
            $this->fail('Expected salary posting to fail');
        } catch (QueryException) {
            $this->assertSame('draft', $salary->fresh()->status);
            $this->assertNull($salary->fresh()->expense_id);
            $this->assertDatabaseCount('expenses', 0);
        }
    }

    public function test_reconciliation_detects_drift_without_rewriting_data(): void
    {
        $invoice = $this->invoice();
        $this->payments->markFullyPaid($invoice);
        DB::table('invoice_payments')->update(['amount' => 20000000]);
        DB::table('cashbons')->insert(['id' => 'test', 'status' => 'paid', 'amount' => 100]);
        $this->artisan('finance:reconcile --details')->expectsOutputToContain('melebihi tagihan')
            ->expectsOutputToContain('Total temuan: 2')->assertFailed();
        $this->assertEquals(20000000, InvoicePayment::sum('amount'));
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_restore_check_detects_missing_objects_on_an_isolated_disk(): void
    {
        foreach (['assemblies', 'components', 'logbooks', 'attendances'] as $table) {
            DB::statement("CREATE TABLE {$table} (id TEXT PRIMARY KEY, photo TEXT)");
        }
        config(['filesystems.disks.restore' => ['driver' => 'local']]);
        $disk = Storage::fake('restore');
        $disk->put('restored.txt', 'test');
        DB::table('documents')->insert([
            'id' => 'document', 'name' => 'Test', 'file_name' => 'test', 'file_path' => 'restored.txt', 'file_size' => 4,
        ]);
        $this->artisan('backup:verify-restore --disk=restore')->assertSuccessful();
        DB::table('logbooks')->insert(['id' => 'logbook', 'photo' => '["missing.jpg"]']);
        $this->artisan('backup:verify-restore --disk=restore')->expectsOutputToContain('bermasalah: 1')->assertFailed();
    }

    public function test_admin_payment_form_and_income_table_use_individual_receipts(): void
    {
        DB::statement('CREATE TABLE assemblies (id TEXT PRIMARY KEY, invoice_id TEXT REFERENCES invoices(id))');
        DB::table('users')->insert(['id' => 'admin', 'name' => 'Admin']);
        $this->actingAs(User::firstOrFail());
        $invoice = $this->invoice();
        Livewire::test(ListInvoices::class)
            ->callTableAction('recordPayment', $invoice, ['amount' => 3000000, 'paid_at' => '2026-11-28'])
            ->assertHasNoTableActionErrors();
        $this->assertDatabaseCount('invoice_payments', 1);
        Livewire::test(ListInvoices::class)
            ->callTableAction('recordPayment', $invoice->fresh(), ['amount' => 8000000, 'paid_at' => '2026-12-05'])
            ->assertHasTableActionErrors(['amount']);
        $this->assertDatabaseCount('invoice_payments', 1);
        $this->payments->markFullyPaid($invoice, '2026-12-05');
        Livewire::test(ListIncomes::class)
            ->assertCountTableRecords(2)
            ->filterTable('income_date', ['date_from' => '2026-12-01', 'date_to' => '2026-12-31'])
            ->assertCountTableRecords(1)
            ->assertSee('7.000.000');
    }
}
