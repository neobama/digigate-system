<div class="dg-monitor-detail">
    @if (! $task)
        <p>Pekerjaan tidak ditemukan.</p>
    @else
        <div class="dg-approval-meta">
            <span class="dg-tag dg-blue">{{ $task['status_label'] }}</span>
            @if ($task['category'])<span>{{ $task['category'] }}</span>@endif
            <span>{{ $task['start'] }}@if ($task['end'] !== $task['start']) – {{ $task['end'] }}@endif</span>
            @if ($task['overdue'])<span class="dg-tag dg-rose">Lewat {{ $task['overdue_days'] }} hari</span>@endif
        </div>
        @forelse ($task['assignees'] as $assignee)
            <section>
                <div class="dg-order-head">
                    <h3>{{ $assignee['name'] }}</h3>
                    @if ($assignee['has_proof'])
                        <span class="dg-tag dg-teal">{{ $assignee['proof_count'] }} foto</span>
                    @else
                        <span class="dg-tag {{ $task['proof_due'] ? 'dg-rose' : 'dg-gray' }}">Belum ada bukti</span>
                    @endif
                </div>
                @if ($assignee['uploaded_at'])
                    <p>Diunggah {{ $assignee['uploaded_at'] }}</p>
                @endif
                @if (filled($assignee['notes']))
                    <p>{{ $assignee['notes'] }}</p>
                @endif
                @if ($assignee['proof_urls'])
                    <div class="dg-monitor-proofs">
                        @foreach ($assignee['proof_urls'] as $url)
                            <a href="{{ $url }}" target="_blank" rel="noopener"><img src="{{ $url }}" alt="Bukti pekerjaan {{ $assignee['name'] }}" loading="lazy"></a>
                        @endforeach
                    </div>
                    @if ($assignee['proof_count'] > count($assignee['proof_urls']))
                        <p>Dan {{ $assignee['proof_count'] - count($assignee['proof_urls']) }} foto lainnya.</p>
                    @endif
                @endif
            </section>
        @empty
            <p>Pekerjaan ini belum memiliki petugas.</p>
        @endforelse
    @endif
</div>
