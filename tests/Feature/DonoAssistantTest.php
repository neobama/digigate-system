<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DonoChatService;
use App\Services\TelegramBotHandler;
use App\Services\TelegramNotifier;
use App\Services\TelegramService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DonoAssistantTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->travelTo(now()->setDate(2026, 12, 29)->setTime(9, 0));

        DB::statement('CREATE TABLE users (id TEXT PRIMARY KEY, name TEXT, email TEXT)');
        DB::statement('CREATE TABLE employees (id TEXT PRIMARY KEY, user_id TEXT, name TEXT, role TEXT, is_active INTEGER)');
        DB::statement('CREATE TABLE components (id TEXT PRIMARY KEY, name TEXT, sn TEXT, status TEXT)');
        DB::statement('CREATE TABLE invoices (id TEXT PRIMARY KEY, invoice_number TEXT, client_name TEXT, invoice_date TEXT, status TEXT, total_amount NUMERIC, amount_paid NUMERIC, items TEXT, assembly_completed_manually INTEGER DEFAULT 0, delivery_received_on TEXT)');
        DB::statement('CREATE TABLE assemblies (id TEXT PRIMARY KEY, invoice_id TEXT, product_type TEXT, serial_number TEXT)');
        DB::statement('CREATE TABLE documents (id TEXT PRIMARY KEY, related_invoice_id TEXT, category TEXT, name TEXT, file_name TEXT)');
        DB::statement('CREATE TABLE tasks (id TEXT PRIMARY KEY, title TEXT, end_date TEXT, status TEXT)');
        DB::statement('CREATE TABLE task_employee (id TEXT PRIMARY KEY, task_id TEXT, employee_id TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE warranty_claims (id TEXT PRIMARY KEY, status TEXT)');
        DB::statement('CREATE TABLE expenses (id TEXT PRIMARY KEY, description TEXT, amount NUMERIC, expense_date TEXT, fund_source TEXT, proof_of_payment TEXT, account_code TEXT, budget_request_id TEXT, cashbon_id TEXT, reimbursement_id TEXT, vendor_invoice_number TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE budget_requests (id TEXT PRIMARY KEY, status TEXT, paid_at TEXT, realization_submitted_at TEXT, created_at TEXT)');
        foreach (['cashbons', 'reimbursements', 'leave_requests'] as $table) {
            DB::statement("CREATE TABLE $table (id TEXT, status TEXT, is_term_loan INTEGER DEFAULT 0, created_at TEXT)");
        }
        DB::statement('CREATE TABLE telegram_chats (id TEXT PRIMARY KEY, chat_id TEXT, is_admin INTEGER)');
        (require database_path('migrations/2026_02_24_164404_create_activity_logs_table.php'))->up();

        DB::table('users')->insert([
            ['id' => 'admin', 'name' => 'Admin', 'email' => 'admin@example.test'],
            ['id' => 'tech-user', 'name' => 'Teknis', 'email' => 'tech@example.test'],
            ['id' => 'emp-user', 'name' => 'Budi', 'email' => 'budi@example.test'],
        ]);
        DB::table('employees')->insert([
            ['id' => 'tech', 'user_id' => 'tech-user', 'name' => 'Teknis', 'role' => 'technical', 'is_active' => 1],
            ['id' => 'budi', 'user_id' => 'emp-user', 'name' => 'Budi', 'role' => 'employee', 'is_active' => 1],
        ]);
        DB::table('components')->insert([
            ['id' => 'c1', 'name' => 'RAM DDR4', 'sn' => 'RAM-1', 'status' => 'available'],
            ['id' => 'c2', 'name' => 'RAM DDR4', 'sn' => 'RAM-2', 'status' => 'used'],
        ]);
        DB::table('invoices')->insert([
            'id' => '11111111-1111-1111-1111-111111111111',
            'invoice_number' => 'INV-20260122-693',
            'client_name' => 'PT Contoh',
            'invoice_date' => '2026-01-22',
            'status' => 'paid',
            'total_amount' => 5000000,
            'amount_paid' => 5000000,
            'items' => json_encode([['name' => 'DigiGate Maleo', 'quantity' => 1, 'price' => 5000000]]),
        ]);
        DB::table('tasks')->insert(['id' => 'late', 'title' => 'Pemasangan lama', 'end_date' => '2026-12-20', 'status' => 'late']);
        DB::table('task_employee')->insert(['id' => 'te1', 'task_id' => 'late', 'employee_id' => 'budi']);
        DB::table('budget_requests')->insert([
            ['id' => 'old', 'status' => 'paid', 'paid_at' => '2026-12-17 10:00:00', 'realization_submitted_at' => null, 'created_at' => '2026-12-16 10:00:00'],
            ['id' => 'new', 'status' => 'paid', 'paid_at' => '2026-12-28 10:00:00', 'realization_submitted_at' => null, 'created_at' => '2026-12-28 09:00:00'],
        ]);
        DB::table('telegram_chats')->insert([
            ['id' => 'chat-admin', 'chat_id' => '900', 'is_admin' => 1],
            ['id' => 'chat-emp', 'chat_id' => '101', 'is_admin' => 0],
        ]);
    }

    public function test_dono_answers_stock_order_summary_and_delayed_work_by_access(): void
    {
        $this->actingAs(User::findOrFail('admin'));
        $dono = app(DonoChatService::class);

        $stock = $dono->parseIntent('cek stok RAM', [], 'admin', '/components');
        $this->assertSame('check_stock', $stock['intent']);
        $this->assertStringContainsString('RAM DDR4: 1', $stock['reply']);

        $order = $dono->parseIntent('progres pesanan ini', [], 'admin', '/invoices/11111111-1111-1111-1111-111111111111/edit');
        $this->assertStringContainsString('INV-20260122-693', $order['reply']);
        $this->assertStringContainsString('Rp 5.000.000', $order['reply']);

        $summary = $dono->parseIntent('ringkasan', [], 'admin');
        $this->assertStringContainsString('Realisasi anggaran baru belum dilaporkan: 1', $summary['reply']);
        $this->assertStringContainsString('Pekerjaan lewat tenggat: 1', $summary['reply']);

        $delayed = $dono->parseIntent('pekerjaan tertunda', [], 'admin');
        $this->assertStringContainsString('Pemasangan lama', $delayed['reply']);

        $this->actingAs(User::findOrFail('tech-user'));
        $technical = $dono->parseIntent('invoice INV-20260122-693', [], 'employee');
        $this->assertStringContainsString('PT Contoh', $technical['reply']);
        $this->assertStringContainsString('DigiGate Maleo', $technical['reply']);
        $this->assertStringNotContainsString('5.000.000', $technical['reply']);
        $this->assertStringNotContainsString('Terbayar', $technical['reply']);

        $this->actingAs(User::findOrFail('emp-user'));
        $denied = $dono->parseIntent('invoice INV-20260122-693', [], 'employee');
        $this->assertStringContainsString('tidak memiliki akses', $denied['reply']);
    }

    public function test_admin_telegram_records_expense_after_proof_and_employee_cannot_use_dono(): void
    {
        Storage::fake('public');
        config(['filesystems.default' => 'local']);
        $sent = [];
        $telegram = $this->mock(TelegramService::class, function ($mock) use (&$sent) {
            $mock->shouldReceive('adminChatIds')->andReturn(['900']);
            $mock->shouldReceive('enabled')->andReturn(true);
            $mock->shouldReceive('downloadFile')->andReturn(['contents' => 'image-bytes', 'extension' => 'jpg']);
            $mock->shouldReceive('sendMessage')->andReturnUsing(function ($chatId, $text) use (&$sent) {
                $sent[] = [$chatId, $text];

                return true;
            });
        });
        $this->app->instance(TelegramService::class, $telegram);
        $this->mock(TelegramNotifier::class)->shouldIgnoreMissing();

        $handler = app(TelegramBotHandler::class);
        $handler->handle(['message' => ['chat' => ['id' => '101'], 'text' => '/dono']]);
        $this->assertStringContainsString('hanya untuk admin', $sent[0][1]);

        $handler->handle(['message' => ['chat' => ['id' => '900'], 'text' => 'pengeluaran 150000 token listrik']]);
        $this->assertDatabaseCount('expenses', 0);
        $this->assertStringContainsString('Kirim foto bukti', end($sent)[1]);

        $handler->handle(['message' => [
            'chat' => ['id' => '900'],
            'photo' => [['file_id' => 'small'], ['file_id' => 'large']],
        ]]);

        $expense = DB::table('expenses')->first();
        $this->assertNotNull($expense);
        $this->assertSame('token listrik', $expense->description);
        $this->assertEquals(150000, $expense->amount);
        $this->assertNotEmpty($expense->proof_of_payment);
        Storage::disk('public')->assertExists($expense->proof_of_payment);
        $this->assertStringContainsString('tercatat oleh Dono sebagai admin', end($sent)[1]);
        $this->assertSame('admin', DB::table('activity_logs')->where('model_type', \App\Models\Expense::class)->value('user_id'));

        $handler->handle(['message' => ['chat' => ['id' => '900'], 'text' => 'ringkasan']]);
        $this->assertStringContainsString('Ringkasan operasional', end($sent)[1]);
    }
}
