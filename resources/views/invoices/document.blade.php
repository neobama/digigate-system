@php
    $title = $isPaid ? 'INVOICE' : 'PROFORMA INVOICE';
    $money = fn ($value) => number_format((float) $value, 0, ',', '.');
    $date = fn ($value) => $value ? \Carbon\Carbon::parse($value)->locale('id')->translatedFormat('d F Y') : '-';
    $items = array_values($invoice->items ?? []);
    $subtotal = array_sum(array_map(fn ($item) => ($item['price'] ?? 0) * ($item['quantity'] ?? 1), $items));
    $discount = (float) $invoice->discount;
    $shipping = (float) $invoice->shipping_cost;
    $paid = (float) $invoice->amount_paid;
    $showPartial = ! $isPaid && $invoice->isPartiallyPaid();
    $wrapPo = function (string $value, int $limit = 24): array {
        $lines = [];
        $line = '';
        foreach (preg_split('~(?<=[/\\-_. ])~u', trim($value)) ?: [$value] as $part) {
            if ($line !== '' && mb_strlen($line.$part) > $limit) {
                $lines[] = rtrim($line);
                $line = '';
            }
            while (mb_strlen($part) > $limit) {
                $lines[] = mb_substr($part, 0, $limit);
                $part = mb_substr($part, $limit);
            }
            $line .= $part;
        }
        if ($line !== '') {
            $lines[] = rtrim($line);
        }

        return $lines;
    };
    $summary = array_values(array_filter([
        ['Subtotal', $money($subtotal), false],
        $discount > 0 ? ['Diskon', '- '.$money($discount), false] : null,
        $shipping > 0 ? ['Biaya pengiriman', $money($shipping), false] : null,
        ['Total (Rp)', $money($invoice->total_amount), true],
        $showPartial ? ['Sudah dibayar', $money($paid), false] : null,
        $showPartial ? ['Sisa tagihan', $money($invoice->remainingAmount()), true] : null,
    ]));
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $isPaid ? 'Invoice' : 'Proforma Invoice' }} {{ $invoice->invoice_number }}</title>
    <style>
        @page { size: A4; margin: 35mm 18mm 30mm 18mm; }
        body { font-family: "Times New Roman", Times, serif; font-size: 11pt; line-height: 1.3; color: #000000; margin: 0; padding: 0; }
        p { margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 0; vertical-align: top; }

        .kop-surat { position: fixed; top: -35mm; left: -18mm; width: 210mm; height: 297mm; z-index: -1; }
        .kop-surat img { width: 210mm; height: 297mm; display: block; }

        .heading { text-align: center; margin-bottom: 8mm; }
        .heading h1 { margin: 0; font-size: 16pt; letter-spacing: 1.5pt; text-decoration: underline; }
        .heading p { margin-top: 1.5mm; }

        .meta { margin-bottom: 7mm; }
        .meta td.client { padding-right: 8mm; }
        .meta td.meta-details { width: 1%; white-space: nowrap; text-align: right; }
        .meta .details { width: auto; margin-left: auto; text-align: left; }
        .meta .details td { white-space: nowrap; }
        .meta .details .key { padding-right: 3mm; }
        .client-name { font-weight: bold; margin-top: 1mm; }
        .details td { padding: 0.4mm 0; }
        .details .key { white-space: nowrap; }
        .details .colon { width: 3.5mm; }

        .items th, .items td { border: 0.75pt solid #000000; padding: 1.8mm 2.2mm; }
        .items th { font-weight: bold; text-align: center; vertical-align: middle; }
        .items tbody tr { page-break-inside: avoid; }
        .items .no { width: 8mm; text-align: center; }
        .items .qty { width: 14mm; text-align: center; }
        .items .price { width: 34mm; white-space: nowrap; }
        .items .amount { width: 32mm; }
        .items td.money { text-align: right; white-space: nowrap; }

        .items td.words { border: none; padding: 3mm 8mm 0 0; }
        .items tr.strong td.sum-label, .items tr.strong td.money { font-weight: bold; }
        .items td.sum-label { white-space: nowrap; }

        .closing { margin-top: 9mm; page-break-inside: avoid; }
        .closing .info { padding-right: 10mm; }
        .section-title { font-weight: bold; margin-bottom: 1mm; }
        .bank { margin-bottom: 5mm; }
        .bank .details .key { width: 25mm; }
        .signature { width: 72mm; text-align: center; }
        .signature .space { height: 22mm; }
        .signature .name { font-weight: bold; text-decoration: underline; }
    </style>
</head>
<body>
    @if($kopSurat ?? null)
    <div class="kop-surat">
        <img src="{{ $kopSurat }}" alt="Kop Surat DigiGate">
    </div>
    @endif

    <div class="heading">
        <h1>{{ $title }}</h1>
        <p>Nomor: {{ $invoice->invoice_number }}</p>
    </div>

    <table class="meta">
        <tr>
            <td class="client">
                <p>Kepada Yth.</p>
                <p class="client-name">{{ $invoice->client_name }}</p>
            </td>
            <td class="meta-details">
                <table class="details" align="right">
                    <tr>
                        <td class="key">Tanggal</td>
                        <td class="colon">:</td>
                        <td>{{ $date($invoice->invoice_date) }}</td>
                    </tr>
                    @if(filled($invoice->po_number))
                    <tr>
                        <td class="key">Nomor PO</td>
                        <td class="colon">:</td>
                        <td>@foreach($wrapPo((string) $invoice->po_number) as $poLine)@if(! $loop->first)<br>@endif{{ $poLine }}@endforeach</td>
                    </tr>
                    @endif
                    @if($isPaid)
                    <tr>
                        <td class="key">Status</td>
                        <td class="colon">:</td>
                        <td><strong>LUNAS</strong></td>
                    </tr>
                    @if($invoice->paid_date)
                    <tr>
                        <td class="key">Tanggal Pelunasan</td>
                        <td class="colon">:</td>
                        <td>{{ $date($invoice->paid_date) }}</td>
                    </tr>
                    @endif
                    @elseif($showPartial)
                    <tr>
                        <td class="key">Status</td>
                        <td class="colon">:</td>
                        <td>Dibayar sebagian</td>
                    </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th class="no">No.</th>
                <th>Keterangan</th>
                <th class="qty">Jumlah</th>
                <th class="price">Harga Satuan (Rp)</th>
                <th class="amount">Total (Rp)</th>
            </tr>
        </thead>
        <tbody>
            @foreach($items as $index => $item)
                @php
                    $quantity = $item['quantity'] ?? 1;
                    $price = $item['price'] ?? 0;
                @endphp
                <tr>
                    <td class="no">{{ $index + 1 }}</td>
                    <td>{{ $item['name'] ?? '' }}</td>
                    <td class="qty">{{ $quantity }}</td>
                    <td class="price money">{{ $money($price) }}</td>
                    <td class="amount money">{{ $money($price * $quantity) }}</td>
                </tr>
            @endforeach
            @foreach($summary as $row => [$label, $value, $strong])
                <tr @class(['strong' => $strong])>
                    @if($row === 0)
                    <td class="words" colspan="3" rowspan="{{ count($summary) }}">
                        <p class="section-title">Terbilang:</p>
                        <p><em>{{ \App\Support\Terbilang::rupiah($invoice->total_amount) }}</em></p>
                    </td>
                    @endif
                    <td class="price sum-label">{{ $label }}</td>
                    <td class="amount money">{{ $value }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="closing">
        <tr>
            <td class="info">
                <div class="bank">
                    <p class="section-title">{{ $isPaid ? 'Rekening perusahaan:' : 'Pembayaran dapat ditransfer melalui:' }}</p>
                    <table class="details">
                        <tr>
                            <td class="key">Bank</td>
                            <td class="colon">:</td>
                            <td>BCA Cabang Matraman</td>
                        </tr>
                        <tr>
                            <td class="key">No. Rekening</td>
                            <td class="colon">:</td>
                            <td>3420660391</td>
                        </tr>
                        <tr>
                            <td class="key">Atas Nama</td>
                            <td class="colon">:</td>
                            <td>PT. Gerbang Digital Indonesia</td>
                        </tr>
                    </table>
                </div>
                <p class="section-title">Catatan:</p>
                <p>Garansi berlaku selama 12 bulan sejak barang diterima.</p>
            </td>
            <td class="signature">
                <p>Jakarta, {{ $date($invoice->invoice_date) }}</p>
                <p>Hormat kami,</p>
                <div class="space"></div>
                <p class="name">Neorafa A. Zulkarnaen</p>
                <p>PT. Gerbang Digital Indonesia</p>
            </td>
        </tr>
    </table>
</body>
</html>
