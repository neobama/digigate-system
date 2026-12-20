<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class InvoicePaymentService
{
    /**
     * @param  array{amount: float|int|string, payment_id?: string, paid_at?: mixed, method?: ?string, reference?: ?string, notes?: ?string, created_by?: ?string}  $data
     */
    public function recordPayment(Invoice $invoice, array $data): InvoicePayment
    {
        return DB::transaction(function () use ($invoice, $data) {
            $locked = Invoice::lockForUpdate()->findOrFail($invoice->id);

            return $this->append($locked, $data, false);
        });
    }

    public function markFullyPaid(Invoice $invoice, ?string $paidAt = null, ?string $notes = null): ?InvoicePayment
    {
        return DB::transaction(function () use ($invoice, $paidAt, $notes) {
            $locked = Invoice::lockForUpdate()->findOrFail($invoice->id);

            return $this->append($locked, [
                'paid_at' => $paidAt,
                'method' => 'full_settlement',
                'notes' => $notes ?? 'Pelunasan sisa tagihan',
            ], true);
        });
    }

    /** Always lock the parent before reading or changing its payments. */
    private function append(Invoice $invoice, array $data, bool $settle): ?InvoicePayment
    {
        if (in_array($invoice->status, ['cancelled', 'delivered'], true)) {
            throw new InvalidArgumentException('Invoice yang dibatalkan atau sudah dikirim tidak bisa menerima pembayaran baru.');
        }

        $payments = $invoice->payments()->lockForUpdate()->get();
        $paid = $this->paidCents($payments);
        $remaining = $this->cents($invoice->total_amount) - $paid;
        if ($paid !== $this->cents($invoice->amount_paid) || $remaining < 0
            || ($invoice->status === 'paid' && $remaining > 0)) {
            throw new InvalidArgumentException('Riwayat pembayaran tidak sesuai dengan invoice. Rekonsiliasi terlebih dahulu.');
        }

        $paymentId = $data['payment_id'] ?? null;
        if ($paymentId !== null && (! Str::isUuid($paymentId) || $payments->contains('id', $paymentId))) {
            throw new InvalidArgumentException('ID pembayaran tidak valid atau sudah diproses. Periksa riwayat pembayaran.');
        }

        if ($settle && $remaining === 0) {
            return null;
        }
        $amount = $settle ? $remaining : $this->cents($data['amount']);
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal pembayaran harus lebih dari 0.');
        }
        if ($amount > $remaining) {
            throw new InvalidArgumentException(
                'Nominal melebihi sisa tagihan (Rp '.number_format($remaining / 100, 2, ',', '.').').'
            );
        }

        $payment = new InvoicePayment([
            'invoice_id' => $invoice->id,
            'amount' => $amount / 100,
            'paid_at' => $data['paid_at'] ?? now()->toDateString(),
            'method' => $data['method'] ?? null,
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $data['created_by'] ?? auth()->id(),
        ]);
        // Reuse the form UUID as the primary key, so replaying a partial
        // payment cannot insert a second row even if a balance remains.
        if ($paymentId !== null) {
            $payment->id = $paymentId;
        }
        $payment->save();
        $this->syncInvoiceFromPayments($invoice);

        return $payment;
    }

    public function deletePayment(InvoicePayment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $invoice = Invoice::lockForUpdate()->findOrFail($payment->invoice_id);
            if (in_array($invoice->status, ['delivered', 'cancelled'], true)) {
                throw new InvalidArgumentException('Pembayaran invoice terkirim atau dibatalkan tidak bisa dihapus.');
            }

            $current = $invoice->payments()->lockForUpdate()->find($payment->id);
            if ($current) {
                $current->delete();
                $this->syncInvoiceFromPayments($invoice);
            }
        });
    }

    public function syncInvoiceFromPayments(Invoice $invoice): Invoice
    {
        if ($invoice->status === 'cancelled') {
            return $invoice;
        }

        $payments = $invoice->payments()->lockForUpdate()->get(['amount', 'paid_at']);
        $paid = $this->paidCents($payments);
        $total = $this->cents($invoice->total_amount);
        $status = match (true) {
            $invoice->status === 'delivered' => 'delivered',
            $paid === 0 => 'proforma',
            $paid >= $total => 'paid',
            default => 'partially_paid',
        };

        // InvoiceObserver synchronizes the cumulative Income in this transaction.
        $invoice->forceFill([
            'amount_paid' => $paid / 100,
            'status' => $status,
            'paid_date' => $payments->min('paid_at'),
        ])->save();

        return $invoice;
    }

    private function paidCents(Collection $payments): int
    {
        return $payments->sum(fn (InvoicePayment $payment) => $this->cents($payment->amount));
    }

    private function cents(string|float|int $amount): int
    {
        if (! is_numeric($amount) || ! is_finite((float) $amount) || abs((float) $amount) >= 1e13) {
            throw new InvalidArgumentException('Nominal tidak valid.');
        }

        return (int) round((float) $amount * 100);
    }
}
