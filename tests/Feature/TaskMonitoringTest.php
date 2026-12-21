<?php

namespace Tests\Feature;

use App\Filament\Employee\Pages\TaskMonitoring as SupervisorMonitoring;
use App\Filament\Pages\TaskMonitoring;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskMonitoring as Monitoring;
use App\Services\TelegramService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class TaskMonitoringTest extends TestCase
{
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->travelTo(now()->setDate(2026, 12, 22)->setTime(9, 0));

        DB::statement('CREATE TABLE users (id TEXT PRIMARY KEY, name TEXT, email TEXT)');
        DB::statement('CREATE TABLE employees (id TEXT PRIMARY KEY, user_id TEXT, name TEXT, role TEXT, is_active INTEGER, telegram_chat_id TEXT)');
        DB::statement('CREATE TABLE tasks (id TEXT PRIMARY KEY, title TEXT, description TEXT, category TEXT,
            start_date TEXT, end_date TEXT, start_time TEXT, end_time TEXT, status TEXT, created_by TEXT,
            is_self_assigned INTEGER DEFAULT 0, proof_images TEXT, notes TEXT, created_at TEXT, updated_at TEXT)');
        (require database_path('migrations/2026_01_14_134654_create_task_employee_table.php'))->up();
        (require database_path('migrations/2026_01_18_140619_add_proof_to_task_employee_table.php'))->up();
        DB::statement('ALTER TABLE task_employee ADD COLUMN proof_uploaded_at TEXT NULL');
        foreach (['cashbons', 'reimbursements', 'budget_requests', 'leave_requests'] as $table) {
            DB::statement("CREATE TABLE $table (id TEXT, employee_id TEXT, status TEXT, is_term_loan INTEGER DEFAULT 0, created_at TEXT)");
        }
        DB::table('users')->insert([
            ['id' => 'admin', 'name' => 'Admin', 'email' => 'admin@example.test'],
            ['id' => 'sup-user', 'name' => 'Sari', 'email' => 'sari@example.test'],
            ['id' => 'emp-user', 'name' => 'Budi', 'email' => 'budi@example.test'],
        ]);
        DB::table('employees')->insert([
            ['id' => 'sup', 'user_id' => 'sup-user', 'name' => 'Sari Supervisor', 'role' => 'supervisor', 'is_active' => 1, 'telegram_chat_id' => '900'],
            ['id' => 'budi', 'user_id' => 'emp-user', 'name' => 'Budi Teknisi', 'role' => 'technical', 'is_active' => 1, 'telegram_chat_id' => '101'],
            ['id' => 'rina', 'user_id' => null, 'name' => 'Rina Teknisi', 'role' => 'technical', 'is_active' => 1, 'telegram_chat_id' => '102'],
        ]);

        $this->task('due-today', 'Instalasi kantor', 'in_progress', '2026-12-22', ['budi' => null], 'pemasangan_ftth');
        $this->task('tomorrow', 'Perbaikan jaringan', 'pending', '2026-12-23', ['rina' => null], 'komplain_ftth');
        $this->task('overdue', 'Pemasangan lama', 'late', '2026-12-18', ['budi' => null, 'rina' => ['proofs/rina.jpg']]);
        $this->task('done-missing', 'Servis selesai', 'completed', '2026-12-10', ['budi' => null]);
        $this->task('done-proof', 'Servis lengkap', 'completed', '2026-12-12', ['rina' => ['proofs/a.jpg']]);
        $this->task('old-done', 'Pekerjaan November', 'completed', '2026-11-12', ['rina' => ['proofs/b.jpg']]);
        $this->task('old-open', 'Tunggakan Oktober', 'failed', '2026-10-12', ['budi' => ['proofs/c.jpg']]);
        $this->task('cancelled', 'Dibatalkan', 'cancelled', '2026-12-15', ['budi' => null]);
        $this->task('ancient', 'Terlambat lama', 'late', '2026-11-01', ['rina' => null]);

        $this->actingAs(User::findOrFail('admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function task(string $key, string $title, string $status, string $end, array $assignees, ?string $category = null): void
    {
        $id = (string) Str::uuid();
        $this->ids[$key] = $id;
        DB::table('tasks')->insert([
            'id' => $id, 'title' => $title, 'status' => $status, 'start_date' => $end, 'end_date' => $end,
            'category' => $category, 'created_at' => '2026-12-01 08:00:00',
        ]);
        foreach ($assignees as $employee => $proof) {
            DB::table('task_employee')->insert([
                'id' => (string) Str::uuid(), 'task_id' => $id, 'employee_id' => $employee,
                'proof_images' => $proof ? json_encode($proof) : null,
                'proof_uploaded_at' => $proof ? $end.' 15:00:00' : null,
            ]);
        }
    }

    public function test_board_keeps_unfinished_work_and_limits_completed_work_to_the_selected_month(): void
    {
        $tasks = app(Monitoring::class)->tasks('2026-12');
        $titles = $tasks->pluck('title');

        $this->assertTrue($titles->contains('Tunggakan Oktober'));
        $this->assertTrue($titles->contains('Servis selesai'));
        $this->assertFalse($titles->contains('Pekerjaan November'));
        $this->assertFalse($titles->contains('Dibatalkan'));

        $board = app(Monitoring::class)->board($tasks);
        $this->assertSame(['Perbaikan jaringan'], $board['pending']->pluck('title')->all());
        $this->assertSame(['Instalasi kantor'], $board['in_progress']->pluck('title')->all());
        $this->assertEqualsCanonicalizing(['Pemasangan lama', 'Tunggakan Oktober', 'Terlambat lama'], $board['attention']->pluck('title')->all());
        $this->assertEqualsCanonicalizing(['Servis selesai', 'Servis lengkap'], $board['completed']->pluck('title')->all());

        $overdue = $tasks->firstWhere('title', 'Pemasangan lama');
        $this->assertTrue($overdue['overdue']);
        $this->assertSame(4, $overdue['overdue_days']);
        $this->assertTrue($overdue['missing_proof']);
        $this->assertSame(['Budi Teknisi'], $overdue['without_proof']);
        $this->assertSame('Jatuh tempo hari ini', $tasks->firstWhere('title', 'Instalasi kantor')['due_label']);
        $this->assertTrue($tasks->firstWhere('title', 'Servis selesai')['missing_proof']);
        $this->assertFalse($tasks->firstWhere('title', 'Servis lengkap')['missing_proof']);

        $november = app(Monitoring::class)->tasks('2026-11')->pluck('title');
        $this->assertTrue($november->contains('Pekerjaan November'));
        $this->assertFalse($november->contains('Servis lengkap'));

        $missing = app(Monitoring::class)->tasks('2026-12', missingProofOnly: true)->pluck('title');
        $this->assertFalse($missing->contains('Servis lengkap'));
        $this->assertTrue($missing->contains('Servis selesai'));

        $budi = app(Monitoring::class)->tasks('2026-12', 'budi')->pluck('title');
        $this->assertFalse($budi->contains('Perbaikan jaringan'));
        $ftth = app(Monitoring::class)->tasks('2026-12', category: 'pemasangan_ftth')->pluck('title');
        $this->assertSame(['Instalasi kantor'], $ftth->all());
    }

    public function test_progress_per_employee_counts_overdue_and_missing_proof(): void
    {
        $monitoring = app(Monitoring::class);
        $progress = $monitoring->progress($monitoring->tasks('2026-12'))->keyBy('name');

        $this->assertSame(4, $progress['Budi Teknisi']['total']);
        $this->assertSame(1, $progress['Budi Teknisi']['completed']);
        $this->assertSame(1, $progress['Budi Teknisi']['active']);
        $this->assertSame(2, $progress['Budi Teknisi']['overdue']);
        $this->assertSame(3, $progress['Budi Teknisi']['missing_proof']);
        $this->assertSame(25, $progress['Budi Teknisi']['percent']);

        $this->assertSame(4, $progress['Rina Teknisi']['total']);
        $this->assertSame(1, $progress['Rina Teknisi']['completed']);
        $this->assertSame(2, $progress['Rina Teknisi']['overdue']);
        $this->assertSame(1, $progress['Rina Teknisi']['missing_proof']);
        $this->assertSame('Budi Teknisi', $monitoring->progress($monitoring->tasks('2026-12'))->first()['name']);
    }

    public function test_admin_and_supervisor_can_open_monitoring_and_proof_details(): void
    {
        Livewire::test(TaskMonitoring::class)
            ->assertSee('Desember 2026')
            ->assertSee('Instalasi kantor')
            ->assertSee('Jatuh tempo hari ini')
            ->assertSee('Lewat 4 hari')
            ->assertSee('Progres setiap karyawan')
            ->assertSee('Budi Teknisi')
            ->assertDontSee('Pekerjaan November')
            ->assertDontSee('Dibatalkan')
            ->set('missingProofOnly', true)
            ->assertDontSee('Servis lengkap')
            ->set('missingProofOnly', false)
            ->call('filterEmployee', 'rina')
            ->assertSet('employee', 'rina')
            ->assertDontSee('Servis selesai')
            ->call('previousMonth')
            ->assertSet('month', '2026-11')
            ->assertSee('Pekerjaan November')
            ->mountAction('viewTask', ['task' => $this->ids['overdue']])
            ->assertSee('Belum ada bukti')
            ->assertSee('1 foto');

        $this->get(TaskMonitoring::getUrl())->assertOk()->assertSee('Monitoring pekerjaan');

        $this->actingAs(User::findOrFail('sup-user'));
        Filament::setCurrentPanel(Filament::getPanel('employee'));
        $this->assertTrue(SupervisorMonitoring::canAccess());
        Livewire::test(SupervisorMonitoring::class)->assertSee('Instalasi kantor')->assertSee('Pemasangan lama');
        $this->get(SupervisorMonitoring::getUrl())->assertOk();

        $this->actingAs(User::findOrFail('emp-user'));
        $this->assertFalse(SupervisorMonitoring::canAccess());
        $this->get(SupervisorMonitoring::getUrl())->assertForbidden();
        $this->get(TaskMonitoring::getUrl(panel: 'admin'))->assertForbidden();
    }

    public function test_supervisor_task_link_opens_unfinished_work_from_an_earlier_month(): void
    {
        $this->actingAs(User::findOrFail('sup-user'));
        Filament::setCurrentPanel(Filament::getPanel('employee'));

        Livewire::withQueryParams(['task' => $this->ids['old-open']])
            ->test(\App\Filament\Employee\Pages\MyTasks::class)
            ->assertSet('currentMonth', 10)
            ->assertSet('currentYear', 2026)
            ->assertSet('showUploadModal', true)
            ->assertSee('Tunggakan Oktober');

        $this->actingAs(User::findOrFail('emp-user'));
        Livewire::withQueryParams(['task' => $this->ids['ancient']])
            ->test(\App\Filament\Employee\Pages\MyTasks::class)
            ->assertSet('currentMonth', 12)
            ->assertSet('showUploadModal', false)
            ->assertSet('selectedTask', null);
    }

    public function test_deadline_reminders_reach_assignees_once_a_day_and_skip_old_overdue_work(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        $messages = [];
        $telegram = $this->mock(TelegramService::class, function ($mock) use (&$messages) {
            $mock->shouldReceive('enabled')->andReturn(true);
            $mock->shouldReceive('sendMessage')->andReturnUsing(function ($chatId, $text) use (&$messages) {
                $messages[] = [$chatId, $text];

                return true;
            });
        });
        $this->app->instance(TelegramService::class, $telegram);

        $this->artisan('tasks:remind-deadlines', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame([], $messages);

        $this->artisan('tasks:remind-deadlines')->expectsOutputToContain('2 pengingat tenggat terkirim.')->assertSuccessful();
        $this->artisan('tasks:remind-deadlines')->expectsOutputToContain('0 pengingat tenggat terkirim.')->assertSuccessful();

        $byChat = collect($messages)->mapWithKeys(fn ($message) => [$message[0] => $message[1]]);
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('Instalasi kantor — jatuh tempo hari ini', $byChat['101']);
        $this->assertStringContainsString('Pemasangan lama — lewat tenggat 4 hari', $byChat['101']);
        $this->assertStringContainsString('bukti belum diunggah', $byChat['101']);
        $this->assertStringNotContainsString('Tunggakan Oktober', $byChat['101']);
        $this->assertStringContainsString('Perbaikan jaringan — jatuh tempo besok', $byChat['102']);
        $this->assertStringNotContainsString('Pemasangan lama', $byChat['102']);
        $this->assertStringNotContainsString('Terlambat lama', $byChat['102']);
        $this->assertStringContainsString('/employee/my-tasks', $byChat['101']);
        $this->assertSame('late', Task::find($this->ids['overdue'])->status);
    }
}
