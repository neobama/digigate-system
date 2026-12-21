<?php

namespace App\Services;

use App\Models\Component;
use App\Models\DeviceType;
use App\Models\DeviceTypeComponent;
use Filament\Forms;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class DeviceTypeCatalog
{
    public const SLOT_OPTIONS = [
        'chassis' => 'Chassis',
        'processor' => 'Processor',
        'ram_1' => 'RAM Slot 1',
        'ram_2' => 'RAM Slot 2',
        'ssd' => 'SSD',
    ];

    private const CACHE_TTL = 600;

    public static function forgetCache(): void
    {
        Cache::forget('device_type_catalog.options.active');
        Cache::forget('device_type_catalog.options.all');
        Cache::forget('device_type_catalog.component_names');
    }

    /**
     * @return array<string, string> code => name
     */
    public static function deviceTypeOptions(bool $activeOnly = true): array
    {
        $key = 'device_type_catalog.options'.($activeOnly ? '.active' : '.all');

        return Cache::remember($key, self::CACHE_TTL, function () use ($activeOnly) {
            $query = DeviceType::query()->ordered();
            if ($activeOnly) {
                $query->active();
            }

            return $query->pluck('name', 'code')->all();
        });
    }

    /**
     * Options for assembly product_type select (with short code key).
     *
     * @return array<string, string>
     */
    public static function productTypeOptions(): array
    {
        return self::deviceTypeOptions(true);
    }

    /**
     * All component names employees/admin may stock — from device type definitions,
     * plus any names already used in inventory (backward compatible).
     *
     * @return array<string, string>
     */
    public static function componentNameOptions(): array
    {
        return Cache::remember('device_type_catalog.component_names', self::CACHE_TTL, function () {
            $fromCatalog = DeviceTypeComponent::query()
                ->whereHas('deviceType', fn ($q) => $q->active())
                ->orderBy('component_name')
                ->pluck('component_name');

            $fromStock = Component::query()
                ->whereNotNull('name')
                ->where('name', '!=', '')
                ->distinct()
                ->orderBy('name')
                ->pluck('name');

            return $fromCatalog
                ->merge($fromStock)
                ->unique()
                ->sort()
                ->mapWithKeys(fn (string $name) => [$name => $name])
                ->all();
        });
    }

    public static function findByCode(string $code): ?DeviceType
    {
        return DeviceType::query()
            ->with('components')
            ->where('code', $code)
            ->first();
    }

    /**
     * @return Collection<int, DeviceTypeComponent>
     */
    public static function slotsForDeviceType(string $code): Collection
    {
        $device = self::findByCode($code);
        if (! $device) {
            return collect();
        }

        return $device->components;
    }

    /**
     * Component name strings allowed for a slot (optionally scoped to device type).
     *
     * @return list<string>
     */
    public static function componentNamesForSlot(string $slotKey, ?string $deviceTypeCode = null): array
    {
        $query = DeviceTypeComponent::query()
            ->where('slot_key', $slotKey)
            ->whereHas('deviceType', fn ($q) => $q->active());

        if ($deviceTypeCode) {
            $query->whereHas('deviceType', fn ($q) => $q->where('code', $deviceTypeCode));
        }

        $names = $query->pluck('component_name')->unique()->values()->all();

        if ($names !== []) {
            return $names;
        }

        // Fallback if catalog empty for this slot
        return match ($slotKey) {
            'chassis' => ['Chassis Macan', 'Chassis Maleo', 'Chassis Komodo'],
            'processor' => ['Processor i7 11700K', 'Processor i7 8700K', 'Processor i7 14700K'],
            'ram_1', 'ram_2' => ['RAM DDR4', 'RAM DDR5'],
            'ssd' => ['SSD'],
            default => [],
        };
    }

    public static function slotLabel(string $slotKey): string
    {
        return self::SLOT_OPTIONS[$slotKey] ?? strtoupper(str_replace('_', ' ', $slotKey));
    }

    /** Keep every Livewire binding present when the searchable selects mount. */
    public static function emptyAssemblySnDetails(): array
    {
        return array_fill_keys(array_keys(self::SLOT_OPTIONS), null);
    }

    /**
     * Stable Filament selects for assembly sn_details.
     *
     * Field names are ALWAYS the same (chassis/processor/ram_1/ram_2/ssd) so Livewire
     * keeps wire:model identity across product_type changes. Labels, options, required,
     * and visibility come from the device-type BOM via Get closures.
     *
     * Dynamic schema(fn) remounts searchable Selects and breaks Choices/Livewire entangle
     * ("field is required" even when the UI shows a value).
     *
     * @return array<int, Forms\Components\Component>
     */
    public static function assemblySnDetailFields(): array
    {
        $fields = [];
        // Keep the BOM lookup local to this form. Serial availability is always read live.
        $devices = [];
        $deviceFor = static function (Forms\Get $get) use (&$devices): ?DeviceType {
            $code = $get('../product_type');
            if (blank($code)) {
                return null;
            }
            if (! array_key_exists($code, $devices)) {
                $devices[$code] = self::findByCode($code);
            }

            return $devices[$code];
        };

        foreach (array_keys(self::SLOT_OPTIONS) as $slotKey) {
            $slotFor = static fn (Forms\Get $get) => $deviceFor($get)?->components->firstWhere('slot_key', $slotKey);
            $serials = static function (Forms\Get $get, string $search = '') use ($deviceFor, $slotKey): array {
                $device = $deviceFor($get);
                if (! $device) {
                    return [];
                }

                $names = $device->is_active
                    ? $device->components->where('slot_key', $slotKey)->pluck('component_name')->all()
                    : self::componentNamesForSlot($slotKey, $device->code);

                return Component::query()
                    ->available()
                    ->whereIn('name', $names)
                    ->when($search !== '', fn ($query) => $query->where('sn', 'like', "%{$search}%"))
                    ->orderBy('sn')
                    ->limit(50)
                    ->pluck('sn', 'sn')
                    ->all();
            };

            $fields[] = Forms\Components\Select::make($slotKey)
                ->label(fn (Forms\Get $get) => 'SN '.($slotFor($get)?->displayLabel() ?? self::slotLabel($slotKey)))
                ->searchable()
                ->options(fn (Forms\Get $get) => $serials($get))
                ->getSearchResultsUsing($serials)
                ->getOptionLabelUsing(fn ($value) => $value)
                ->required(fn (Forms\Get $get) => (bool) $slotFor($get)?->is_required)
                ->nullable(fn (Forms\Get $get) => ! $slotFor($get)?->is_required)
                ->placeholder(fn (Forms\Get $get) => $slotFor($get)?->is_required === false ? 'Opsional' : null)
                ->visible(fn (Forms\Get $get) => $slotFor($get) !== null);
        }

        return [
            Forms\Components\Group::make($fields)
                ->statePath('sn_details')
                ->columns(2),
        ];
    }
}
