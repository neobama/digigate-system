<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Models\Invoice;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data) {
            $invoice = Invoice::lockForUpdate()->findOrFail($record->id);
            $invoice->update($data);
            if ($invoice->amount_paid > $invoice->total_amount
                || ($invoice->status === 'delivered' && ! $invoice->isFullyPaid())) {
                throw ValidationException::withMessages([
                    'data.items' => 'Total tidak boleh kurang dari pembayaran atau mengubah saldo invoice terkirim.',
                ]);
            }

            return $record->refresh();
        });
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->visible(fn (Invoice $record) => ! $record->payments()->exists())
                ->using(fn (Invoice $record) => DB::transaction(function () use ($record) {
                    $invoice = Invoice::lockForUpdate()->findOrFail($record->id);

                    return ! $invoice->payments()->lockForUpdate()->first() && $invoice->delete();
                })),
        ];
    }
}
