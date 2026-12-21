<x-filament-panels::page class="dg-dashboard">
    @php
        $money = fn ($value) => 'Rp '.number_format($value ?? 0, 0, ',', '.');
        $net = $current['income'] - $current['expense'];
        $metrics = [
            ['Pemasukan', $current['income'], 'arrow-down-left', 'blue', $incomeUrl, $previous['income']],
            ['Pengeluaran', $current['expense'], 'arrow-up-right', 'orange', $expenseUrl, $previous['expense']],
            ['Arus kas bersih', $net, 'arrows-right-left', $net < 0 ? 'rose' : 'teal', $reportUrl, null],
            ['Tagihan belum lunas', $counts->outstanding, 'document-text', 'violet', $unpaidUrl, null],
        ];
    @endphp
    <div class="dg-home" wire:poll.30s.visible>
        <header class="dg-heading">
            <div>
                <p class="dg-date"><x-filament::icon icon="heroicon-o-calendar-days" />{{ $today->translatedFormat('l, j F Y') }}</p>
                <h1>Ringkasan bisnis</h1>
            </div>
            <div class="dg-tools">
                <a class="dg-button" href="{{ $reportUrl }}"><x-filament::icon icon="heroicon-o-chart-bar" />Laporan keuangan</a>
                @if ($createUrl)
                    <a class="dg-button dg-primary" href="{{ $createUrl }}"><x-filament::icon icon="heroicon-m-plus" />Buat invoice</a>
                @endif
            </div>
        </header>

        <section class="dg-metrics" aria-label="Keuangan bulan ini dan tagihan terbuka">
            @foreach ($metrics as [$label, $amount, $icon, $color, $url, $prior])
                <a class="dg-card dg-metric dg-{{ $color }}" href="{{ $url }}">
                    <span class="dg-label"><span class="dg-icon"><x-filament::icon :icon="'heroicon-o-'.$icon" /></span>{{ $label }}</span>
                    <strong>{{ $money($amount) }}</strong>
                    <span class="dg-note">
                        @if ($loop->last)
                            {{ $counts->unpaid }} invoice · Semua periode
                        @elseif ($prior !== null && $prior > 0)
                            @php $delta = 100 * ($amount - $prior) / $prior; @endphp
                            <b>{{ $delta > 0 ? '+' : '' }}{{ number_format($delta, 1, ',', '.') }}%</b>
                            vs {{ $previous['month']->translatedFormat('M Y') }}
                        @else
                            {{ $today->translatedFormat('F Y') }}
                        @endif
                    </span>
                </a>
            @endforeach
        </section>

        <div class="dg-columns">
            @include('filament.components.cash-flow')
            <section class="dg-card dg-list">
                <h2>Perlu tindakan</h2>
                <details class="dg-approvals" wire:ignore.self>
                    <summary class="dg-row dg-orange">
                        <span class="dg-icon"><x-filament::icon icon="heroicon-o-clipboard-document-check" /></span>
                        <span>Menunggu persetujuan</span>
                        <b>{{ array_sum(array_column($approvals, 1)) }}</b>
                        <x-filament::icon icon="heroicon-m-chevron-down" />
                    </summary>
                    <a href="{{ \App\Filament\Pages\ApprovalCenter::getUrl() }}" class="dg-subrow"><b>Buka pusat persetujuan</b></a>
                    @foreach ($approvals as [$label, $count, $url])
                        <a href="{{ $url }}" class="dg-subrow">{{ $label }}<b>{{ $count }}</b></a>
                    @endforeach
                </details>
                @foreach ($actions as [$label, $count, $url, $icon, $color])
                    <a href="{{ $url }}" class="dg-row dg-{{ $color }}">
                        <span class="dg-icon"><x-filament::icon :icon="'heroicon-o-'.$icon" /></span>
                        <span>{{ $label }}</span>
                        <b>{{ $count }}</b>
                        <x-filament::icon icon="heroicon-m-chevron-right" />
                    </a>
                @endforeach
            </section>
        </div>

        <section class="dg-card dg-receipts" aria-label="Rincian pemasukan">
            <a href="{{ $issuedUrl }}"><span>Invoice terbit bulan ini</span><strong>{{ $counts->issued }} invoice</strong></a>
            <a href="{{ $receiptsUrl }}"><span>Pembayaran invoice bulan ini</span><strong>{{ $money($current['receipts']) }}</strong></a>
            <a href="{{ $manualUrl }}"><span>Pemasukan manual bulan ini</span><strong>{{ $money($current['income'] - $current['receipts']) }}</strong></a>
            <a href="{{ $previousUrl }}"><span>Pembayaran invoice bulan lalu</span><strong>{{ $money($previous['receipts']) }}</strong></a>
        </section>
        @include('filament.components.dashboard-details')
    </div>
</x-filament-panels::page>
