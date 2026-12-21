<?php

namespace Tests\Feature;

use App\Enums\EmployeeRole;
use App\Filament\Employee\Pages\MyAssembly;
use App\Filament\Employee\Pages\MyComponent;
use App\Filament\Employee\Pages\TechnicalInvoices;
use App\Filament\Employee\Resources\InvoiceResource as FinanceInvoices;
use App\Filament\Employee\Widgets\UnassembledInvoicesWidget;
use App\Filament\Resources\AssemblyResource\Pages\CreateAssembly;
use App\Filament\Resources\ComponentResource\Pages\ListComponents;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\Assembly;
use App\Models\Invoice;
use App\Models\User;
use App\Services\AssemblyInvoiceValidator;
use App\Services\InvoiceProgress;
use App\Support\DonoApplicationCatalog;
use Filament\Facades\Filament;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AssemblyAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::statement('CREATE TABLE users (id TEXT PRIMARY KEY, name TEXT, email TEXT)');
        DB::statement('CREATE TABLE employees (id TEXT PRIMARY KEY, user_id TEXT, name TEXT, role TEXT, is_active INTEGER)');
        DB::statement('CREATE TABLE invoices (id TEXT PRIMARY KEY, invoice_number TEXT, client_name TEXT, po_number TEXT,
            invoice_date TEXT, paid_date TEXT, status TEXT, total_amount NUMERIC, amount_paid NUMERIC, items TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE invoice_payments (id TEXT PRIMARY KEY, invoice_id TEXT, amount NUMERIC, paid_at TEXT, created_at TEXT)');
        (require database_path('migrations/2026_12_22_001000_add_delivery_receipt_to_invoices.php'))->up();
        (require database_path('migrations/2026_12_21_234100_add_assembly_completed_manually_to_invoices.php'))->up();
        (require database_path('migrations/2026_02_24_164404_create_activity_logs_table.php'))->up();
        DB::statement('CREATE TABLE assemblies (id TEXT PRIMARY KEY, invoice_id TEXT, serial_number TEXT, product_type TEXT,
            sn_details TEXT, assembly_date TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE components (id TEXT PRIMARY KEY, name TEXT, sn TEXT, status TEXT, supplier TEXT,
            invoice_number TEXT, purchase_date TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE device_types (id TEXT PRIMARY KEY, code TEXT, name TEXT, is_active INTEGER, sort_order INTEGER)');
        DB::statement('CREATE TABLE device_type_components (id TEXT PRIMARY KEY, device_type_id TEXT, slot_key TEXT,
            component_name TEXT, is_required INTEGER, sort_order INTEGER)');
        (require database_path('migrations/2025_12_25_000003_create_documents_table.php'))->up();
        DB::table('users')->insert(['id' => 'u', 'name' => 'Dani', 'email' => 'dani@example.test']);
        $this->actingAs(User::firstOrFail());
    }

    private function asEmployee(EmployeeRole $role): void
    {
        DB::table('employees')->insert(['id' => 'e', 'user_id' => 'u', 'name' => 'Dani', 'role' => $role->value, 'is_active' => 1]);
        auth()->user()->unsetRelation('employee');
        Filament::setCurrentPanel(Filament::getPanel('employee'));
    }

    private function invoice(string $number, string $status = 'paid', int $assembled = 0): Invoice
    {
        $id = (string) Str::uuid();
        DB::table('invoices')->insert([
            'id' => $id, 'invoice_number' => $number, 'status' => $status,
            'client_name' => 'Pelita Utama', 'po_number' => 'PO-INTERNAL', 'invoice_date' => '2026-12-01',
            'total_amount' => 9876543, 'amount_paid' => 9876543,
            'items' => json_encode([
                ['name' => 'Macan Pro', 'quantity' => 2, 'price' => 4321000],
                ['name' => 'Maleo Plus', 'quantity' => 1, 'price' => 1234543],
            ]),
        ]);
        for ($i = 0; $i < $assembled; $i++) {
            DB::table('assemblies')->insert([
                'id' => (string) Str::uuid(), 'invoice_id' => $id, 'serial_number' => "DG-{$number}-{$i}",
                'product_type' => 'Macan', 'assembly_date' => '2026-12-10',
                'sn_details' => json_encode(['ram_1' => "RAM-{$number}-{$i}", 'ssd' => "SSD-{$number}-{$i}"]),
            ]);
        }

        return Invoice::findOrFail($id);
    }

    public function test_both_component_lists_keep_available_stock_first_when_filtering_and_sorting(): void
    {
        DB::table('components')->insert([
            ['id' => 'a', 'name' => 'SSD', 'sn' => 'SN-A', 'status' => 'used', 'purchase_date' => '2026-12-05'],
            ['id' => 'b', 'name' => 'SSD', 'sn' => 'SN-B', 'status' => 'available', 'purchase_date' => '2026-12-01'],
            ['id' => 'c', 'name' => 'SSD', 'sn' => 'SN-C', 'status' => 'available', 'purchase_date' => '2026-12-02'],
            ['id' => 'd', 'name' => 'SSD', 'sn' => 'SN-D', 'status' => 'damaged', 'purchase_date' => '2026-12-04'],
            ['id' => 'e', 'name' => 'RAM', 'sn' => 'SN-E', 'status' => 'available', 'purchase_date' => '2026-12-03'],
        ]);

        foreach ([ListComponents::class, MyComponent::class] as $page) {
            if ($page === MyComponent::class) {
                $this->asEmployee(EmployeeRole::Employee);
            }

            $list = Livewire::test($page);
            $table = $list->instance()->getTable();
            $this->assertSame(FiltersLayout::AboveContent, $table->getFiltersLayout());
            $this->assertTrue($table->getFilter('name')->getFormField()->isSearchable());
            $list->assertCanSeeTableRecords(['e', 'c', 'b', 'a', 'd'], inOrder: true)
                ->filterTable('name', 'SSD')->assertCountTableRecords(4)
                ->assertCanSeeTableRecords(['c', 'b', 'a', 'd'], inOrder: true)
                ->sortTable('sn', 'asc')->assertCanSeeTableRecords(['b', 'c', 'a', 'd'], inOrder: true)
                ->sortTable('sn', 'desc')->assertCanSeeTableRecords(['c', 'b', 'd', 'a'], inOrder: true)
                ->filterTable('status', 'available')->assertCountTableRecords(2)
                ->searchTable('SN-B')->assertCountTableRecords(1)->assertCanSeeTableRecords(['b'])
                ->searchTable('')->resetTableFilters()->assertCountTableRecords(5)
                ->filterTable('name', 'RAM')->assertCountTableRecords(1)->assertCanSeeTableRecords(['e']);
        }
    }

    public function test_employee_serial_dropdown_bindings_survive_product_changes_and_save_the_selected_parts(): void
    {
        $this->asEmployee(EmployeeRole::Employee);
        $invoice = $this->invoice('INV-SELECT');
        foreach (['Macan', 'Maleo'] as $code) {
            DB::table('device_types')->insert(['id' => $code, 'code' => $code, 'name' => $code, 'is_active' => 1]);
            foreach (['chassis', 'processor', 'ram_1', 'ram_2', 'ssd'] as $slot) {
                DB::table('device_type_components')->insert([
                    'id' => "$code-$slot", 'device_type_id' => $code, 'slot_key' => $slot,
                    'component_name' => "$code $slot", 'is_required' => $slot !== 'ram_2',
                ]);
                DB::table('components')->insert([
                    'id' => "$code-$slot", 'name' => "$code $slot", 'sn' => "$code-$slot", 'status' => 'available',
                ]);
            }
        }

        $path = 'mountedTableActionsData.0';
        $page = Livewire::test(MyAssembly::class)->mountTableAction('create')
            ->set("$path.invoice_id", $invoice->id)->set("$path.product_type", 'Macan');
        // Livewire's JS binding requires the key to exist before the first selection.
        $this->assertArrayHasKey('ssd', $page->get("$path.sn_details"));
        $page->set("$path.sn_details.ssd", 'Macan-ssd')->set("$path.product_type", 'Maleo');
        $this->assertSame(['chassis' => null, 'processor' => null, 'ram_1' => null, 'ram_2' => null, 'ssd' => null],
            $page->get("$path.sn_details"));
        $page->call('callMountedTableAction')->assertHasTableActionErrors(['sn_details.ssd' => 'required']);

        $selected = [];
        foreach (['chassis', 'processor', 'ram_1', 'ssd'] as $slot) {
            $key = "$path.sn_details.$slot";
            $selected[$slot] = $page->instance()->getFormSelectOptions($key)[0]['value'];
            $this->assertSame("Maleo-$slot", $selected[$slot]);
            $page->set($key, $selected[$slot]);
        }
        $page->call('callMountedTableAction')->assertHasNoTableActionErrors();
        $this->assertSame($selected, $invoice->assemblies()->sole()->sn_details);
        $this->assertSame(4, DB::table('components')->whereIn('sn', $selected)->where('status', 'used')->count());
        $this->assertDatabaseHas('components', ['sn' => 'Macan-ssd', 'status' => 'available']);
    }

    public function test_employee_can_find_component_serials_and_compare_stock_without_financial_data(): void
    {
        $this->asEmployee(EmployeeRole::Employee);
        $this->invoice('INV-A', assembled: 2);
        DB::table('components')->insert(['id' => 'ram', 'name' => 'Memori DDR5', 'sn' => 'RAM-INV-A-0', 'status' => 'used']);
        $record = Assembly::where('serial_number', 'DG-INV-A-0')->firstOrFail();
        $this->get(MyAssembly::getUrl())->assertOk()->assertSee('Cek komponen');
        Livewire::test(MyAssembly::class)
            ->searchTable('RAM-INV-A-0')->assertSee('DG-INV-A-0')->assertDontSee('DG-INV-A-1')
            ->mountTableAction('view', $record)
            ->assertSee('RAM Slot 1')->assertSee('Memori DDR5')->assertSee('Terpakai')
            ->assertSee('SSD-INV-A-0')->assertSee('SN tidak ditemukan di stok')
            ->assertDontSee('9876543')->assertDontSee('Pelita Utama');
        $this->get(TechnicalInvoices::getUrl())->assertForbidden();
        $this->get(FinanceInvoices::getUrl())->assertForbidden();
        Livewire::withoutLazyLoading()->test(UnassembledInvoicesWidget::class)->assertSee('INV-A')
            ->assertDontSee('Pelita Utama')->assertDontSee('9.876.543');
    }

    public function test_technical_invoice_list_and_queue_only_render_permitted_fields(): void
    {
        $this->asEmployee(EmployeeRole::Technical);
        $this->invoice('INV-OPEN');
        $this->invoice('INV-DONE', 'delivered', 3);
        $this->get(TechnicalInvoices::getUrl())->assertOk()->assertSee('INV-DONE')
            ->assertDontSee('PO-INTERNAL')->assertDontSee('4321000')->assertDontSee('9876543');
        $list = Livewire::test(TechnicalInvoices::class);
        $queue = Livewire::withoutLazyLoading()->test(UnassembledInvoicesWidget::class);
        foreach ([$list, $queue] as $page) {
            $page->assertSee('INV-OPEN')->assertSee('Pelita Utama')->assertSee('2 × Macan Pro')->assertSee('1 × Maleo Plus')
                ->assertDontSee('9.876.543')->assertDontSee('PO-INTERNAL')->assertDontSee('4321000');
            $table = $page->instance()->getTable();
            $this->assertSame(['invoice_number', 'client_name', 'products'], array_keys($table->getColumns()));
            $this->assertEmpty($table->getActions());
            $this->assertEmpty($table->getHeaderActions());
        }
        $queue->assertDontSee('INV-DONE');
        $list->searchTable('INV-DONE')->assertSee('INV-DONE')->assertDontSee('INV-OPEN');
        $action = DonoApplicationCatalog::buildAction('open_feature', ['feature_key' => 'invoices'], 'employee');
        $this->assertSame(TechnicalInvoices::getUrl(), $action['url']);
        $this->assertNull(DonoApplicationCatalog::buildAction('create_invoice', [], 'employee'));
    }

    public function test_technical_role_cannot_manage_invoices_or_open_pdf_routes(): void
    {
        $this->asEmployee(EmployeeRole::Technical);
        $invoice = $this->invoice('INV-001');
        foreach (['index', 'create', 'edit'] as $page) {
            $this->get(FinanceInvoices::getUrl($page, ['record' => $invoice]))->assertForbidden();
        }
        foreach (['proforma', 'paid', 'surat-jalan'] as $document) {
            $this->get(route("invoices.{$document}.pdf", $invoice))->assertForbidden();
        }
    }

    public function test_finance_retains_invoice_management(): void
    {
        $this->asEmployee(EmployeeRole::Finance);
        $this->invoice('INV-FINANCE');
        $this->assertTrue(auth()->user()->can('manage-invoices'));
        $this->get(FinanceInvoices::getUrl())->assertOk()->assertSee('INV-FINANCE')->assertSee('9.876.543');
        Livewire::test(FinanceInvoices\Pages\ListInvoices::class)
            ->assertTableActionDoesNotExist('orderProgress')->assertTableActionDoesNotExist('confirmReceipt')
            ->assertTableActionDoesNotExist('markAsAssembled')->assertTableActionDoesNotExist('undoAssemblyOverride');
        Livewire::withoutLazyLoading()->test(UnassembledInvoicesWidget::class)
            ->assertSee('PO-INTERNAL')->assertSee('9.876.543');
    }

    private function catalog(): void
    {
        foreach (['Macan', 'Maleo'] as $code) {
            DB::table('device_types')->insert(['id' => $code, 'code' => $code, 'name' => "DigiGate $code Pro", 'is_active' => 1]);
            foreach (['chassis' => 'Chassis '.$code, 'ram_1' => 'DDR4', 'ram_2' => 'DDR4', 'ssd' => 'SSD'] as $slot => $name) {
                DB::table('device_type_components')->insert([
                    'id' => "$code-$slot", 'device_type_id' => $code, 'slot_key' => $slot, 'component_name' => $name,
                    'is_required' => $slot !== 'ram_2' || $code === 'Maleo',
                ]);
            }
        }
        foreach (['DDR4', 'DDR4', 'Chassis Macan', 'Chassis Maleo', 'SSD', 'SSD'] as $id => $name) {
            DB::table('components')->insert(['id' => "c$id", 'name' => $name, 'sn' => "SN-$id", 'status' => 'available']);
        }
        DB::table('components')->insert(['id' => 'used', 'name' => 'DDR4', 'sn' => 'SN-USED', 'status' => 'used']);
    }

    public function test_progress_counts_remaining_models_shared_parts_and_required_slots_only(): void
    {
        $this->catalog();
        $invoice = $this->invoice('INV-PLAN', 'paid', 1);
        $items = $invoice->items;
        $items[0]['device_type_code'] = 'Macan';
        $items[1]['name'] = 'DigiGate Maleo Pro';
        DB::table('invoices')->where('id', $invoice->id)->update(['items' => json_encode($items)]);
        DB::table('invoice_payments')->insert(['id' => 'p', 'invoice_id' => $invoice->id, 'paid_at' => '2026-12-02', 'amount' => 9876543]);
        $invoice->refresh();
        $data = app(InvoiceProgress::class)->details($invoice);
        $this->assertSame([], $data['issues']);
        $this->assertSame(2, $data['remaining']);
        $this->assertSame(1, $data['shortages']);
        $this->assertSame(['name' => 'DDR4', 'required' => 3, 'available' => 2, 'missing' => 1], $data['stock'][0]);
        $this->assertSame(2, collect($data['stock'])->firstWhere('name', 'SSD')['required']);
        $view = Livewire::test(ListInvoices::class)->mountTableAction('orderProgress', $invoice)
            ->assertSee('Stok untuk 2 unit tersisa')->assertSee('1 jenis kurang')->assertSee('DDR4')
            ->assertSee('DG-INV-PLAN-0')->assertSee('Riwayat pembayaran (1)')->assertSee('Buka perakitan')
            ->assertDontSee('Stok cukup');
        $this->assertSame('orderProgress', $view->instance()->getTable()->getRecordAction($invoice));
        $this->assertNull($view->instance()->getTable()->getRecordUrl($invoice));
        $this->assertSame(6, DB::table('components')->where('status', 'available')->count());
        Livewire::withQueryParams(['invoice_id' => $invoice->id])->test(CreateAssembly::class)
            ->assertSet('data.invoice_id', $invoice->id);
    }

    public function test_unrecognized_items_never_show_false_stock_readiness_and_mapping_does_not_reprice(): void
    {
        $this->catalog();
        $invoice = $this->invoice('INV-FREE');
        Livewire::test(ListInvoices::class)->mountTableAction('orderProgress', $invoice)
            ->assertSee('Perhitungan belum lengkap')->assertSee('Pilih tipe perangkat untuk Macan Pro')
            ->assertDontSee('Stok cukup');
        DB::table('invoices')->where('id', $invoice->id)->update(['total_amount' => 10000000, 'paid_date' => '2026-12-02']);
        $items = $invoice->items;
        $items[0]['device_type_code'] = 'Macan';
        $items[1]['device_type_code'] = 'Maleo';
        $invoice->refresh()->update(['items' => $items]);
        $this->assertSame('10000000.00', $invoice->fresh()->total_amount);
    }

    public function test_manual_completion_skips_stock_and_can_generate_a_delivery_note_without_serials(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Storage::fake('s3_public');
        $invoice = $this->invoice('INV-EXTERNAL');
        DB::table('invoices')->where('id', $invoice->id)->update(['assembly_completed_manually' => true]);
        $invoice->refresh();
        Livewire::test(ListInvoices::class)->mountTableAction('orderProgress', $invoice)
            ->assertSee('Perlu surat jalan')->assertSee('Buat surat jalan')
            ->assertTableActionVisible('generateSuratJalan', $invoice)
            ->assertDontSee('Stok untuk')->assertDontSee('Buka perakitan');

        $response = $this->get(route('invoices.surat-jalan.pdf', $invoice));
        $response->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('content-type'));
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertDatabaseHas('documents', ['related_invoice_id' => $invoice->id, 'category' => 'surat_jalan']);
        $this->assertDatabaseCount('assemblies', 0);

        $rows = (new \ReflectionMethod(\App\Http\Controllers\InvoicePdfController::class, 'suratJalanRows'))
            ->invoke(app(\App\Http\Controllers\InvoicePdfController::class), $invoice->fresh());
        $this->assertSame([
            ['name' => 'Macan Pro', 'quantity' => 2, 'serial_number' => '-'],
            ['name' => 'Maleo Plus', 'quantity' => 1, 'serial_number' => '-'],
        ], $rows);

        $invoice = $invoice->fresh();
        Livewire::test(ListInvoices::class)
            ->assertTableActionVisible('markAsDelivered', $invoice)
            ->assertTableActionHidden('generateSuratJalan', $invoice);
    }

    public function test_delivery_note_generation_explains_when_assembly_is_missing(): void
    {
        $invoice = $this->invoice('INV-NO-ASSEMBLY');
        $this->get(route('invoices.surat-jalan.pdf', $invoice))
            ->assertStatus(422)
            ->assertSee('Invoice belum memiliki assembly');
        $this->assertDatabaseMissing('documents', ['related_invoice_id' => $invoice->id, 'category' => 'surat_jalan']);

        $partial = $this->invoice('INV-PARTIAL-MANUAL', 'paid', 1);
        DB::table('invoices')->where('id', $partial->id)->update(['assembly_completed_manually' => true]);
        $rows = (new \ReflectionMethod(\App\Http\Controllers\InvoicePdfController::class, 'suratJalanRows'))
            ->invoke(app(\App\Http\Controllers\InvoicePdfController::class), $partial->fresh());
        $this->assertSame('DG-INV-PARTIAL-MANUAL-0', $rows[0]['serial_number']);
        $this->assertSame(['name' => 'Macan Pro', 'quantity' => 1, 'serial_number' => '-'], $rows[1]);
        $this->assertSame(['name' => 'Maleo Plus', 'quantity' => 1, 'serial_number' => '-'], $rows[2]);
    }

    public function test_receipt_requires_dispatch_and_valid_date_and_keeps_financial_status(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 22));
        $paid = $this->invoice('INV-PAID');
        $shipped = $this->invoice('INV-SHIPPED', 'delivered', 3);
        $page = Livewire::test(ListInvoices::class)->assertTableActionHidden('confirmReceipt', $paid)
            ->mountTableAction('orderProgress', $shipped)->assertSee('Catat penerimaan')
            ->assertDontSee('@js(')
            ->call('replaceMountedTableAction', 'confirmReceipt', $shipped->id)
            ->assertTableActionMounted('confirmReceipt');
        foreach (['2026-11-30', '2026-12-23'] as $date) {
            $page->setTableActionData(['delivery_received_by' => 'Rina', 'delivery_received_on' => $date])
                ->callMountedTableAction()->assertHasTableActionErrors(['delivery_received_on']);
        }
        $page->setTableActionData(['delivery_received_by' => 'Rina', 'delivery_received_on' => '2026-12-10'])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        $shipped->refresh();
        $this->assertSame('delivered', $shipped->status);
        $this->assertSame('9876543.00', $shipped->amount_paid);
        $this->assertSame('2026-12-10', $shipped->delivery_received_on->toDateString());
        $this->assertDatabaseHas('activity_logs', ['model_id' => $shipped->id, 'user_id' => 'u']);
        Livewire::test(ListInvoices::class)->assertTableActionHidden('confirmReceipt', $shipped)
            ->mountTableAction('orderProgress', $shipped)->assertSee('Diterima pelanggan')->assertSee('Rina');
    }

    public function test_admin_can_distinguish_and_filter_assemblies_only_for_paid_and_delivered_invoices(): void
    {
        $this->assertTrue(auth()->user()->can('manage-invoices'));
        $this->invoice('INV-NONE');
        $this->invoice('INV-PART', 'delivered', 1);
        $this->invoice('INV-FULL', 'paid', 3);
        $this->invoice('INV-SHIPPED', 'delivered');
        $this->invoice('INV-DP', 'partially_paid');
        $this->invoice('INV-VOID', 'cancelled', 1);
        $this->invoice('INV-DRAFT', 'proforma');
        Livewire::test(ListInvoices::class)
            ->assertSee('Belum · 0/3')->assertSee('Sebagian · 1/3')->assertSee('Lengkap · 3/3')
            ->filterTable('has_assembly', true)
            ->assertSee('INV-PART')->assertSee('INV-FULL')->assertDontSee('INV-NONE')->assertDontSee('INV-VOID')
            ->filterTable('has_assembly', '0')
            ->assertSee('INV-NONE')->assertSee('INV-SHIPPED')->assertDontSee('INV-PART')->assertDontSee('INV-FULL')
            ->assertDontSee('INV-DP')->assertDontSee('INV-DRAFT')->assertDontSee('INV-VOID');
    }

    public function test_admin_can_mark_complete_without_creating_assemblies_or_changing_stock_and_undo_it(): void
    {
        $invoice = $this->invoice('INV-MANUAL');
        DB::table('components')->insert(['id' => 'cpu', 'name' => 'CPU', 'sn' => 'S-1', 'status' => 'available']);
        $list = Livewire::test(ListInvoices::class)
            ->assertTableActionVisible('markAsAssembled', $invoice)
            ->assertTableActionHidden('undoAssemblyOverride', $invoice)
            ->callTableAction('markAsAssembled', $invoice)
            ->assertHasNoTableActionErrors()
            ->assertTableColumnFormattedStateSet('assembly_progress', 'Sudah', $invoice->fresh());

        $invoice->refresh();
        $this->assertTrue($invoice->assembly_completed_manually);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame('9876543.00', $invoice->amount_paid);
        $this->assertSame(0, $invoice->assemblyCount());
        $this->assertSame(0, $invoice->remainingAssemblySlots());
        $this->assertDatabaseCount('assemblies', 0);
        $this->assertDatabaseHas('components', ['sn' => 'S-1', 'status' => 'available']);
        $this->assertDatabaseHas('activity_logs', ['user_id' => 'u', 'model_id' => $invoice->id, 'action' => 'update']);
        $list->filterTable('has_assembly', true)->assertSee('INV-MANUAL')
            ->filterTable('has_assembly', '0')->assertDontSee('INV-MANUAL')
            ->resetTableFilters()->filterTable('ready_for_assembly')->assertDontSee('INV-MANUAL');
        Livewire::withoutLazyLoading()->test(UnassembledInvoicesWidget::class)->assertDontSee('INV-MANUAL');

        Livewire::test(ListInvoices::class)
            ->assertTableActionHidden('markAsAssembled', $invoice)
            ->callTableAction('undoAssemblyOverride', $invoice)
            ->assertSee('Belum · 0/3');
        $this->assertFalse($invoice->refresh()->assembly_completed_manually);
        $this->assertSame(3, AssemblyInvoiceValidator::ensureCanCreateAssembly($invoice->id)->remainingAssemblySlots());
        $this->assertTrue(Invoice::withAssemblySlots()->whereKey($invoice)->exists());
        $this->assertDatabaseCount('activity_logs', 2);
    }

    public function test_override_preserves_partial_assembly_and_allows_editing_it_but_not_adding_new_units(): void
    {
        $invoice = $this->invoice('INV-DEL', 'delivered', 1);
        $assembly = Assembly::firstOrFail();
        Livewire::test(ListInvoices::class)->callTableAction('markAsAssembled', $invoice);
        $this->assertSame(1, $invoice->refresh()->assemblyCount());
        $this->assertFalse(Invoice::withAssemblySlots()->whereKey($invoice)->exists());
        $this->assertTrue(Invoice::withAssemblySlots($invoice->id)->whereKey($invoice)->exists());
        $this->assertTrue(AssemblyInvoiceValidator::ensureCanCreateAssembly($invoice->id, $assembly->id)->is($invoice));
        $this->expectException(ValidationException::class);
        AssemblyInvoiceValidator::ensureCanCreateAssembly($invoice->id);
    }

    public function test_override_is_unavailable_for_unpaid_cancelled_or_already_complete_invoices(): void
    {
        $records = [
            $this->invoice('INV-PRO', 'proforma'),
            $this->invoice('INV-DP', 'partially_paid'),
            $this->invoice('INV-VOID', 'cancelled'),
            $this->invoice('INV-FULL', 'paid', 3),
        ];
        $list = Livewire::test(ListInvoices::class);
        foreach ($records as $record) {
            $list->assertTableActionHidden('markAsAssembled', $record)
                ->assertTableActionHidden('undoAssemblyOverride', $record);
        }
    }
}
