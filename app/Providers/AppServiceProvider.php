<?php

namespace App\Providers;

use App\Filament\Support\FilamentActions;
use App\Models\Assembly;
use App\Models\Attendance;
use App\Models\BudgetRequest;
use App\Models\Cashbon;
use App\Models\Invoice;
use App\Models\Reimbursement;
use App\Models\Task;
use App\Models\User;
use App\Observers\AssemblyObserver;
use App\Observers\AttendanceObserver;
use App\Observers\BudgetRequestObserver;
use App\Observers\CashbonObserver;
use App\Observers\InvoiceObserver;
use App\Observers\ReimbursementObserver;
use App\Observers\TaskObserver;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use App\Listeners\LogUserLogin;
use App\Listeners\LogUserLogout;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        FilamentActions::registerMacros();

        Gate::define('manage-invoices', fn (User $user): bool => $user->employee === null || $user->employee->isFinance());

        // Force HTTPS jika APP_ENV production dan APP_URL menggunakan HTTPS
        if (config('app.env') === 'production' && str_starts_with(config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Konfigurasi Livewire untuk menggunakan disk lokal untuk temporary files
        // Ini mencegah error 404 saat validasi file upload dengan S3
        // Temporary files akan disimpan di local disk, kemudian dipindahkan ke S3 saat form disubmit
        // Set default disk untuk temporary file uploads ke 'local' jika belum dikonfigurasi
        config(['livewire.temporary_file_upload.disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK', 'local')]);

        // Register observers
        Assembly::observe(AssemblyObserver::class);
        Attendance::observe(AttendanceObserver::class);
        Reimbursement::observe(ReimbursementObserver::class);
        Cashbon::observe(CashbonObserver::class);
        Task::observe(TaskObserver::class);
        Invoice::observe(InvoiceObserver::class);
        BudgetRequest::observe(BudgetRequestObserver::class);
        
        // Register event listeners for activity logging
        Event::listen(Login::class, LogUserLogin::class);
        Event::listen(Logout::class, LogUserLogout::class);
        
        // Schedule task to check late and failed tasks every hour
        $this->app->booted(function () {
            $schedule = $this->app->make(Schedule::class);
            $schedule->command('tasks:check-failed')->hourly();

            $tz = config('app.timezone', 'Asia/Jakarta');

            // Pengingat absensi hari kerja (Senin–Jumat)
            $schedule->command('attendance:remind tap_in')
                ->weekdays()
                ->at('10:00')
                ->timezone($tz)
                ->withoutOverlapping();

            $schedule->command('attendance:remind tap_out')
                ->weekdays()
                ->at('18:00')
                ->timezone($tz)
                ->withoutOverlapping();

            $schedule->command('attendance:daily-summary')
                ->dailyAt('21:00')
                ->timezone($tz)
                ->withoutOverlapping();

            // Pengingat pengajuan yang menunggu persetujuan lebih dari 24 jam.
            $schedule->command('approvals:remind')
                ->weekdays()
                ->dailyAt('09:00')
                ->timezone($tz)
                ->withoutOverlapping();

            // Pengingat tenggat pekerjaan untuk petugas yang ditugaskan.
            $schedule->command('tasks:remind-deadlines')
                ->weekdays()
                ->dailyAt('08:30')
                ->timezone($tz)
                ->withoutOverlapping();

            // Pengingat realisasi anggaran baru. Anggaran yang dibayar sebelum 28 Desember 2026 tidak diingatkan.
            $schedule->command('budgets:remind-realization')
                ->weekdays()
                ->dailyAt('09:30')
                ->timezone($tz)
                ->withoutOverlapping();
        });
    }
}
