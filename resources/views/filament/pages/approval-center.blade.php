<x-filament-panels::page>
    <div class="dg-approvals-page" wire:poll.60s.visible>
        @unless ($supervisor)
            <nav class="dg-approval-filters" aria-label="Jenis pengajuan">
                <button type="button" wire:click="$set('type', 'all')" class="{{ $type === 'all' ? 'is-active' : '' }}" aria-pressed="{{ $type === 'all' ? 'true' : 'false' }}">
                    Semua <b>{{ array_sum($counts) }}</b>
                </button>
                @foreach ($types as $key => $label)
                    <button type="button" wire:click="$set('type', '{{ $key }}')" class="{{ $type === $key ? 'is-active' : '' }}" aria-pressed="{{ $type === $key ? 'true' : 'false' }}">
                        {{ $label }} <b>{{ $counts[$key] ?? 0 }}</b>
                    </button>
                @endforeach
            </nav>
        @else
            <p class="dg-approval-intro">Pengajuan izin, cuti, sakit, dan lembur dari karyawan lain yang menunggu keputusan Anda. Pengajuan milik Anda sendiri diproses oleh admin.</p>
        @endunless

        @if ($rows->isEmpty())
            <section class="dg-approval-empty">
                <x-filament::icon icon="heroicon-o-check-circle" />
                <h2>Tidak ada pengajuan yang menunggu</h2>
                <p>Pengajuan baru akan muncul di halaman ini.</p>
            </section>
        @else
            <p class="dg-approval-intro">{{ $rows->count() }} pengajuan menunggu keputusan. Yang paling lama menunggu ditampilkan lebih dulu.</p>
            <div class="dg-approval-list">
                @foreach ($rows as $row)
                    <article class="dg-approval-card" wire:key="{{ $row['key'] }}">
                        <div class="dg-approval-main">
                            <div class="dg-approval-meta">
                                <span class="dg-tag dg-blue">{{ $row['type_label'] }}</span>
                                <span class="dg-approval-wait {{ $row['overdue'] ? 'is-overdue' : '' }}">
                                    <x-filament::icon icon="heroicon-o-clock" />
                                    Menunggu {{ $row['waiting'] }}
                                </span>
                                <span>{{ $row['created_at']->locale('id')->translatedFormat('d M Y, H:i') }}</span>
                            </div>
                            <h2>{{ $row['employee'] }}</h2>
                            <p class="dg-approval-title">{{ $row['title'] }}</p>
                            @if (filled($row['detail']))
                                <p class="dg-approval-detail">{{ $row['detail'] }}</p>
                            @endif
                            @if ($row['attachments'])
                                <div class="dg-approval-files">
                                    @foreach ($row['attachments'] as $label => $url)
                                        <a class="dg-link" href="{{ $url }}" target="_blank" rel="noopener">
                                            <x-filament::icon icon="heroicon-o-paper-clip" />{{ $label }}
                                        </a>
                                    @endforeach
                                </div>
                            @elseif (in_array($row['type'], ['reimbursement', 'budget'], true))
                                <p class="dg-approval-detail">Belum ada lampiran.</p>
                            @endif
                        </div>
                        <div class="dg-approval-side">
                            @if ($row['amount'] !== null)
                                <strong class="dg-approval-amount">Rp {{ number_format($row['amount'], 0, ',', '.') }}</strong>
                            @endif
                            <div class="dg-approval-actions">
                                {{ $this->approveRequestAction(['type' => $row['type'], 'id' => $row['id'], 'employee' => $row['employee']]) }}
                                {{ $this->rejectRequestAction(['type' => $row['type'], 'id' => $row['id'], 'employee' => $row['employee']]) }}
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
