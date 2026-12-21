<x-filament-panels::page>
    <div class="dg-monitor">
        <div class="dg-monitor-toolbar">
            <div class="dg-monitor-month">
                <button type="button" wire:click="previousMonth" aria-label="Bulan sebelumnya"><x-filament::icon icon="heroicon-m-chevron-left" /></button>
                <strong>{{ $monthLabel }}</strong>
                <button type="button" wire:click="nextMonth" aria-label="Bulan berikutnya"><x-filament::icon icon="heroicon-m-chevron-right" /></button>
                <button type="button" class="dg-monitor-today" wire:click="currentMonth">Bulan ini</button>
            </div>
            <label>
                <span>Karyawan</span>
                <select wire:model.live="employee">
                    <option value="">Semua karyawan</option>
                    @foreach ($employees as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span>Kategori</span>
                <select wire:model.live="category">
                    <option value="">Semua kategori</option>
                    @foreach ($categories as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="dg-monitor-check">
                <input type="checkbox" wire:model.live="missingProofOnly">
                <span>Hanya yang belum ada bukti</span>
            </label>
        </div>

        <section class="dg-monitor-summary" aria-label="Ringkasan pekerjaan">
            <div><small>Belum selesai</small><strong>{{ $summary['open'] }}</strong></div>
            <div class="{{ $summary['overdue'] ? 'is-alert' : '' }}"><small>Lewat tenggat</small><strong>{{ $summary['overdue'] }}</strong></div>
            <div><small>Jatuh tempo hari ini / besok</small><strong>{{ $summary['due_soon'] }}</strong></div>
            <button type="button" wire:click="$toggle('missingProofOnly')" class="{{ $missingProofOnly ? 'is-active' : '' }} {{ $summary['missing_proof'] ? 'is-alert' : '' }}">
                <small>Belum ada bukti</small><strong>{{ $summary['missing_proof'] }}</strong>
            </button>
            <div class="is-done"><small>Selesai pada {{ $monthLabel }}</small><strong>{{ $summary['completed'] }}</strong></div>
        </section>

        <p class="dg-monitor-note">Pekerjaan yang belum selesai tetap tampil dari bulan mana pun. Pekerjaan selesai ditampilkan sesuai bulan yang dipilih.</p>

        <section class="dg-kanban" aria-label="Papan pekerjaan">
            @foreach ($columns as $key => $label)
                <div class="dg-kanban-column dg-kanban-{{ $key }}">
                    <header><h2>{{ $label }}</h2><b>{{ $board[$key]->count() }}</b></header>
                    <div class="dg-kanban-cards">
                        @forelse ($board[$key] as $task)
                            <article class="dg-kanban-card" wire:key="task-{{ $task['id'] }}">
                                <div class="dg-kanban-tags">
                                    @if ($task['category'])<span class="dg-tag dg-blue">{{ $task['category'] }}</span>@endif
                                    @if ($task['overdue'])
                                        <span class="dg-tag dg-rose">Lewat {{ $task['overdue_days'] }} hari</span>
                                    @elseif ($task['due_soon'])
                                        <span class="dg-tag dg-orange">{{ $task['due_label'] }}</span>
                                    @endif
                                    @if (in_array($task['status'], ['late', 'failed'], true))
                                        <span class="dg-tag dg-gray">{{ $task['status_label'] }}</span>
                                    @endif
                                </div>
                                <a class="dg-kanban-title" href="{{ $taskUrl($task['id']) }}">{{ $task['title'] }}</a>
                                <p class="dg-kanban-date"><x-filament::icon icon="heroicon-o-calendar" />{{ $task['start'] }}@if ($task['end'] !== $task['start']) – {{ $task['end'] }}@endif</p>
                                <p class="dg-kanban-people">{{ collect($task['assignees'])->pluck('name')->join(', ') ?: 'Belum ada petugas' }}</p>
                                <div class="dg-kanban-foot">
                                    @if ($task['missing_proof'])
                                        <span class="dg-kanban-proof is-missing">Bukti {{ $task['proof_done'] }}/{{ count($task['assignees']) }}</span>
                                    @elseif ($task['assignees'])
                                        <span class="dg-kanban-proof">Bukti {{ $task['proof_done'] }}/{{ count($task['assignees']) }}</span>
                                    @endif
                                    {{ $this->viewTaskAction(['task' => $task['id']]) }}
                                </div>
                            </article>
                        @empty
                            <p class="dg-kanban-empty">Tidak ada pekerjaan.</p>
                        @endforelse
                    </div>
                </div>
            @endforeach
        </section>

        <section class="dg-monitor-progress">
            <div class="dg-monitor-progress-head">
                <h2>Progres setiap karyawan</h2>
                <p>Dihitung dari pekerjaan yang tampil di papan. Klik nama untuk melihat pekerjaan karyawan tersebut.</p>
            </div>
            @if ($progress->isEmpty())
                <p class="dg-kanban-empty">Belum ada pekerjaan yang ditugaskan.</p>
            @else
                <div class="dg-monitor-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Karyawan</th>
                                <th>Ditugaskan</th>
                                <th>Selesai</th>
                                <th>Berjalan</th>
                                <th>Lewat tenggat</th>
                                <th>Belum ada bukti</th>
                                <th>Progres</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($progress as $person)
                                <tr class="{{ $employee === $person['id'] ? 'is-selected' : '' }}">
                                    <td><button type="button" class="dg-link" wire:click="filterEmployee('{{ $person['id'] }}')">{{ $person['name'] }}</button></td>
                                    <td data-label="Ditugaskan">{{ $person['total'] }}</td>
                                    <td data-label="Selesai">{{ $person['completed'] }}</td>
                                    <td data-label="Berjalan">{{ $person['active'] }}</td>
                                    <td data-label="Lewat tenggat">@if ($person['overdue'])<span class="dg-tag dg-rose">{{ $person['overdue'] }}</span>@else 0 @endif</td>
                                    <td data-label="Belum ada bukti">@if ($person['missing_proof'])<span class="dg-tag dg-orange">{{ $person['missing_proof'] }}</span>@else 0 @endif</td>
                                    <td data-label="Progres">
                                        <div class="dg-monitor-bar" role="img" aria-label="{{ $person['percent'] }} persen selesai">
                                            <span style="width: {{ $person['percent'] }}%"></span>
                                        </div>
                                        <small>{{ $person['percent'] }}%</small>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
