@use('App\Filament\Resources\AssemblyResource')
@use('App\Filament\Resources\ComponentResource')
@use('App\Filament\Resources\InvoiceResource')
@php
    $money = fn ($value) => 'Rp '.number_format($value, 0, ',', '.');
    $cancelled = $invoice->status === 'cancelled';
    $shipped = $invoice->status === 'delivered';
    $received = $shipped && $invoice->delivery_received_on;
    $paid = in_array($invoice->status, ['paid', 'delivered'], true) && $invoice->isFullyPaid();
    $assemblyDone = $remaining === 0;
    $manual = $invoice->assembly_completed_manually;
    $steps = [
        ['Pembayaran', $paid, $paid ? 'Lunas' : ($invoice->isPartiallyPaid() ? 'Sebagian' : 'Belum lunas')],
        ['Perakitan', $assemblyDone, $manual ? 'Sudah' : $invoice->assemblies->count().' / '.$invoice->expectedAssemblyCount().' unit'],
        ['Surat jalan', (bool) $deliveryNote, $deliveryNote ? 'Tersedia' : 'Belum ada'],
        ['Pengiriman', $shipped, $received ? 'Diterima' : ($shipped ? 'Terkirim' : 'Belum dikirim')],
    ];
@endphp
<div class="dg-order">
    <div class="dg-order-next">
        <div>
            <small>{{ $cancelled || $received ? 'Status akhir' : 'Langkah berikutnya' }}</small>
            <h3>{{ $stage }}</h3>
            @if ($received)
                <p>{{ $invoice->delivery_received_by }} · {{ $invoice->delivery_received_on->translatedFormat('d M Y') }}</p>
            @elseif (! $cancelled && ! $shipped && $paid && $assemblyDone && ! $deliveryNote && $manual && $invoice->assemblyCount() < $invoice->expectedAssemblyCount())
                <p>Perakitan ditandai selesai tanpa SN lengkap. Surat jalan memakai nama barang dari invoice, dan kolom SN diisi tanda strip.</p>
            @endif
        </div>
        @if (! $cancelled && ! $received)
            @if ($shipped)
                <x-filament::button wire:click="replaceMountedTableAction('confirmReceipt', '{{ $invoice->id }}')">Catat penerimaan</x-filament::button>
            @elseif (! $paid && $invoice->remainingAmount() > 0.009)
                <x-filament::button wire:click="replaceMountedTableAction('recordPayment', '{{ $invoice->id }}')">Catat pembayaran</x-filament::button>
            @elseif ($paid && ! $assemblyDone)
                <x-filament::button tag="a" :href="AssemblyResource::getUrl('create', ['invoice_id' => $invoice->id])">Buka perakitan</x-filament::button>
            @elseif ($paid && $deliveryNote)
                <x-filament::button wire:click="replaceMountedTableAction('markAsDelivered', '{{ $invoice->id }}')">Tandai terkirim</x-filament::button>
            @elseif ($paid)
                <x-filament::button tag="a" :href="route('invoices.surat-jalan.pdf', $invoice)" target="_blank">Buat surat jalan</x-filament::button>
            @endif
        @endif
    </div>

    <ol class="dg-order-steps" aria-label="Tahapan pesanan">
        @foreach ($steps as [$label, $done, $value])
            <li class="{{ $done ? 'dg-teal' : 'dg-gray' }}">
                <x-filament::icon :icon="$done ? 'heroicon-s-check-circle' : 'heroicon-o-clock'" />
                <div><small>{{ $label }}</small><strong>{{ $value }}</strong></div>
            </li>
        @endforeach
    </ol>

    <section>
        <div class="dg-order-head">
            <h3>Pembayaran</h3>
        </div>
        <dl class="dg-order-money">
            <div><dt>Total invoice</dt><dd>{{ $money($invoice->total_amount) }}</dd></div>
            <div><dt>Dibayar</dt><dd>{{ $money($invoice->amount_paid) }}</dd></div>
            <div><dt>Sisa tagihan</dt><dd>{{ $cancelled ? '—' : $money($invoice->remainingAmount()) }}</dd></div>
        </dl>
        @if ($invoice->payments->isNotEmpty())
            <details>
                <summary>Riwayat pembayaran ({{ $invoice->payments->count() }})</summary>
                @foreach ($invoice->payments as $payment)
                    <div class="dg-order-row"><span>{{ $payment->paid_at->translatedFormat('d M Y') }}</span><b>{{ $money($payment->amount) }}</b></div>
                @endforeach
            </details>
        @endif
    </section>

    <section>
        <div class="dg-order-head">
            <h3>Barang & perakitan</h3>
            <div class="dg-order-next-links">
                @if ($deliveryNote)
                    <button type="button" class="dg-link" wire:click="replaceMountedTableAction('viewSuratJalan', @js($invoice->id))">Lihat surat jalan</button>
                @endif
                @if (! $cancelled)
                    <a class="dg-link" href="{{ InvoiceResource::getUrl('edit', ['record' => $invoice]) }}">Edit invoice</a>
                @endif
            </div>
        </div>
        @forelse ($invoice->items ?? [] as $item)
            <div class="dg-order-row">
                <span>{{ $item['name'] ?? 'Tanpa nama' }} @if (filled($item['device_type_code'] ?? null))<small>· {{ $item['device_type_code'] }}</small>@endif</span>
                <b>{{ $item['quantity'] ?? 1 }} unit</b>
            </div>
        @empty
            <p>Belum ada rincian barang.</p>
        @endforelse
        @if ($invoice->assemblies->isNotEmpty())
            <details>
                <summary>Nomor seri perangkat ({{ $invoice->assemblies->count() }})</summary>
                @foreach ($invoice->assemblies as $assembly)
                    <div class="dg-order-row">
                        <span>{{ $assembly->product_type }} · {{ $assembly->assembly_date?->translatedFormat('d M Y') }}</span>
                        <b>{{ $assembly->serial_number }}</b>
                    </div>
                @endforeach
            </details>
        @endif
    </section>

    @if ($checkStock)
        <section>
            <div class="dg-order-head">
                <h3>Stok untuk {{ $remaining }} unit tersisa</h3>
                @if ($shortages)
                    <span class="dg-tag dg-rose">{{ $shortages }} jenis kurang</span>
                @elseif (! $issues)
                    <span class="dg-tag dg-teal">Stok cukup</span>
                @endif
            </div>
            @if ($issues)
                <div class="dg-order-warning">
                    <b>Perhitungan belum lengkap</b>
                    @foreach ($issues as $issue)<p>{{ $issue }}</p>@endforeach
                </div>
            @endif
            @if ($stock)
                <table>
                    <thead><tr><th>Komponen wajib</th><th>Butuh</th><th>Tersedia</th><th>Kurang</th></tr></thead>
                    <tbody>
                        @foreach ($stock as $part)
                            <tr>
                                <td><a class="dg-link" href="{{ ComponentResource::getUrl(parameters: ['tableFilters' => ['name' => ['value' => $part['name']], 'status' => ['value' => 'available']]]) }}">{{ $part['name'] }}</a></td>
                                <td>{{ $part['required'] }}</td>
                                <td>{{ $part['available'] }}</td>
                                <td>@if ($part['missing'])<span class="dg-tag dg-rose">{{ $part['missing'] }}</span>@else — @endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p>Stok tersedia saat ini, belum dialokasikan khusus untuk pesanan ini.</p>
            @endif
        </section>
    @endif
</div>
