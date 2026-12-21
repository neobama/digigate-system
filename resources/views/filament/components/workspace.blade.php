<div class="dg-workspace" x-data x-init="if (window.matchMedia('(max-width: 1023px)').matches) $store.sidebar.close()">
    <x-filament::icon icon="heroicon-o-squares-2x2" />
    <span>DigiGate</span>
    <span aria-hidden="true">/</span>
    <strong>{{ filament()->getId() === 'admin' ? 'Admin' : (auth()->user()?->employee?->role?->label() ?? 'Karyawan') }}</strong>
</div>
