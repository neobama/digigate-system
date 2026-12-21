<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Invoice extends Model
{
    use HasUuids;

    public const ASSEMBLY_STATUSES = ['paid', 'delivered'];

    protected $fillable = [
        'invoice_number',
        'client_name',
        'po_number',
        'invoice_date',
        'paid_date',
        'total_amount',
        'amount_paid',
        'items',
        'shipping_cost',
        'discount',
        'status',
    ];

    protected $casts = [
        'items' => 'array',
        'discount' => 'decimal:2',
        'shipping_cost' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'invoice_date' => 'date',
        'paid_date' => 'date',
        'delivery_received_on' => 'date',
        'assembly_completed_manually' => 'boolean',
    ];

    protected static function booted()
    {
        static::saving(function ($invoice) {
            // Linking a device type must not reprice a historical invoice.
            if (! $invoice->exists || $invoice->isDirty(['discount', 'shipping_cost']) || $invoice->lineAmountsChanged()) {
                $subtotal = 0;
                foreach ($invoice->items ?? [] as $item) {
                    $subtotal += ($item['price'] ?? 0) * ($item['quantity'] ?? 1);
                }
                $invoice->total_amount = $subtotal - ($invoice->discount ?? 0) + ($invoice->shipping_cost ?? 0);
            }

            // paid_date / status for payments are primarily managed by InvoicePaymentService.
            // Keep a safety net for legacy manual status flips without payment rows.
            if (in_array($invoice->status, ['paid', 'delivered'], true) && ! $invoice->paid_date) {
                $invoice->paid_date = now();
            }

            if (in_array($invoice->status, ['proforma', 'cancelled'], true) && (float) $invoice->amount_paid <= 0) {
                $invoice->paid_date = null;
            }
        });
    }

    private function lineAmountsChanged(): bool
    {
        if (! $this->isDirty('items')) {
            return false;
        }

        $amounts = static fn (array $item) => [(string) ($item['quantity'] ?? 1), (string) ($item['price'] ?? 0)];

        return array_map($amounts, array_values($this->items ?? []))
            !== array_map($amounts, array_values($this->getOriginal('items') ?? []));
    }

    public function assemblies()
    {
        return $this->hasMany(Assembly::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class)->orderByDesc('paid_at')->orderByDesc('created_at');
    }

    public function income(): HasOne
    {
        return $this->hasOne(Income::class);
    }

    public function billingDocuments(): HasMany
    {
        return $this->hasMany(Document::class, 'related_invoice_id')
            ->whereIn('category', ['invoice', 'surat_jalan']);
    }

    public function billingDocument(string $type): ?Document
    {
        $number = strtolower($this->invoice_number);

        return $this->billingDocuments->first(function (Document $document) use ($type, $number) {
            if ($type === 'surat_jalan') {
                return $document->category === 'surat_jalan';
            }
            if ($document->category !== 'invoice') {
                return false;
            }

            // Older uploads have a descriptive name, generated PDFs a stable filename.
            $name = strtolower($document->name);
            $file = strtolower($document->file_name);

            return match ($type) {
                'proforma' => $file === "proforma-{$number}.pdf"
                    || (str_contains($name, 'proforma') && str_contains(strstr($name, 'proforma'), $number)),
                'invoice' => $file === "invoice-{$number}.pdf"
                    || (str_contains($name, "invoice {$number}") && ! str_contains($name, 'proforma')),
                default => false,
            };
        });
    }

    public function scopeAwaitingPayment(Builder $query): Builder
    {
        return $query->whereIn('status', ['proforma', 'partially_paid'])
            ->whereRaw('total_amount > COALESCE(amount_paid, 0)');
    }

    public function scopeAwaitingDispatch(Builder $query): Builder
    {
        return $query->whereIn('status', ['proforma', 'partially_paid', 'paid']);
    }

    public function scopeAwaitingReceipt(Builder $query): Builder
    {
        return $query->where('status', 'delivered')->whereNull('delivery_received_on');
    }

    public function remainingAmount(): float
    {
        return max(0, round((float) $this->total_amount - (float) $this->amount_paid, 2));
    }

    public function isFullyPaid(): bool
    {
        return $this->remainingAmount() <= 0.009;
    }

    public function isPartiallyPaid(): bool
    {
        return (float) $this->amount_paid > 0 && ! $this->isFullyPaid();
    }

    public function expectedAssemblyCount(): int
    {
        $total = collect($this->items ?? [])
            ->sum(fn (array $item) => max(1, (int) ($item['quantity'] ?? 1)));

        return max(1, $total);
    }

    public function assemblyCount(): int
    {
        if (isset($this->assemblies_count)) {
            return (int) $this->assemblies_count;
        }

        if ($this->relationLoaded('assemblies')) {
            return $this->assemblies->count();
        }

        return $this->assemblies()->count();
    }

    public function remainingAssemblySlots(): int
    {
        if ($this->assembly_completed_manually) {
            return 0;
        }

        return max(0, $this->expectedAssemblyCount() - $this->assemblyCount());
    }

    public function canCreateMoreAssemblies(): bool
    {
        return $this->remainingAssemblySlots() > 0;
    }

    /** Filter before LIMIT, including the current invoice when editing an assembly. */
    public function scopeWithAssemblySlots(Builder $query, ?string $currentInvoiceId = null): Builder
    {
        // Mirror expectedAssemblyCount(): minimum one unit per line and per invoice.
        $capacity = match ($query->getConnection()->getDriverName()) {
            'sqlite' => <<<'SQL'
                SELECT COALESCE(SUM(MAX(1, COALESCE(CAST(json_extract(item.value, '$.quantity') AS INTEGER), 1))), 1)
                FROM json_each(invoices.items) AS item
                SQL,
            'mysql', 'mariadb' => <<<'SQL'
                SELECT COALESCE(SUM(GREATEST(1, COALESCE(TRUNCATE(item.qty, 0), 1))), 1)
                FROM JSON_TABLE(COALESCE(invoices.items, JSON_ARRAY()), '$[*]'
                    COLUMNS(qty DECIMAL(30, 10) PATH '$.quantity' NULL ON EMPTY NULL ON ERROR)) AS item
                SQL,
        };

        return $query
            ->whereIn('status', self::ASSEMBLY_STATUSES)
            ->where(function (Builder $eligible) use ($capacity, $currentInvoiceId) {
                $eligible->where('invoices.assembly_completed_manually', false)
                    ->whereRaw("(SELECT COUNT(*) FROM assemblies WHERE assemblies.invoice_id = invoices.id) < ($capacity)");
                if ($currentInvoiceId !== null) {
                    $eligible->orWhere('invoices.id', $currentInvoiceId);
                }
            });
    }
}
