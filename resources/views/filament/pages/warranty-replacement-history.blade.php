<x-filament-panels::page>
    <div class="dg-history">
        <label>
            <span>Cari tiket, SN perangkat, SN komponen, atau client</span>
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="Contoh: DG202612001">
        </label>

        @if ($rows->isEmpty())
            <p class="dg-history-empty">Belum ada penggantian komponen yang tercatat.</p>
        @else
            <div class="dg-history-table">
                <table>
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Tiket</th>
                            <th>SN perangkat</th>
                            <th>Client</th>
                            <th>Komponen</th>
                            <th>SN lama</th>
                            <th>SN baru</th>
                            <th>Oleh</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td data-label="Tanggal">{{ $row->created_at->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</td>
                                <td data-label="Tiket">{{ $row->warrantyClaim?->ticket_number ?: '-' }}</td>
                                <td data-label="SN perangkat">{{ $row->warrantyClaim?->assembly_serial_number ?: '-' }}</td>
                                <td data-label="Client">{{ $row->warrantyClaim?->client_name ?: '-' }}</td>
                                <td data-label="Komponen">{{ \App\Services\WarrantyClaimService::COMPONENT_TYPES[$row->component_type] ?? ($row->component_type ?: '-') }}</td>
                                <td data-label="SN lama">{{ $row->old_component_sn ?: '-' }}</td>
                                <td data-label="SN baru">{{ $row->new_component_sn ?: '-' }}</td>
                                <td data-label="Oleh">{{ $row->changedBy?->name ?: 'Sistem' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-filament-panels::page>
