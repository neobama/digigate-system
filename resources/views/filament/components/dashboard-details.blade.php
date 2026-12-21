<section class="dg-details" aria-label="Panel tambahan">
    <div class="dg-switches">
        @foreach ($details as $key => [$label, $icon, $widget])
            <button type="button" wire:click="$set('detail', '{{ $detail === $key ? '' : $key }}')"
                aria-controls="dg-detail" aria-expanded="{{ $detail === $key ? 'true' : 'false' }}">
                <x-filament::icon :icon="'heroicon-o-'.$icon" />
                {{ $label }}
                <x-filament::icon icon="heroicon-m-chevron-down" />
            </button>
        @endforeach
    </div>
    <div id="dg-detail">
        @if (isset($details[$detail]))
            <div wire:key="detail-{{ $detail }}" class="dg-detail-{{ $detail }}">
                <x-filament-widgets::widgets :columns="1" :widgets="[$details[$detail][2]]" />
            </div>
        @endif
    </div>
</section>
