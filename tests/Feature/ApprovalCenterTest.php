<?php

namespace Tests\Feature;

use App\Filament\Employee\Pages\ApprovalCenter as SupervisorApprovalCenter;
use App\Filament\Pages\ApprovalCenter;
use App\Models\User;
use App\Services\ApprovalCenter as Approvals;
use App\Services\TelegramNotifier;
use App\Services\TelegramService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class ApprovalCenterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->travelTo(now()->setDate(2026, 12, 22)->setTime(10, 0));
        $this->mock(TelegramNotifier::class)->shouldIgnoreMissing();

        DB::statement('CREATE TABLE users (id TEXT PRIMARY KEY, name TEXT, email TEXT)');
        DB::statement('CREATE TABLE employees (id TEXT PRIMARY KEY, user_id TEXT, name TEXT, role TEXT, is_active INTEGER, telegram_chat_id TEXT)');
        (require database_path('migrations/2026_02_24_164404_create_activity_logs_table.php'))->up();
        (require database_path('migrations/2026_11_11_000002_create_leave_requests_table.php'))->up();
        DB::statement('CREATE TABLE expenses (id TEXT PRIMARY KEY, budget_request_id TEXT UNIQUE, cashbon_id TEXT UNIQUE,
            reimbursement_id TEXT UNIQUE, amount NUMERIC, expense_date TEXT, description TEXT, fund_source TEXT,
            account_code TEXT, proof_of_payment TEXT, vendor_invoice_number TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE budget_requests (id TEXT PRIMARY KEY, status TEXT, amount NUMERIC, paid_at TEXT,
            employee_id TEXT, budget_name TEXT, budget_detail TEXT, recipient_account TEXT, invoice TEXT, proof_of_payment TEXT,
            request_date TEXT, account_code TEXT, realized_amount NUMERIC, realization_submitted_at TEXT, realization_notes TEXT,
            realization_proof_images TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE cashbons (id TEXT PRIMARY KEY, status TEXT, amount NUMERIC, paid_at TEXT,
            employee_id TEXT, reason TEXT, request_date TEXT, is_term_loan INTEGER DEFAULT 0, installment_months INTEGER, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE reimbursements (id TEXT PRIMARY KEY, status TEXT, amount NUMERIC, paid_at TEXT,
            employee_id TEXT, purpose TEXT, description TEXT, expense_date TEXT, proof_of_payment TEXT, account_code TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE telegram_chats (chat_id TEXT, is_admin INTEGER)');

        DB::table('users')->insert([
            ['id' => 'admin', 'name' => 'Admin', 'email' => 'admin@example.test'],
            ['id' => 'sup-user', 'name' => 'Sari', 'email' => 'sari@example.test'],
            ['id' => 'emp-user', 'name' => 'Budi', 'email' => 'budi@example.test'],
        ]);
        DB::table('employees')->insert([
            ['id' => 'sup', 'user_id' => 'sup-user', 'name' => 'Sari Supervisor', 'role' => 'supervisor', 'is_active' => 1, 'telegram_chat_id' => '900'],
            ['id' => 'emp', 'user_id' => 'emp-user', 'name' => 'Budi Karyawan', 'role' => 'employee', 'is_active' => 1, 'telegram_chat_id' => null],
        ]);
        $this->actingAs(User::findOrFail('admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function uuid(): string
    {
        return (string) Str::uuid();
    }

    private function seedRequests(): array
    {
        $ids = [
            'cashbon' => $this->uuid(),
            'term' => $this->uuid(),
            'reimbursement' => $this->uuid(),
            'budget' => $this->uuid(),
            'leave' => $this->uuid(),
            'own_leave' => $this->uuid(),
            'approved' => $this->uuid(),
        ];
        DB::table('cashbons')->insert([
            ['id' => $ids['cashbon'], 'employee_id' => 'emp', 'amount' => 500000, 'reason' => 'Biaya sekolah', 'request_date' => '2026-12-19', 'status' => 'pending', 'is_term_loan' => 0, 'created_at' => '2026-12-19 09:00:00'],
            ['id' => $ids['term'], 'employee_id' => 'emp', 'amount' => 3000000, 'reason' => 'Pinjaman term', 'request_date' => '2026-12-19', 'status' => 'pending', 'is_term_loan' => 1, 'created_at' => '2026-12-19 09:00:00'],
            ['id' => $ids['approved'], 'employee_id' => 'emp', 'amount' => 100000, 'reason' => 'Sudah disetujui', 'request_date' => '2026-12-19', 'status' => 'approved', 'is_term_loan' => 0, 'created_at' => '2026-12-19 09:00:00'],
        ]);
        DB::table('reimbursements')->insert([
            'id' => $ids['reimbursement'], 'employee_id' => 'emp', 'purpose' => 'Bensin kunjungan', 'amount' => 150000,
            'expense_date' => '2026-12-20', 'proof_of_payment' => 'proofs/bensin.jpg', 'status' => 'pending', 'created_at' => '2026-12-20 08:00:00',
        ]);
        DB::table('budget_requests')->insert([
            'id' => $ids['budget'], 'employee_id' => 'emp', 'budget_name' => 'Pembelian kabel', 'budget_detail' => 'Kabel jaringan 100 meter',
            'recipient_account' => 'BCA 123', 'amount' => 750000, 'invoice' => 'invoices/kabel.pdf', 'status' => 'pending',
            'request_date' => '2026-12-22', 'created_at' => '2026-12-22 09:30:00',
        ]);
        DB::table('leave_requests')->insert([
            ['id' => $ids['leave'], 'employee_id' => 'emp', 'type' => 'cuti', 'start_date' => '2026-12-28', 'end_date' => '2026-12-29', 'reason' => 'Acara keluarga', 'status' => 'pending', 'created_at' => '2026-12-21 09:00:00'],
            ['id' => $ids['own_leave'], 'employee_id' => 'sup', 'type' => 'izin', 'start_date' => '2026-12-24', 'end_date' => '2026-12-24', 'reason' => 'Keperluan pribadi', 'status' => 'pending', 'created_at' => '2026-12-21 10:00:00'],
        ]);

        return $ids;
    }

    public function test_admin_sees_every_pending_request_with_requester_amount_proof_and_waiting_time(): void
    {
        $this->seedRequests();

        $rows = app(Approvals::class)->pending();
        $this->assertSame(['cashbon', 'reimbursement', 'leave', 'leave', 'budget'], $rows->pluck('type')->all());
        $this->assertNotContains('Pinjaman term', $rows->pluck('title')->all());
        $this->assertNotContains('Sudah disetujui', $rows->pluck('title')->all());

        Livewire::test(ApprovalCenter::class)
            ->assertSee('Budi Karyawan')
            ->assertSee('Biaya sekolah')
            ->assertSee('Rp 500.000')
            ->assertSee('Bensin kunjungan')
            ->assertSee('Bukti pembayaran')
            ->assertSee('Pembelian kabel')
            ->assertSee('Invoice')
            ->assertSee('Acara keluarga')
            ->assertSee('Menunggu 3 hari')
            ->assertSee('Menunggu kurang dari 1 jam')
            ->assertDontSee('Pinjaman term')
            ->set('type', 'budget')
            ->assertSee('Pembelian kabel')
            ->assertDontSee('Biaya sekolah');

        $this->get(ApprovalCenter::getUrl())->assertOk()->assertSee('Pusat persetujuan')->assertSee('Pembelian kabel');
        $this->assertStringContainsString('Buka pusat persetujuan', file_get_contents(resource_path('views/filament/pages/dashboard.blade.php')));
        $this->assertSame('5', ApprovalCenter::getNavigationBadge());
    }

    public function test_admin_can_approve_and_reject_from_the_center_and_stale_decisions_are_refused(): void
    {
        $ids = $this->seedRequests();

        Livewire::test(ApprovalCenter::class)
            ->callAction('approveRequest', arguments: ['type' => 'cashbon', 'id' => $ids['cashbon'], 'employee' => 'Budi Karyawan'])
            ->assertHasNoActionErrors()
            ->callAction('rejectRequest', arguments: ['type' => 'reimbursement', 'id' => $ids['reimbursement']])
            ->callAction('approveRequest', arguments: ['type' => 'budget', 'id' => $ids['budget']])
            ->callAction('rejectRequest', arguments: ['type' => 'leave', 'id' => $ids['leave']], data: ['review_notes' => ''])
            ->assertHasActionErrors(['review_notes'])
            ->callAction('rejectRequest', arguments: ['type' => 'leave', 'id' => $ids['leave']], data: ['review_notes' => 'Jadwal proyek padat'])
            ->assertHasNoActionErrors()
            ->callAction('approveRequest', arguments: ['type' => 'cashbon', 'id' => $ids['term']])
            ->assertNotified('Pengajuan ini tidak dapat diproses oleh akun Anda, atau statusnya sudah berubah.');

        $this->assertDatabaseHas('cashbons', ['id' => $ids['cashbon'], 'status' => 'approved']);
        $this->assertDatabaseHas('cashbons', ['id' => $ids['term'], 'status' => 'pending']);
        $this->assertDatabaseHas('reimbursements', ['id' => $ids['reimbursement'], 'status' => 'rejected']);
        $this->assertDatabaseHas('budget_requests', ['id' => $ids['budget'], 'status' => 'approved']);
        $this->assertDatabaseHas('leave_requests', [
            'id' => $ids['leave'], 'status' => 'rejected', 'reviewed_by' => 'admin', 'review_notes' => 'Jadwal proyek padat',
        ]);

        Livewire::test(ApprovalCenter::class)
            ->callAction('rejectRequest', arguments: ['type' => 'cashbon', 'id' => $ids['cashbon']])
            ->assertNotified('Pengajuan ini tidak dapat diproses oleh akun Anda, atau statusnya sudah berubah.');
        $this->assertDatabaseHas('cashbons', ['id' => $ids['cashbon'], 'status' => 'approved']);
    }

    public function test_supervisor_only_reviews_other_employees_leave_requests(): void
    {
        $ids = $this->seedRequests();
        $this->actingAs(User::findOrFail('sup-user'));
        Filament::setCurrentPanel(Filament::getPanel('employee'));

        $this->assertSame(['leave'], app(Approvals::class)->allowedTypes());
        Livewire::test(SupervisorApprovalCenter::class)
            ->assertSee('Acara keluarga')
            ->assertDontSee('Keperluan pribadi')
            ->assertDontSee('Biaya sekolah')
            ->assertDontSee('Bensin kunjungan')
            ->callAction('approveRequest', arguments: ['type' => 'leave', 'id' => $ids['own_leave']])
            ->assertNotified('Pengajuan ini tidak dapat diproses oleh akun Anda, atau statusnya sudah berubah.')
            ->callAction('approveRequest', arguments: ['type' => 'leave', 'id' => $ids['leave']], data: ['review_notes' => 'Silakan'])
            ->assertHasNoActionErrors();

        try {
            app(Approvals::class)->decide('cashbon', $ids['cashbon'], 'approved');
            $this->fail('Supervisor tidak boleh memproses kasbon.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertDatabaseHas('leave_requests', ['id' => $ids['own_leave'], 'status' => 'pending']);
        $this->assertDatabaseHas('cashbons', ['id' => $ids['cashbon'], 'status' => 'pending']);
        $this->assertDatabaseHas('leave_requests', ['id' => $ids['leave'], 'status' => 'approved', 'reviewed_by' => 'sup-user']);
        $this->get(SupervisorApprovalCenter::getUrl())->assertOk()->assertSee('Persetujuan izin');

        $this->actingAs(User::findOrFail('emp-user'));
        $this->get(SupervisorApprovalCenter::getUrl())->assertForbidden();
        $this->get(ApprovalCenter::getUrl(panel: 'admin'))->assertForbidden();
        $this->assertFalse(SupervisorApprovalCenter::canAccess());
    }

    public function test_daily_reminder_lists_requests_waiting_over_a_day_once_per_recipient(): void
    {
        $this->seedRequests();
        auth()->logout();
        Filament::setCurrentPanel(null);
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.admin_chat_ids' => '100']);
        $messages = [];
        $telegram = $this->mock(TelegramService::class, function ($mock) use (&$messages) {
            $mock->shouldReceive('enabled')->andReturn(true);
            $mock->shouldReceive('adminChatIds')->andReturn(['100']);
            $mock->shouldReceive('sendMessage')->andReturnUsing(function ($chatId, $text) use (&$messages) {
                $messages[] = [$chatId, $text];

                return true;
            });
        });
        $this->app->instance(TelegramService::class, $telegram);

        $this->artisan('approvals:remind', ['--dry-run' => true])
            ->expectsOutputToContain('Kasbon: 1')
            ->assertSuccessful();
        $this->assertSame([], $messages);

        $this->artisan('approvals:remind')->expectsOutputToContain('2 pengingat persetujuan terkirim.')->assertSuccessful();
        $this->artisan('approvals:remind')->expectsOutputToContain('0 pengingat persetujuan terkirim.')->assertSuccessful();

        $this->assertCount(2, $messages);
        [$adminChat, $adminText] = $messages[0];
        [$supervisorChat, $supervisorText] = $messages[1];
        $this->assertSame('100', $adminChat);
        $this->assertStringContainsString('Kasbon: 1', $adminText);
        $this->assertStringContainsString('Reimbursement: 1', $adminText);
        $this->assertStringContainsString('Izin, cuti &amp; lembur: 2', $adminText);
        $this->assertStringNotContainsString('Anggaran', $adminText);
        $this->assertStringContainsString('/approval-center', $adminText);
        $this->assertSame('900', $supervisorChat);
        $this->assertStringContainsString('Izin, cuti &amp; lembur: 1', $supervisorText);
        $this->assertStringNotContainsString('Kasbon', $supervisorText);
        $this->assertStringContainsString('/employee/approval-center', $supervisorText);
        $this->assertStringContainsString('Terlama: Budi Karyawan', $supervisorText);
    }
}
