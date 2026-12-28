<?php

namespace App\Services;

use App\Models\Assembly;
use App\Models\Invoice;
use App\Models\WarrantyClaim;
use App\Models\WarrantyLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class WarrantyCoverage
{
    public const LABELS = [
        'verified' => 'Cocok dengan invoice resmi',
        'invoice_only' => 'Invoice resmi ditemukan, SN belum tercatat',
        'sn_only' => 'SN ditemukan, nomor invoice belum cocok',
        'invoice_mismatch' => 'SN tidak sesuai invoice',
        'sn_mismatch' => 'SN tidak terdaftar pada invoice',
        'invoice_unpaid' => 'Invoice belum lunas',
        'invoice_cancelled' => 'Invoice dibatalkan',
        'unverified' => 'Belum terverifikasi',
    ];

    /**
     * @return array{
     *     status: string,
     *     label: string,
     *     blocks_portal: bool,
     *     portal_message: ?string,
     *     uses_official_invoice: bool,
     *     invoice_number: ?string,
     *     invoice_date: ?string,
     *     client_name: ?string,
     *     device_type: ?string,
     *     category: ?string,
     *     expires_on: ?string
     * }
     */
    public static function inspect(?string $serial, ?string $invoiceNumber, mixed $invoiceDate = null): array
    {
        $serial = strtoupper(trim((string) $serial));
        $typedInvoice = self::normalizeInvoice($invoiceNumber);
        $assembly = $serial === '' ? null : Assembly::query()
            ->with('invoice')
            ->whereRaw('upper(serial_number) = ?', [$serial])
            ->first();
        $invoice = $typedInvoice === '' ? null : Invoice::query()
            ->whereRaw('upper(invoice_number) = ?', [$typedInvoice])
            ->first();

        $status = 'unverified';
        $blocks = false;
        $message = null;
        $official = null;

        if ($invoice && $invoice->status === 'cancelled') {
            $status = 'invoice_cancelled';
            $blocks = true;
            $message = 'Invoice ini dibatalkan, sehingga pengajuan tidak dapat diproses.';
            $official = $invoice;
        } elseif ($invoice && ! in_array($invoice->status, Invoice::ASSEMBLY_STATUSES, true)) {
            $status = 'invoice_unpaid';
            $blocks = true;
            $message = 'Invoice ini belum lunas. Pengajuan garansi atau service dapat dikirim setelah invoice lunas.';
            $official = $invoice;
        } elseif ($assembly?->invoice) {
            $officialNumber = self::normalizeInvoice($assembly->invoice->invoice_number);
            if ($typedInvoice !== '' && $typedInvoice !== $officialNumber) {
                $status = 'invoice_mismatch';
                $blocks = true;
                $message = 'Serial number dan nomor invoice tidak cocok dengan data DigiGate. Periksa kembali nomor invoice dan serial number pada dokumen pembelian.';
            } else {
                $status = 'verified';
                $official = $assembly->invoice;
            }
        } elseif ($invoice) {
            $serials = $invoice->assemblies()
                ->pluck('serial_number')
                ->map(fn ($value) => strtoupper(trim((string) $value)))
                ->filter();
            if ($serial !== '' && $serials->isNotEmpty() && ! $serials->contains($serial)) {
                $status = 'sn_mismatch';
                $blocks = true;
                $message = 'Serial number tidak terdaftar pada invoice tersebut. Periksa kembali serial number perangkat.';
            } elseif ($serials->contains($serial)) {
                $status = 'verified';
                $official = $invoice;
            } else {
                $status = 'invoice_only';
                $official = $invoice;
            }
        } elseif ($assembly) {
            $status = 'sn_only';
        }

        $officialDate = $official?->invoice_date?->toDateString();
        $categoryDate = $officialDate ?: (filled($invoiceDate) ? Carbon::parse($invoiceDate)->toDateString() : null);

        return [
            'status' => $status,
            'label' => self::LABELS[$status],
            'blocks_portal' => $blocks,
            'portal_message' => $message,
            'uses_official_invoice' => in_array($status, ['verified', 'invoice_only'], true),
            'invoice_number' => $official?->invoice_number,
            'invoice_date' => $officialDate,
            'client_name' => $official?->client_name,
            'device_type' => $assembly?->product_type,
            'category' => $categoryDate ? WarrantyClaimService::resolveClaimCategory($categoryDate) : null,
            'expires_on' => $categoryDate ? WarrantyClaimService::warrantyExpiresAt($categoryDate)->toDateString() : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function forClaim(WarrantyClaim $claim): array
    {
        return self::inspect($claim->assembly_serial_number, $claim->invoice_number, $claim->invoice_date);
    }

    public static function normalizeInvoice(?string $number): string
    {
        return strtoupper(trim((string) $number));
    }

    /**
     * @return Collection<int, WarrantyLog>
     */
    public static function replacements(?string $deviceSerial = null, ?string $search = null): Collection
    {
        $deviceSerial = strtoupper(trim((string) $deviceSerial));
        $search = trim((string) $search);

        return WarrantyLog::query()
            ->where('action_type', 'replace')
            ->with(['warrantyClaim:id,ticket_number,assembly_serial_number,client_name,device_type', 'changedBy:id,name'])
            ->when($deviceSerial !== '', fn ($query) => $query->whereHas(
                'warrantyClaim',
                fn ($claim) => $claim->whereRaw('upper(assembly_serial_number) = ?', [$deviceSerial]),
            ))
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.$search.'%';
                $query->where(function ($query) use ($like) {
                    $query->where('old_component_sn', 'like', $like)
                        ->orWhere('new_component_sn', 'like', $like)
                        ->orWhereHas('warrantyClaim', function ($claim) use ($like) {
                            $claim->where('ticket_number', 'like', $like)
                                ->orWhere('assembly_serial_number', 'like', $like)
                                ->orWhere('client_name', 'like', $like);
                        });
                });
            })
            ->orderByDesc('created_at')
            ->get();
    }
}
