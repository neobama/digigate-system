<?php

namespace App\Observers;

use App\Models\Invoice;
use App\Services\ActivityLogService;
use App\Services\IncomeRecognitionService;
use App\Services\InvoicePaymentService;

class InvoiceObserver
{
    public function __construct(
        private IncomeRecognitionService $incomeRecognition,
        private InvoicePaymentService $paymentService,
    ) {}

    public function created(Invoice $invoice): void
    {
        ActivityLogService::logCreate($invoice);

        if ((float) $invoice->amount_paid > 0
            || in_array($invoice->status, ['partially_paid', 'paid', 'delivered'], true)) {
            $this->incomeRecognition->ensureForInvoice($invoice);
        }
    }

    public function updated(Invoice $invoice): void
    {
        $oldValues = $invoice->getOriginal();
        $newValues = $invoice->getChanges();
        unset($oldValues['updated_at'], $newValues['updated_at']);

        if (! empty($newValues)) {
            ActivityLogService::logUpdate($invoice, $oldValues, $newValues);
        }

        if ($invoice->wasChanged('total_amount') && $invoice->payments()->exists() && $invoice->status !== 'cancelled') {
            // This update event fires before syncOriginal(). Saving the same
            // dirty model again would recursively trigger this branch.
            $this->paymentService->syncInvoiceFromPayments($invoice->fresh());
            $invoice->refresh();
        }

        if ($invoice->wasChanged(['status', 'amount_paid', 'paid_date', 'invoice_number', 'client_name'])) {
            $this->incomeRecognition->ensureForInvoice($invoice);
        }
    }

    public function deleted(Invoice $invoice): void
    {
        ActivityLogService::logDelete($invoice);
        // incomes.invoice_id cascades on delete
    }
}
