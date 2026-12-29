<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Support\Terbilang;
use Barryvdh\DomPDF\Facade\Pdf;
use Tests\TestCase;

class InvoiceTemplateTest extends TestCase
{
    private function invoice(array $attributes = []): Invoice
    {
        return new Invoice(array_merge([
            'invoice_number' => 'INV-20261229-101',
            'client_name' => 'PT Contoh',
            'invoice_date' => '2026-12-29',
            'items' => [
                'record-a' => ['name' => 'DigiGate Maleo', 'quantity' => 2, 'price' => 5000000],
                'record-b' => ['name' => 'Instalasi', 'quantity' => 1, 'price' => 500000],
            ],
            'discount' => 0,
            'shipping_cost' => 0,
            'total_amount' => 10500000,
            'amount_paid' => 0,
            'status' => 'proforma',
        ], $attributes));
    }

    public function test_proforma_and_paid_invoices_render_formal_details(): void
    {
        $proforma = view('invoices.proforma', ['invoice' => $this->invoice(), 'kopSurat' => null])->render();
        $this->assertStringContainsString('PROFORMA INVOICE', $proforma);
        $this->assertStringContainsString('Sepuluh juta lima ratus ribu rupiah', $proforma);
        $this->assertStringContainsString('3420660391', $proforma);
        $this->assertStringContainsString('<td class="no">2</td>', $proforma);
        $this->assertStringNotContainsString('Diskon', $proforma);
        $this->assertStringNotContainsString('Nomor PO', $proforma);
        $this->assertStringNotContainsString('LUNAS', $proforma);

        $paid = view('invoices.paid', ['invoice' => $this->invoice([
            'status' => 'paid', 'amount_paid' => 10500000, 'paid_date' => '2026-12-30',
            'po_number' => 'PO-77', 'discount' => 100000, 'shipping_cost' => 50000,
        ]), 'kopSurat' => null])->render();
        $this->assertStringContainsString('<h1>INVOICE</h1>', $paid);
        $this->assertStringContainsString('LUNAS', $paid);
        $this->assertStringContainsString('30 Desember 2026', $paid);
        $this->assertStringContainsString('PO-77', $paid);
        $this->assertStringContainsString('- 100.000', $paid);
        $this->assertStringContainsString('Biaya pengiriman', $paid);
    }

    public function test_partially_paid_proforma_shows_remaining_balance_and_builds_pdf(): void
    {
        $invoice = $this->invoice(['status' => 'partially_paid', 'amount_paid' => 4000000]);
        $html = view('invoices.proforma', ['invoice' => $invoice, 'kopSurat' => null])->render();
        $this->assertStringContainsString('Sisa tagihan', $html);
        $this->assertStringContainsString('6.500.000', $html);

        $pdf = Pdf::loadView('invoices.proforma', ['invoice' => $invoice, 'kopSurat' => null])->output();
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_long_po_number_wraps_at_separators(): void
    {
        $invoice = $this->invoice(['po_number' => 'PO/NJT-PROCUREMENT/DIVISI-INFRASTRUKTUR/2026']);
        $html = view('invoices.proforma', ['invoice' => $invoice, 'kopSurat' => null])->render();

        $this->assertStringContainsString('<td>PO/NJT-PROCUREMENT/<br>DIVISI-INFRASTRUKTUR/<br>2026</td>', $html);
    }

    public function test_terbilang_spells_indonesian_amounts(): void
    {
        $this->assertSame('Nol rupiah', Terbilang::rupiah(0));
        $this->assertSame('Sebelas rupiah', Terbilang::rupiah(11));
        $this->assertSame('Seratus dua belas rupiah', Terbilang::rupiah(112));
        $this->assertSame('Seribu lima ratus rupiah', Terbilang::rupiah(1500));
        $this->assertSame('Seratus sebelas ribu rupiah', Terbilang::rupiah(111000));
        $this->assertSame('Satu miliar dua puluh lima juta rupiah', Terbilang::rupiah('1025000000.00'));
    }
}
