<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Income extends Model
{
    use HasUuids;

    protected $fillable = [
        'invoice_id',
        'description',
        'income_date',
        'amount',
    ];

    protected $casts = [
        'income_date' => 'date',
        'amount' => 'decimal:2',
    ];

    /**
     * Read model only. Linked incomes are cumulative invoice summaries, not
     * individual receipts. A receipt's row key is the payment UUID.
     */
    public function scopeCashLedger(Builder $query): Builder
    {
        $manual = DB::table('incomes')
            ->whereNull('invoice_id')
            ->select('id', 'invoice_id', 'income_date', 'amount', 'description');

        $receipts = DB::table('invoice_payments as p')
            ->join('invoices as i', 'i.id', '=', 'p.invoice_id')
            ->leftJoin('incomes as summary', 'summary.invoice_id', '=', 'p.invoice_id')
            ->where('i.status', '!=', 'cancelled')
            ->select('p.id', 'p.invoice_id', 'p.paid_at as income_date', 'p.amount')
            ->selectRaw('COALESCE(summary.description, i.invoice_number) as description');

        return $query->fromSub($receipts->unionAll($manual), 'incomes');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function isFromInvoice(): bool
    {
        return filled($this->invoice_id);
    }
}
