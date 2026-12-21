<?php

namespace App\Services;

use App\Models\Component;
use App\Models\DeviceType;
use App\Models\Invoice;
use Illuminate\Support\Str;

final class InvoiceProgress
{
    /** The list already includes assembly counts and billing documents. */
    public static function stage(Invoice $invoice): string
    {
        return match (true) {
            $invoice->status === 'cancelled' => 'Dibatalkan',
            $invoice->status === 'delivered' => $invoice->delivery_received_on ? 'Diterima pelanggan' : 'Konfirmasi penerimaan',
            $invoice->status !== 'paid' || ! $invoice->isFullyPaid() => 'Menunggu pelunasan',
            $invoice->canCreateMoreAssemblies() => 'Perlu perakitan',
            ! $invoice->billingDocument('surat_jalan') => 'Perlu surat jalan',
            default => 'Siap dikirim',
        };
    }

    /** Calculate demand only when one invoice is opened. Never reserve or consume stock. */
    public function details(Invoice $invoice): array
    {
        $invoice->loadMissing([
            'assemblies' => fn ($query) => $query->orderBy('assembly_date')->orderBy('serial_number'),
            'billingDocuments',
            'payments:id,invoice_id,paid_at,amount',
        ]);
        $cancelled = $invoice->status === 'cancelled';
        $remaining = $invoice->remainingAssemblySlots();
        $checkStock = ! $cancelled && $remaining > 0 && $invoice->status !== 'delivered';
        $stock = [];
        $issues = [];

        if ($checkStock) {
            [$stock, $issues] = $this->stockForRemainingUnits($invoice);
        }

        return [
            'invoice' => $invoice,
            'stage' => self::stage($invoice),
            'remaining' => $remaining,
            'checkStock' => $checkStock,
            'stock' => $stock,
            'shortages' => count(array_filter($stock, fn ($row) => $row['missing'] > 0)),
            'issues' => $issues,
            'deliveryNote' => $invoice->billingDocument('surat_jalan'),
        ];
    }

    private function stockForRemainingUnits(Invoice $invoice): array
    {
        $types = DeviceType::active()->get(['id', 'code', 'name']);
        $ordered = [];
        $issues = [];
        foreach ($invoice->items ?? [] as $item) {
            $name = Str::squish($item['name'] ?? '');
            $code = $item['device_type_code'] ?? null;
            // Old invoices only have free text. Never infer a model from a substring.
            $matches = $types->filter(fn (DeviceType $type) => filled($code)
                ? $type->code === $code
                : in_array(Str::lower($name), [
                    Str::lower($type->code),
                    Str::lower(Str::squish($type->name)),
                    Str::lower('DigiGate '.$type->code),
                ], true));
            if ($matches->count() !== 1) {
                $issues[] = 'Pilih tipe perangkat untuk '.($name ?: 'barang tanpa nama').'.';

                continue;
            }

            $type = $matches->first();
            $ordered[$type->code] = ($ordered[$type->code] ?? 0) + max(1, (int) ($item['quantity'] ?? 1));
        }

        if (! $invoice->items) {
            $issues[] = 'Daftar barang belum diisi.';
        }

        // Do not allocate an unknown or excess assembly to a different model.
        foreach ($invoice->assemblies->countBy('product_type') as $code => $units) {
            if ($units > ($ordered[$code] ?? 0)) {
                $issues[] = "Jumlah rakitan {$code} tidak cocok dengan rincian invoice.";
            }
            $ordered[$code] = max(0, ($ordered[$code] ?? 0) - $units);
        }

        $pending = $types->filter(fn ($type) => ($ordered[$type->code] ?? 0) > 0);
        $pending->load(['components' => fn ($query) => $query->where('is_required', true)]);
        $needed = [];
        foreach ($pending as $type) {
            if ($type->components->isEmpty()) {
                $issues[] = "Komponen wajib {$type->code} belum ditentukan.";
            }
            foreach ($type->components as $part) {
                $name = $part->component_name;
                $needed[$name] = ($needed[$name] ?? 0) + $ordered[$type->code];
            }
        }

        if (! $needed) {
            return [[], $issues];
        }

        $available = Component::available()->whereIn('name', array_keys($needed))
            ->selectRaw('name, COUNT(*) AS quantity')->groupBy('name')->pluck('quantity', 'name');
        $stock = [];
        foreach ($needed as $name => $required) {
            $count = (int) $available->get($name, 0);
            $stock[] = [
                'name' => $name,
                'required' => $required,
                'available' => $count,
                'missing' => max(0, $required - $count),
            ];
        }

        return [collect($stock)->sortByDesc('missing')->values()->all(), array_unique($issues)];
    }
}
