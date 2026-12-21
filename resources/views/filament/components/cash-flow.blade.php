@php
    $values = array_merge([0], array_column($series, 'income'), array_column($series, 'expense'));
    $span = max($values) - min($values);
    $unit = 10 ** floor(log10(max(1, $span / 4)));
    $step = max(1, ceil($span / 4 / $unit)) * $unit;
    $low = floor(min($values) / $step) * $step;
    $high = max($low + $step, ceil(max($values) / $step) * $step);
    $scale = 100 / ($high - $low);
    $tickLabel = static function ($value) {
        foreach ([1_000_000_000_000 => ' T', 1_000_000_000 => ' M', 1_000_000 => ' jt', 1_000 => ' rb'] as $unit => $suffix) {
            if (abs($value) >= $unit) {
                return str_replace('.', ',', (string) round($value / $unit, 2)).$suffix;
            }
        }
        return $value;
    };
@endphp
<section class="dg-card dg-flow" aria-label="Grafik arus kas">
    <div class="dg-between">
        <h2>Arus kas</h2>
        <select class="dg-range" wire:model.live.number="months" aria-label="Periode grafik arus kas">
            <option value="6">6 bulan terakhir</option>
            <option value="12">12 bulan terakhir</option>
        </select>
    </div>
    <div class="dg-legend"><span>Pemasukan</span><span>Pengeluaran</span></div>
    @if ($span > 0)
        <div class="dg-chart" wire:key="cash-flow-{{ count($series) }}">
            @for ($tick = $low; $tick <= $high; $tick += $step)
                <span class="dg-gridline" style="bottom: {{ ($tick - $low) * $scale }}%" aria-hidden="true">
                    <span>{{ $tickLabel($tick) }}</span>
                </span>
            @endfor
            @foreach ($series as $point)
                <div class="dg-month" tabindex="0" role="img"
                    aria-label="{{ $point['month']->translatedFormat('F Y') }}: pemasukan {{ $money($point['income']) }}, pengeluaran {{ $money($point['expense']) }}">
                    @foreach (['income', 'expense'] as $key)
                        <i class="dg-bar dg-bar-{{ $key }}" style="height: {{ abs($point[$key]) * $scale }}%; bottom: {{ (min(0, $point[$key]) - $low) * $scale }}%"></i>
                    @endforeach
                    <span class="dg-month-label">{{ $point['month']->translatedFormat('M') }}</span>
                    <span class="dg-tooltip" aria-hidden="true">
                        <strong>{{ $point['month']->translatedFormat('F Y') }}</strong>
                        <span>Masuk: {{ $money($point['income']) }}</span>
                        <span>Keluar: {{ $money($point['expense']) }}</span>
                    </span>
                </div>
            @endforeach
        </div>
    @else
        <div class="dg-empty"><x-filament::icon icon="heroicon-o-chart-bar" />Belum ada transaksi pada periode ini.</div>
    @endif
</section>
