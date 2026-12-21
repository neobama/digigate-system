@use('App\Enums\AttendanceType')
@use('App\Filament\Employee\Pages\MyTasks')
@use('App\Services\AttendanceWorkingHoursService')
<x-filament-panels::page class="dg-dashboard">
    @php
        $next = $attendance['next_type'];
        $action = match ($next) {
            AttendanceType::TapIn => 'Absen masuk',
            AttendanceType::TapOut => 'Absen pulang',
            null => 'Lihat riwayat',
        };
        $statuses = [
            'pending' => ['Menunggu', 'orange'],
            'approved' => ['Disetujui', 'teal'],
            'rejected' => ['Ditolak', 'rose'],
            'paid' => ['Dibayar', 'blue'],
        ];
    @endphp
    <div class="dg-home" wire:poll.60s.visible>
        <header class="dg-heading">
            <div>
                <p class="dg-date"><x-filament::icon icon="heroicon-o-calendar-days" />{{ $today->translatedFormat('l, j F Y') }}</p>
                <h1>Halo, {{ $employee->name }}</h1>
            </div>
            @if ($teamPending !== null)
                <a class="dg-button" href="{{ $requests[0][2] }}"><x-filament::icon icon="heroicon-o-users" />{{ $teamPending }} pengajuan tim menunggu</a>
            @elseif ($roleLinks)
                <div class="dg-tools">
                    @foreach ($roleLinks as $label => $url)
                        <a class="dg-button" href="{{ $url }}">{{ $label }}</a>
                    @endforeach
                </div>
            @endif
        </header>

        <section class="dg-shift" aria-label="Absensi hari ini">
            <div class="dg-shift-title">
                <x-filament::icon icon="heroicon-o-clock" />
                <h2>Absensi hari ini</h2>
            </div>
            <dl>
                <div><dt>Masuk</dt><dd>{{ $attendance['tap_in'] ? AttendanceWorkingHoursService::formatAttendanceTime($attendance['tap_in']) : '–:–' }}</dd></div>
                <div><dt>Pulang</dt><dd>{{ $attendance['tap_out'] ? AttendanceWorkingHoursService::formatAttendanceTime($attendance['tap_out']) : '–:–' }}</dd></div>
                <div><dt>Durasi</dt><dd>{{ $attendance['working_hours_label'] }}</dd></div>
            </dl>
            <a class="dg-button" href="{{ $attendanceUrl }}#{{ $next ? 'absen' : 'riwayat' }}">
                <x-filament::icon :icon="$next ? 'heroicon-o-camera' : 'heroicon-o-check-circle'" />
                {{ $action }}
            </a>
        </section>

        <nav class="dg-shortcuts" aria-label="Aksi cepat">
            @foreach ($shortcuts as [$label, $icon, $color, $url])
                <a href="{{ $url }}" class="dg-{{ $color }}">
                    <span class="dg-icon"><x-filament::icon :icon="'heroicon-o-'.$icon" /></span>
                    {{ $label }}
                    <x-filament::icon icon="heroicon-m-plus" />
                </a>
            @endforeach
        </nav>

        <div class="dg-columns">
            <section class="dg-card dg-list">
                <div class="dg-between">
                    <h2>Tugas saya hari ini</h2>
                    <a class="dg-link" href="{{ $calendarUrl }}">{{ $tasks->count() > 5 ? 'Lihat semua' : 'Kalender' }} <x-filament::icon icon="heroicon-m-arrow-up-right" /></a>
                </div>
                @forelse ($tasks->take(5) as $task)
                    @php
                        $proof = $task->pivot->proof_images;
                        $hasProof = filled(is_string($proof) ? json_decode($proof, true) : $proof);
                        [$status, $tone] = match (true) {
                            $task->status === 'completed' => ['Selesai', 'teal'],
                            $hasProof => ['Bukti terkirim', 'blue'],
                            default => ['Perlu bukti', 'orange'],
                        };
                    @endphp
                    <a class="dg-row dg-task" href="{{ MyTasks::getUrl(['task' => $task->id]) }}">
                        <span>
                            <strong>{{ $task->title }}</strong>
                            <small>{{ $task->start_time ? substr($task->start_time, 0, 5) : 'Sepanjang hari' }} · Tenggat {{ $task->end_date->isToday() ? 'hari ini' : $task->end_date->locale('id')->translatedFormat('j M') }}</small>
                        </span>
                        <span class="dg-tag dg-{{ $tone }}">{{ $status }}</span>
                        <x-filament::icon icon="heroicon-m-chevron-right" />
                    </a>
                @empty
                    <div class="dg-empty">
                        <x-filament::icon icon="heroicon-o-calendar-days" />
                        <strong>Belum ada tugas hari ini</strong>
                        <a class="dg-link" href="{{ $calendarUrl }}">Lihat jadwal pekerjaan</a>
                    </div>
                @endforelse
            </section>
            <section class="dg-card dg-list">
                <h2>Pengajuan terakhir saya</h2>
                @foreach ($requests as [$label, $state, $url])
                    @php [$status, $tone] = $statuses[$state] ?? ['Belum ada', 'gray']; @endphp
                    <a href="{{ $url }}" class="dg-row">
                        <span>{{ $label }}</span>
                        <span class="dg-tag dg-{{ $tone }}">{{ $status }}</span>
                        <x-filament::icon icon="heroicon-m-chevron-right" />
                    </a>
                @endforeach
            </section>
        </div>
        @include('filament.components.dashboard-details')
    </div>
</x-filament-panels::page>
