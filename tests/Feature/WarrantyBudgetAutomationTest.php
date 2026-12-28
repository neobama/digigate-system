<?php

namespace Tests\Feature;

use App\Filament\Employee\Pages\WarrantyReplacementHistory as EmployeeHistory;
use App\Filament\Pages\WarrantyReplacementHistory;
use App\Models\User;
use App\Models\WarrantyClaim;
use App\Services\TelegramService;
use App\Services\WarrantyClaimService;
use App\Services\WarrantyCoverage;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class WarrantyBudgetAutomationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->travelTo(now()->setDate(2026, 12, 28)->setTime(10, 0));

        DB::statement('CREATE TABLE users (id TEXT PRIMARY KEY, name TEXT, email TEXT)');
        DB::statement('CREATE TABLE employees (id TEXT PRIMARY KEY, user_id TEXT, name TEXT, role TEXT, is_active INTEGER, telegram_chat_id TEXT)');
        DB::statement('CREATE TABLE invoices (id TEXT PRIMARY KEY, invoice_number TEXT, client_name TEXT, invoice_date TEXT, status TEXT)');
        DB::statement('CREATE TABLE assemblies (id TEXT PRIMARY KEY, invoice_id TEXT, product_type TEXT, serial_number TEXT, sn_details TEXT, assembly_date TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE warranty_claims (id TEXT PRIMARY KEY, ticket_number TEXT, invoice_number TEXT, invoice_date TEXT,
            claim_category TEXT, client_name TEXT, phone_number TEXT, device_type TEXT, complaint TEXT, assembly_serial_number TEXT,
            is_assembly_linked INTEGER, source TEXT, status TEXT, entry_date TEXT, completed_at TEXT, notes TEXT, created_by TEXT,
            created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE warranty_logs (id TEXT PRIMARY KEY, warranty_claim_id TEXT, status TEXT, action_type TEXT,
            old_component_sn TEXT, new_component_sn TEXT, component_type TEXT, notes TEXT, changed_by TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE budget_requests (id TEXT PRIMARY KEY, employee_id TEXT, budget_name TEXT, amount NUMERIC, status TEXT,
            paid_at TEXT, realization_submitted_at TEXT, created_at TEXT, updated_at TEXT)');
        foreach (['cashbons', 'reimbursements', 'leave_requests'] as $table) {
            DB::statement("CREATE TABLE $table (id TEXT, employee_id TEXT, status TEXT, is_term_loan INTEGER DEFAULT 0, created_at TEXT)");
        }

        DB::table('users')->insert([
            ['id' => 'admin', 'name' => 'Admin', 'email' => 'admin@example.test'],
            ['id' => 'emp-user', 'name' => 'Budi', 'email' => 'budi@example.test'],
        ]);
        DB::table('employees')->insert([
            'id' => 'budi', 'user_id' => 'emp-user', 'name' => 'Budi Teknisi', 'role' => 'technical', 'is_active' => 1, 'telegram_chat_id' => '101',
        ]);
        DB::table('invoices')->insert([
            ['id' => 'inv-paid', 'invoice_number' => 'INV-20260122-693', 'client_name' => 'PT Contoh', 'invoice_date' => '2026-01-22', 'status' => 'delivered'],
            ['id' => 'inv-other', 'invoice_number' => 'INV-20260201-100', 'client_name' => 'PT Lain', 'invoice_date' => '2026-02-01', 'status' => 'paid'],
            ['id' => 'inv-open', 'invoice_number' => 'INV-20261201-200', 'client_name' => 'PT Belum', 'invoice_date' => '2026-12-01', 'status' => 'proforma'],
            ['id' => 'inv-old', 'invoice_number' => 'INV-20240110-010', 'client_name' => 'PT Lama', 'invoice_date' => '2024-01-10', 'status' => 'delivered'],
            ['id' => 'inv-manual', 'invoice_number' => 'INV-20260301-300', 'client_name' => 'PT Manual', 'invoice_date' => '2026-03-01', 'status' => 'paid'],
        ]);
        DB::table('assemblies')->insert([
            ['id' => 'asm-1', 'invoice_id' => 'inv-paid', 'product_type' => 'Maleo', 'serial_number' => 'DG202601001', 'sn_details' => json_encode(['ssd' => 'SSD-OLD']), 'assembly_date' => '2026-01-20'],
            ['id' => 'asm-2', 'invoice_id' => 'inv-other', 'product_type' => 'Macan', 'serial_number' => 'DG202602001', 'sn_details' => null, 'assembly_date' => '2026-02-01'],
            ['id' => 'asm-old', 'invoice_id' => 'inv-old', 'product_type' => 'Komodo', 'serial_number' => 'DG202401001', 'sn_details' => null, 'assembly_date' => '2024-01-08'],
        ]);

        $this->actingAs(User::findOrFail('admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_coverage_uses_official_invoice_and_rejects_mismatched_portal_claims(): void
    {
        $matched = WarrantyCoverage::inspect('dg202601001', 'inv-20260122-693', '2026-12-01');
        $this->assertSame('verified', $matched['status']);
        $this->assertSame('2026-01-22', $matched['invoice_date']);
        $this->assertSame('warranty', $matched['category']);
        $this->assertSame('Maleo', $matched['device_type']);

        $expired = WarrantyCoverage::inspect('DG202401001', 'INV-20240110-010', '2026-12-01');
        $this->assertSame('repair', $expired['category']);

        $this->assertSame('invoice_mismatch', WarrantyCoverage::inspect('DG202601001', 'INV-20260201-100', '2026-02-01')['status']);
        $this->assertSame('sn_mismatch', WarrantyCoverage::inspect('DG202699999', 'INV-20260122-693', '2026-01-22')['status']);
        $this->assertSame('invoice_unpaid', WarrantyCoverage::inspect('DG202612999', 'INV-20261201-200', '2026-12-01')['status']);
        $this->assertSame('invoice_only', WarrantyCoverage::inspect('DG202603999', 'INV-20260301-300', '2026-12-20')['status']);
        $this->assertSame('unverified', WarrantyCoverage::inspect('UNKNOWN', 'INV-TIDAK-ADA', '2026-06-01')['status']);

        $claim = WarrantyClaimService::createFromClientPortal([
            'invoice_number' => 'INV-20240110-010',
            'invoice_date' => '2026-12-01',
            'client_name' => 'Pelanggan',
            'phone_number' => '0812',
            'device_type' => 'Maleo',
            'assembly_serial_number' => 'DG202401001',
            'complaint' => 'Mati total',
        ]);
        $this->assertSame('INV-20240110-010', $claim->invoice_number);
        $this->assertSame('2024-01-10', $claim->invoice_date->toDateString());
        $this->assertSame('repair', $claim->claim_category);
        $this->assertSame('Komodo', $claim->device_type);
        $this->assertTrue($claim->is_assembly_linked);

        try {
            WarrantyClaimService::createFromClientPortal([
                'invoice_number' => 'INV-20260201-100',
                'invoice_date' => '2026-02-01',
                'client_name' => 'Pelanggan',
                'phone_number' => '0812',
                'device_type' => 'Maleo',
                'assembly_serial_number' => 'DG202601001',
                'complaint' => 'Mati total',
            ]);
            $this->fail('Portal harus menolak SN yang tidak sesuai invoice.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('tidak cocok', $exception->getMessage());
        }

        $unknown = WarrantyClaimService::createFromClientPortal([
            'invoice_number' => 'INV-MANUAL-LAMA',
            'invoice_date' => '2026-06-01',
            'client_name' => 'Pelanggan',
            'phone_number' => '0812',
            'device_type' => 'Maleo',
            'assembly_serial_number' => 'SN-BELUM-ADA',
            'complaint' => 'Tidak menyala',
        ]);
        $this->assertSame('warranty', $unknown->claim_category);
        $this->assertFalse($unknown->is_assembly_linked);
        $this->assertSame('unverified', WarrantyCoverage::forClaim($unknown)['status']);
    }

    public function test_replacement_history_lists_replaced_parts_and_is_visible_to_staff(): void
    {
        $claimId = (string) Str::uuid();
        DB::table('warranty_claims')->insert([
            'id' => $claimId,
            'ticket_number' => 'GS-20261228-0001',
            'invoice_number' => 'INV-20260122-693',
            'invoice_date' => '2026-01-22',
            'client_name' => 'PT Contoh',
            'device_type' => 'Maleo',
            'assembly_serial_number' => 'DG202601001',
            'status' => 'completed',
            'source' => 'internal',
            'is_assembly_linked' => 1,
        ]);
        DB::table('warranty_logs')->insert([
            'id' => (string) Str::uuid(),
            'warranty_claim_id' => $claimId,
            'status' => 'completed',
            'action_type' => 'replace',
            'component_type' => 'ssd',
            'old_component_sn' => 'SSD-OLD',
            'new_component_sn' => 'SSD-NEW',
            'changed_by' => 'admin',
            'created_at' => '2026-12-20 11:00:00',
            'updated_at' => '2026-12-20 11:00:00',
        ]);
        DB::table('warranty_logs')->insert([
            'id' => (string) Str::uuid(),
            'warranty_claim_id' => $claimId,
            'status' => 'in_progress',
            'action_type' => 'service',
            'component_type' => 'ram_1',
            'created_at' => '2026-12-21 11:00:00',
            'updated_at' => '2026-12-21 11:00:00',
        ]);

        $rows = WarrantyCoverage::replacements();
        $this->assertCount(1, $rows);
        $this->assertSame('SSD-NEW', $rows->first()->new_component_sn);
        $this->assertSame('DG202601001', WarrantyCoverage::replacements('dg202601001')->first()->warrantyClaim->assembly_serial_number);
        $this->assertCount(0, WarrantyCoverage::replacements(search: 'tidak-ada'));

        Livewire::test(WarrantyReplacementHistory::class)
            ->assertSee('SSD-OLD')
            ->assertSee('SSD-NEW')
            ->assertSee('GS-20261228-0001')
            ->assertDontSee('RAM Slot 1')
            ->set('search', 'SSD-NEW')
            ->assertSee('PT Contoh');
        $this->get(WarrantyReplacementHistory::getUrl())->assertOk()->assertSee('Riwayat penggantian komponen');

        $this->actingAs(User::findOrFail('emp-user'));
        Filament::setCurrentPanel(Filament::getPanel('employee'));
        $this->assertTrue(EmployeeHistory::canAccess());
        Livewire::test(EmployeeHistory::class)->assertSee('SSD-NEW');
        $this->get(EmployeeHistory::getUrl())->assertOk();

        $this->get(WarrantyReplacementHistory::getUrl(panel: 'admin'))->assertForbidden();
    }

    public function test_realization_reminders_reach_employee_and_admin_once_a_day(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 5)->setTime(10, 0));
        DB::table('budget_requests')->insert([
            ['id' => 'backdated', 'employee_id' => 'budi', 'budget_name' => 'Token listrik', 'amount' => 100000, 'status' => 'paid', 'paid_at' => '2026-12-20 09:00:00', 'realization_submitted_at' => null, 'created_at' => '2026-12-18 09:00:00', 'updated_at' => '2026-12-20 09:00:00'],
            ['id' => 'next', 'employee_id' => 'budi', 'budget_name' => 'Perjalanan Januari', 'amount' => 300000, 'status' => 'paid', 'paid_at' => '2026-12-29 09:00:00', 'realization_submitted_at' => null, 'created_at' => '2026-12-28 09:00:00', 'updated_at' => '2026-12-29 09:00:00'],
            ['id' => 'recent', 'employee_id' => 'budi', 'budget_name' => 'Baru dibayar', 'amount' => 50000, 'status' => 'paid', 'paid_at' => '2027-01-04 09:00:00', 'realization_submitted_at' => null, 'created_at' => '2027-01-04 09:00:00', 'updated_at' => '2027-01-04 09:00:00'],
            ['id' => 'done', 'employee_id' => 'budi', 'budget_name' => 'Sudah dilaporkan', 'amount' => 70000, 'status' => 'paid', 'paid_at' => '2026-12-30 09:00:00', 'realization_submitted_at' => '2026-12-31 09:00:00', 'created_at' => '2026-12-29 09:00:00', 'updated_at' => '2026-12-31 09:00:00'],
        ]);

        $messages = [];
        $telegram = $this->mock(TelegramService::class, function ($mock) use (&$messages) {
            $mock->shouldReceive('enabled')->andReturn(true);
            $mock->shouldReceive('adminChatIds')->andReturn(['900']);
            $mock->shouldReceive('sendMessage')->andReturnUsing(function ($chatId, $text) use (&$messages) {
                $messages[] = [$chatId, $text];

                return true;
            });
        });
        $this->app->instance(TelegramService::class, $telegram);

        $this->artisan('budgets:remind-realization', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame([], $messages);

        $this->artisan('budgets:remind-realization')->expectsOutputToContain('2 pengingat realisasi terkirim.')->assertSuccessful();
        $this->artisan('budgets:remind-realization')->expectsOutputToContain('0 pengingat realisasi terkirim.')->assertSuccessful();

        $byChat = collect($messages)->mapWithKeys(fn ($message) => [$message[0] => $message[1]]);
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('Perjalanan Januari', $byChat['101']);
        $this->assertStringNotContainsString('Token listrik', $byChat['101']);
        $this->assertStringNotContainsString('Baru dibayar', $byChat['101']);
        $this->assertStringNotContainsString('Sudah dilaporkan', $byChat['101']);
        $this->assertStringContainsString('/employee/my-budget-request', $byChat['101']);
        $this->assertStringContainsString('Budi Teknisi: 1', $byChat['900']);
        $this->assertStringContainsString('unreported', $byChat['900']);
        $this->assertNull(WarrantyClaim::query()->find('missing'));
    }
}
