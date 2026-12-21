@use('App\Services\DeviceTypeCatalog')
<div class="space-y-4 text-sm">
    <dl class="grid grid-cols-2 gap-4">
        <div>
            <dt class="text-gray-500 dark:text-gray-400">Produk</dt>
            <dd class="font-medium">{{ DeviceTypeCatalog::deviceTypeOptions(false)[$assembly->product_type] ?? $assembly->product_type }}</dd>
        </div>
        <div>
            <dt class="text-gray-500 dark:text-gray-400">Tanggal perakitan</dt>
            <dd class="font-medium">{{ $assembly->assembly_date?->translatedFormat('d M Y') ?? '—' }}</dd>
        </div>
        <div class="col-span-full">
            <dt class="text-gray-500 dark:text-gray-400">Nomor invoice</dt>
            <dd class="font-medium">{{ $assembly->invoice?->invoice_number ?? '—' }}</dd>
        </div>
    </dl>
    <h3 class="font-semibold">Komponen terpasang ({{ count($serials) }})</h3>
    <ul class="divide-y divide-gray-200 dark:divide-white/10">
        @forelse ($serials as $slot => $sn)
            @php
                $component = $components->get($sn);
                [$status, $color] = match ($component?->status) {
                    'used' => ['Terpakai', 'success'],
                    'available' => ['Masih tersedia', 'warning'],
                    'damaged', 'warranty_claim' => ['Rusak', 'danger'],
                    default => ['Periksa stok', 'warning'],
                };
            @endphp
            <li class="flex flex-wrap items-center justify-between gap-2 py-3">
                <div class="min-w-0">
                    <div class="text-gray-500 dark:text-gray-400">{{ DeviceTypeCatalog::slotLabel($slot) }}</div>
                    <div class="font-medium">{{ $component?->name ?? 'SN tidak ditemukan di stok' }}</div>
                    <div class="break-all font-mono">{{ $sn }}</div>
                </div>
                <x-filament::badge :color="$color">{{ $status }}</x-filament::badge>
            </li>
        @empty
            <li>Belum ada nomor seri komponen yang tercatat.</li>
        @endforelse
    </ul>
</div>
