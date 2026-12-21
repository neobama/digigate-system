<?php

namespace Tests\Feature;

use App\Enums\AttendanceType;
use App\Filament\Employee\Widgets\EmployeeTaskCalendarWidget;
use App\Filament\Employee\Widgets\StockSummaryWidget as EmployeeStock;
use App\Filament\Employee\Widgets\UnassembledInvoicesWidget;
use App\Filament\Pages\AttendanceWorkingHoursReport;
use App\Filament\Resources\AssemblyResource\Pages\CreateAssembly;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Widgets\StockSummaryWidget;
use App\Jobs\ProcessDonoChatJob;
use App\Models\Invoice;
use App\Models\User;
use App\Services\AttendanceWorkingHoursService;
use App\Services\DonoChatService;
use App\Services\TaskCalendarLoader;
use App\Services\TelegramService;
use App\Support\DonoPromptCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PerformanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 21)->startOfDay()->addHours(12));
        DB::statement('CREATE TABLE users (id TEXT PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE employees (id TEXT PRIMARY KEY, name TEXT, user_id TEXT, role TEXT, is_active INTEGER, telegram_chat_id TEXT)');
        DB::statement('CREATE TABLE attendances (id TEXT PRIMARY KEY, employee_id TEXT, type TEXT, status TEXT, recorded_at TEXT,
            is_within_radius INTEGER, change_request_note TEXT, proposed_recorded_at TEXT)');
        DB::statement('CREATE TABLE invoices (id TEXT PRIMARY KEY, invoice_number TEXT, client_name TEXT, po_number TEXT,
            total_amount NUMERIC, amount_paid NUMERIC, items TEXT, status TEXT, invoice_date TEXT)');
        (require database_path('migrations/2026_12_21_234100_add_assembly_completed_manually_to_invoices.php'))->up();
        DB::statement('CREATE TABLE assemblies (id TEXT PRIMARY KEY, invoice_id TEXT)');
        DB::statement('CREATE TABLE components (id TEXT PRIMARY KEY, name TEXT, sn TEXT, status TEXT)');
        (require database_path('migrations/2025_12_25_000003_create_documents_table.php'))->up();
        DB::table('users')->insert(['id' => 'admin', 'name' => 'Admin']);
        $this->actingAs(User::firstOrFail());
    }

    private function employees(int $count): void
    {
        foreach (range(1, $count) as $i) {
            DB::table('employees')->insert(['id' => "e$i", 'name' => "E$i", 'is_active' => 1, 'telegram_chat_id' => "t$i"]);
        }
    }

    private function invoices(int $count): void
    {
        foreach (range(1, $count) as $i) {
            DB::table('invoices')->insert([
                'id' => (string) Str::uuid(), 'invoice_number' => "INV-$i", 'client_name' => "Client $i",
                'invoice_date' => '2026-12-21', 'status' => 'paid', 'amount_paid' => 500,
                'total_amount' => 500, 'items' => json_encode([['quantity' => 1]]),
            ]);
        }
    }

    private function tap(string $employee, string $type, string $at, string $status = 'approved'): void
    {
        DB::table('attendances')->insert([
            'id' => (string) Str::uuid(), 'employee_id' => $employee,
            'recorded_at' => $at, 'type' => $type, 'status' => $status,
        ]);
    }

    private function queryCount(string $table): int
    {
        return collect(DB::getQueryLog())->filter(fn ($row) => str_contains($row['query'], "from \"$table\""))->count();
    }

    public function test_daily_summary_uses_two_queries_for_fifty_employees(): void
    {
        $this->employees(50);
        DB::enableQueryLog();
        $rows = app(AttendanceWorkingHoursService::class)->summariesForDate(now());
        $this->assertCount(50, $rows);
        $this->assertCount(2, DB::getQueryLog());
    }

    public function test_hours_report_loads_attendance_once_for_the_page(): void
    {
        $this->employees(50);
        DB::enableQueryLog();
        Livewire::test(AttendanceWorkingHoursReport::class)->assertSee('Belum tap in');
        $this->assertSame(1, $this->queryCount('attendances'));
    }

    public function test_summary_respects_day_status_and_first_tap_when_changing_dates(): void
    {
        $this->employees(3);
        DB::table('employees')->where('id', 'e3')->update(['is_active' => false]);
        $this->tap('e1', 'tap_in', '2026-12-20 23:59:59');
        $this->tap('e1', 'tap_in', '2026-12-21 06:00:00', 'rejected');
        $this->tap('e1', 'tap_in', '2026-12-21 09:05:00');
        $this->tap('e1', 'tap_in', '2026-12-21 08:00:00');
        $this->tap('e1', 'tap_out', '2026-12-21 16:15:00');
        $this->tap('e2', 'tap_in', '2026-12-21 08:01:00', 'pending');
        $this->tap('e2', 'tap_out', '2026-12-22 00:00:00');
        $service = app(AttendanceWorkingHoursService::class);
        $rows = $service->summariesForDate(now());
        $this->assertCount(2, $rows);
        $this->assertSame(495, $rows[0]['working_minutes']);
        $this->assertNull($rows[0]['next_type']);
        $this->assertSame(AttendanceType::TapOut, $rows[1]['next_type']);
        $this->assertSame(AttendanceType::TapOut, $service->resolveNextType($rows[1]['employee']));
        $this->assertCount(1, $service->summariesForDate(now(), 'e2'));

        Livewire::test(AttendanceWorkingHoursReport::class)
            ->assertSee('8 jam 15 menit')->assertSee('08:01 (menunggu)')
            ->set('workDate', '2026-12-20')
            ->assertSee('23:59')->assertDontSee('8 jam 15 menit');
    }

    public function test_reminder_only_contacts_employees_missing_checkout_in_one_batch(): void
    {
        $this->employees(4);
        $this->tap('e1', 'tap_in', '2026-12-21 08:00:00');
        $this->tap('e2', 'tap_in', '2026-12-21 08:00:00');
        $this->tap('e2', 'tap_out', '2026-12-21 16:00:00', 'pending');
        $this->tap('e3', 'tap_in', '2026-12-21 08:00:00', 'rejected');
        $telegram = $this->mock(TelegramService::class);
        $telegram->shouldReceive('enabled')->andReturnTrue();
        $telegram->shouldReceive('sendToEmployee')->once()->withArgs(fn ($employee) => $employee->id === 'e1')->andReturnTrue();
        DB::enableQueryLog();
        $this->artisan('attendance:remind tap_out')->assertSuccessful();
        $this->assertSame(1, $this->queryCount('attendances'));
    }

    public function test_invoice_actions_load_documents_once_per_page(): void
    {
        $this->invoices(10);
        DB::enableQueryLog();
        Livewire::test(ListInvoices::class)->assertSee('INV-1');
        $this->assertSame(1, $this->queryCount('documents'));
    }

    public function test_dashboard_limits_hydration_to_a_page_of_open_invoices(): void
    {
        $this->invoices(50);
        $loaded = 0;
        Invoice::retrieved(function () use (&$loaded) {
            $loaded++;
        });
        $widget = Livewire::withoutLazyLoading()->test(UnassembledInvoicesWidget::class)->assertSee('INV-');
        $this->assertCount(10, $widget->instance()->getTableRecords());
        // Filament simplePaginate reads one extra row to detect the next page.
        $this->assertSame(11, $loaded);
    }

    public function test_document_actions_distinguish_proforma_invoice_and_delivery_note(): void
    {
        $this->invoices(3);
        DB::table('invoices')->where('invoice_number', 'INV-1')->update(['status' => 'proforma', 'amount_paid' => 0]);
        [$proforma, $paid, $missing] = Invoice::orderBy('invoice_number')->get()->all();
        foreach ([
            [$proforma, 'invoice', 'Proforma Invoice INV-1', 'upload.pdf'],
            [$paid, 'invoice', 'Paid', 'invoice-INV-2.pdf'],
            [$paid, 'surat_jalan', 'Delivery', 'sj.pdf'],
            [$missing, 'invoice', 'Proforma Invoice INV-3', 'proforma-INV-3.pdf'],
        ] as [$invoice, $category, $name, $file]) {
            DB::table('documents')->insert([
                'id' => (string) Str::uuid(), 'related_invoice_id' => $invoice->id, 'category' => $category,
                'name' => $name, 'file_name' => $file, 'file_path' => $file, 'file_size' => 10,
            ]);
        }
        Livewire::test(ListInvoices::class)
            ->assertTableActionVisible('viewProformaDocument', $proforma)
            ->assertTableActionHidden('generateProformaPdf', $proforma)
            ->assertTableActionVisible('viewInvoiceDocument', $paid)
            ->assertTableActionVisible('viewSuratJalan', $paid)
            ->assertTableActionVisible('markAsDelivered', $paid)
            ->assertTableActionHidden('viewInvoiceDocument', $missing)
            ->assertTableActionVisible('generateInvoicePdf', $missing)
            ->assertTableActionHidden('markAsDelivered', $missing);
    }

    public function test_assembly_filter_matches_remaining_units_and_allows_current_invoice_on_edit(): void
    {
        $this->invoices(7);
        $ids = Invoice::orderBy('invoice_number')->pluck('id');
        foreach ([
            ['paid', null, 0],
            ['delivered', [], 1],
            ['paid', [['quantity' => 2], ['quantity' => 0], []], 3],
            ['paid', [['quantity' => '2']], 2],
            ['proforma', [], 0],
            ['cancelled', [], 0],
            ['delivered', [['quantity' => 3]], 1],
        ] as $i => [$status, $items, $assembled]) {
            DB::table('invoices')->where('id', $ids[$i])->update([
                'status' => $status, 'items' => $items === null ? null : json_encode($items),
            ]);
            for ($j = 0; $j < $assembled; $j++) {
                DB::table('assemblies')->insert(['id' => (string) Str::uuid(), 'invoice_id' => $ids[$i]]);
            }
        }
        $open = Invoice::withAssemblySlots()->withCount('assemblies')->orderBy('invoice_number')->get();
        $this->assertSame(['INV-1', 'INV-3', 'INV-7'], $open->pluck('invoice_number')->all());
        $this->assertSame([1, 1, 2], $open->map->remainingAssemblySlots()->all());
        $this->assertTrue(Invoice::withAssemblySlots($ids[1])->whereKey($ids[1])->exists());
        $this->assertFalse(Invoice::withAssemblySlots($ids[4])->whereKey($ids[4])->exists());
    }

    public function test_stock_widgets_paginate_and_search_across_component_groups(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            DB::table('components')->insert(['id' => "c$i", 'name' => sprintf('Part %02d', $i), 'status' => 'available']);
        }
        DB::table('components')->insert(['id' => 'used', 'name' => 'Part 20', 'status' => 'used']);
        foreach ([StockSummaryWidget::class, EmployeeStock::class] as $widget) {
            $table = Livewire::withoutLazyLoading()->test($widget);
            $this->assertCount(10, $table->instance()->getTableRecords());
            $table->assertSee('Part 01')->assertDontSee('Part 20')
                ->sortTable('available', 'desc')->searchTable('Part 20')->assertSee('Part 20')->assertSee('1 pcs');
        }
    }

    public function test_assembly_form_shares_catalog_and_searches_live_stock_beyond_first_page(): void
    {
        DB::statement('CREATE TABLE device_types (id TEXT PRIMARY KEY, name TEXT, code TEXT, is_active INTEGER, sort_order INTEGER)');
        DB::statement('CREATE TABLE device_type_components (id TEXT PRIMARY KEY, device_type_id TEXT, slot_key TEXT, component_name TEXT, is_required INTEGER, sort_order INTEGER)');
        DB::table('device_types')->insert(['id' => 'd', 'code' => 'PC', 'name' => 'Desktop', 'is_active' => 1]);
        DB::table('device_type_components')->insert(['id' => 's', 'device_type_id' => 'd', 'slot_key' => 'ssd', 'component_name' => 'SSD', 'is_required' => 1]);
        for ($i = 1; $i <= 51; $i++) {
            DB::table('components')->insert(['id' => "c$i", 'name' => 'SSD', 'sn' => sprintf('SN%02d', $i), 'status' => 'available']);
        }
        $this->invoices(30);
        $page = Livewire::test(CreateAssembly::class);
        DB::enableQueryLog();
        $page->set('data.product_type', 'PC')->assertSee('SN SSD');
        $this->assertArrayHasKey('ssd', $page->get('data.sn_details'));
        $this->assertSame(1, $this->queryCount('device_type_components'));
        $form = $page->instance();
        $this->assertCount(25, $form->getFormSelectOptions('data.invoice_id'));
        $this->assertCount(50, $form->getFormSelectOptions('data.sn_details.ssd'));
        $this->assertSame('SN51', $form->getFormSelectSearchResults('data.sn_details.ssd', '51')[0]['label']);
        DB::table('components')->where('sn', 'SN51')->update(['status' => 'used']);
        $this->assertSame([], $form->getFormSelectSearchResults('data.sn_details.ssd', '51'));
    }

    public function test_dashboard_calendar_keeps_month_and_employee_scope_without_submission_data(): void
    {
        DB::statement('CREATE TABLE tasks (id TEXT PRIMARY KEY, title TEXT, start_date TEXT, end_date TEXT,
            status TEXT, description TEXT, proof_images TEXT)');
        DB::statement('CREATE TABLE task_employee (task_id TEXT, employee_id TEXT, proof_images TEXT, notes TEXT,
            proof_uploaded_at TEXT, created_at TEXT, updated_at TEXT)');
        $this->employees(2);
        DB::table('employees')->where('id', 'e1')->update(['user_id' => 'admin', 'role' => 'employee']);
        foreach ([
            ['boundary', '2026-11-28', '2026-12-01', 'e1'],
            ['whole', '2026-11-30', '2027-01-01', 'e1'],
            ['other', '2026-12-31', '2026-12-31', 'e2'],
            ['outside', '2027-01-01', '2027-01-02', 'e1'],
        ] as [$id, $start, $end, $employee]) {
            DB::table('tasks')->insert([
                'id' => $id, 'title' => $id, 'start_date' => $start, 'end_date' => $end,
                'status' => 'pending', 'description' => 'Detail', 'proof_images' => '["proof.jpg"]',
            ]);
            DB::table('task_employee')->insert(['task_id' => $id, 'employee_id' => $employee, 'notes' => 'Submission']);
        }
        $widget = new EmployeeTaskCalendarWidget;
        $widget->mount();
        $this->assertEqualsCanonicalizing(['boundary', 'whole'], array_column($widget->tasks, 'id'));
        $this->assertSame(['id', 'title', 'start', 'end', 'status'], array_keys($widget->tasks[0]));
        auth()->user()->employee->role = 'supervisor';
        $widget->loadTasks();
        $this->assertCount(3, $widget->tasks);
        DB::enableQueryLog();
        $admin = collect(TaskCalendarLoader::dashboardRows(2026, 12, includeEmployees: true))->keyBy('id');
        $this->assertSame(['E2'], $admin['other']['employees']);
        $this->assertCount(2, DB::getQueryLog());
        $this->assertStringNotContainsString('proof_images', implode(' ', array_column(DB::getQueryLog(), 'query')));
        $full = TaskCalendarLoader::forMonth(2026, 12)->firstWhere('id', 'whole');
        $this->assertSame(['proof.jpg'], $full->proof_images);
        $this->assertSame('Submission', $full->employees->first()->pivot->notes);
    }

    public function test_dono_context_expires_at_jakarta_midnight(): void
    {
        $key = 'dono.calendar_context.2026-12-21';
        $context = DonoPromptCache::taskCalendarContext();
        $this->travel(2)->minutes();
        $this->assertSame($context, Cache::get($key));
        $this->travelTo(now('Asia/Jakarta')->addDay()->startOfDay());
        $this->assertFalse(Cache::has($key));
        $this->assertStringContainsString('today = 2026-12-22', DonoPromptCache::taskCalendarContext());
    }

    public function test_dono_only_publishes_failure_after_queue_exhaustion(): void
    {
        Log::spy();
        $job = new ProcessDonoChatJob('test', 'Halo', 'admin', [], null);
        $key = ProcessDonoChatJob::cacheKeyFor($job->jobId);
        Cache::put($key, ['status' => 'pending'], 600);
        $service = $this->mock(DonoChatService::class);
        $service->shouldReceive('parseIntent')->once()->andThrow(new \RuntimeException('temporary'));
        $service->shouldReceive('parseIntent')->once()->andReturn(['reply' => 'Halo']);
        try {
            $job->handle($service);
            $this->fail('Queue should receive transient exceptions');
        } catch (\RuntimeException $e) {
            $this->assertSame('temporary', $e->getMessage());
            $this->assertSame('pending', Cache::get($key)['status']);
        }
        $job->handle($service);
        $this->assertSame('done', Cache::get($key)['status']);
        $failed = new ProcessDonoChatJob('other', 'Halo', 'admin', [], null);
        $failed->failed(new \RuntimeException('final'));
        $this->assertSame('failed', Cache::get(ProcessDonoChatJob::cacheKeyFor('other'))['status']);
    }
}
