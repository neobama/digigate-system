<?php

namespace App\Services;

use App\Models\BudgetRequest;
use App\Models\Component;
use App\Models\Invoice;
use App\Models\Task;
use App\Models\User;
use App\Models\WarrantyClaim;

final class DonoOperations
{
    /**
     * @return array{reply: string, intent: string, action: null}|null
     */
    public function answer(string $message, string $panel, string $page, ?User $user): ?array
    {
        $lower = mb_strtolower(trim($message), 'UTF-8');
        if ($lower === '') {
            return null;
        }

        if (preg_match('/\b(ringkasan|rekap hari ini)\b/u', $lower)) {
            return $this->reply($this->summary($panel, $user), 'daily_summary');
        }

        if (preg_match('/\b(tertunda|lewat tenggat|terlambat|belum ada bukti)\b/u', $lower)) {
            return $this->reply($this->delayed($panel, $user), 'delayed_work');
        }

        if (preg_match('/\b(stok|stock)\b/u', $lower)) {
            return $this->reply($this->stock($message, $user, $panel), 'check_stock');
        }

        if (preg_match('/\bINV-[A-Z0-9-]+\b/i', $message) || preg_match('/\b(progres|pesanan ini|invoice ini|pesanan)\b/u', $lower)) {
            return $this->reply($this->order($message, $page, $panel, $user), 'check_order');
        }

        return null;
    }

    private function summary(string $panel, ?User $user): string
    {
        if ($this->isAdmin($panel, $user)) {
            $lines = [
                'Ringkasan operasional '.now()->locale('id')->translatedFormat('d F Y').':',
                '• Pesanan belum terkirim: '.Invoice::awaitingDispatch()->count(),
                '• Perlu konfirmasi penerimaan: '.Invoice::awaitingReceipt()->count(),
                '• Perakitan belum lengkap: '.Invoice::withAssemblySlots()->count(),
                '• Pengajuan menunggu: kasbon '.$this->pending('cashbons').', reimbursement '.$this->pending('reimbursements').', anggaran '.$this->pending('budget_requests').', izin '.$this->pending('leave_requests'),
                '• Pekerjaan lewat tenggat: '.Task::overdue()->count(),
                '• Klaim garansi baru: '.WarrantyClaim::query()->where('status', 'pending')->count(),
                '• Realisasi anggaran baru belum dilaporkan: '.$this->newUnreportedBudgets(),
            ];

            return implode("\n", $lines);
        }

        $employee = $user?->employee;
        if ($employee?->isSupervisor()) {
            return implode("\n", [
                'Ringkasan tim '.now()->locale('id')->translatedFormat('d F Y').':',
                '• Pekerjaan lewat tenggat: '.Task::overdue()->count(),
                '• Izin menunggu persetujuan: '.$this->pending('leave_requests'),
            ]);
        }

        if (! $employee) {
            return 'Ringkasan ini hanya tersedia setelah masuk ke panel.';
        }

        $overdue = Task::overdue()->whereHas('employees', fn ($query) => $query->where('employees.id', $employee->id))->count();

        return "Ringkasan pekerjaan Anda:\n• Pekerjaan lewat tenggat: {$overdue}";
    }

    private function delayed(string $panel, ?User $user): string
    {
        $employee = $user?->employee;
        $tasks = Task::query()->overdue()->with('calendarEmployees')->orderBy('end_date');
        if (! $this->isAdmin($panel, $user) && ! $employee?->isSupervisor()) {
            if (! $employee) {
                return 'Data pekerjaan tertunda tidak tersedia.';
            }
            $tasks->whereHas('employees', fn ($query) => $query->where('employees.id', $employee->id));
        }

        $rows = $tasks->limit(5)->get(['id', 'title', 'end_date', 'status']);
        $lines = ['Pekerjaan yang tertunda:'];
        if ($rows->isEmpty()) {
            $lines[] = '• Tidak ada pekerjaan lewat tenggat.';
        }
        foreach ($rows as $task) {
            $people = $task->calendarEmployees->pluck('name')->join(', ') ?: 'belum ada petugas';
            $lines[] = '• '.$task->title.' · '.$task->end_date?->format('d/m/Y').' · '.$people;
        }

        if ($this->isAdmin($panel, $user)) {
            $lines[] = 'Pesanan belum terkirim: '.Invoice::awaitingDispatch()->count();
            $lines[] = 'Pengajuan menunggu lebih dari 1 hari: '.$this->oldPending();
            $lines[] = 'Realisasi anggaran baru belum dilaporkan: '.$this->newUnreportedBudgets();
        } elseif ($employee?->isSupervisor()) {
            $lines[] = 'Izin menunggu persetujuan: '.$this->pending('leave_requests');
        }

        return implode("\n", $lines);
    }

    private function stock(string $message, ?User $user, string $panel): string
    {
        if (! $user) {
            return 'Masuk dulu untuk mengecek stok.';
        }

        $term = trim(preg_replace('/\b(cek|lihat|berapa|stok|stock|komponen|yang|tersedia)\b/iu', ' ', $message) ?? '');
        $term = trim(preg_replace('/\s+/', ' ', $term) ?? '');
        $query = Component::query()->available();
        if ($term !== '') {
            $query->where(function ($query) use ($term) {
                $query->where('name', 'like', '%'.$term.'%')->orWhere('sn', 'like', '%'.$term.'%');
            });
        }

        $rows = $query->selectRaw('name, COUNT(*) as quantity')
            ->groupBy('name')
            ->orderBy('name')
            ->limit(8)
            ->get();

        if ($rows->isEmpty()) {
            return $term === '' ? 'Tidak ada komponen tersedia.' : 'Tidak ada stok tersedia untuk "'.$term.'".';
        }

        $lines = ['Stok tersedia:'];
        foreach ($rows as $row) {
            $lines[] = '• '.$row->name.': '.$row->quantity;
        }

        return implode("\n", $lines);
    }

    private function order(string $message, string $page, string $panel, ?User $user): string
    {
        $invoice = $this->findInvoice($message, $page);
        if (! $invoice) {
            return 'Sebutkan nomor invoice, atau buka halaman invoice itu lalu tanyakan progresnya.';
        }

        $technical = $panel === 'employee' && $user?->employee?->isTechnical();
        $finance = $panel === 'employee' && $user?->employee?->isFinance();
        if (! $this->isAdmin($panel, $user) && ! $technical && ! $finance) {
            return 'Anda tidak memiliki akses untuk melihat progres invoice ini.';
        }

        $items = collect($invoice->items ?? [])->map(function ($item) {
            $name = $item['name'] ?? 'Barang';
            $qty = (int) ($item['quantity'] ?? 1);

            return $name.' x'.$qty;
        })->join(', ') ?: '-';

        if ($technical) {
            return implode("\n", [
                'Invoice '.$invoice->invoice_number,
                'Pelanggan: '.($invoice->client_name ?: '-'),
                'Barang: '.$items,
            ]);
        }

        $invoice->loadMissing(['assemblies', 'billingDocuments']);
        $lines = [
            'Invoice '.$invoice->invoice_number,
            'Pelanggan: '.($invoice->client_name ?: '-'),
            'Status: '.$invoice->status,
            'Tahap: '.InvoiceProgress::stage($invoice),
            'Barang: '.$items,
            'Terbayar: Rp '.number_format((float) $invoice->amount_paid, 0, ',', '.').' dari Rp '.number_format((float) $invoice->total_amount, 0, ',', '.'),
            'Perakitan: '.$invoice->assemblyCount().' dari '.$invoice->expectedAssemblyCount(),
        ];

        return implode("\n", $lines);
    }

    private function findInvoice(string $message, string $page): ?Invoice
    {
        if (preg_match('/\b(INV-[A-Z0-9-]+)\b/i', $message, $match)) {
            return Invoice::query()->whereRaw('upper(invoice_number) = ?', [strtoupper($match[1])])->first();
        }

        if (preg_match('#/invoices/([0-9a-fA-F-]{36})#', $page, $match)) {
            return Invoice::query()->find($match[1]);
        }

        return null;
    }

    private function isAdmin(string $panel, ?User $user): bool
    {
        return $panel === 'admin' && $user !== null && $user->employee === null;
    }

    private function pending(string $table): int
    {
        return (int) \Illuminate\Support\Facades\DB::table($table)->where('status', 'pending')->count();
    }

    private function oldPending(): int
    {
        $cutoff = now()->subDay();
        $total = 0;
        foreach (['cashbons', 'reimbursements', 'budget_requests', 'leave_requests'] as $table) {
            $total += (int) \Illuminate\Support\Facades\DB::table($table)->where('status', 'pending')->where('created_at', '<=', $cutoff)->count();
        }

        return $total;
    }

    private function newUnreportedBudgets(): int
    {
        return BudgetRequest::query()
            ->where('status', 'paid')
            ->whereNull('realization_submitted_at')
            ->where('paid_at', '>=', '2026-12-28 00:00:00')
            ->count();
    }

    /** @return array{reply: string, intent: string, action: null} */
    private function reply(string $text, string $intent): array
    {
        return ['reply' => $text, 'intent' => $intent, 'action' => null];
    }
}
