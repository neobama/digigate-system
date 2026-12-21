<?php

namespace App\Filament\Support;

use App\Services\DeviceTypeCatalog;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class ComponentListTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->filters([
                SelectFilter::make('name')
                    ->label('Tipe komponen')
                    ->placeholder('Semua komponen')
                    ->searchable()
                    ->options(fn () => DeviceTypeCatalog::componentNameOptions()),
                SelectFilter::make('status')
                    ->label('Status stok')
                    ->placeholder('Semua status')
                    ->options([
                        'available' => 'Tersedia',
                        'used' => 'Terpakai',
                        'damaged' => 'Rusak',
                        'warranty_claim' => 'Rusak (legacy)',
                    ]),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(['sm' => 2])
            // Apply this before Filament appends the user-selected column sort.
            ->modifyQueryUsing(fn (Builder $query) => $query->availableFirst())
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('purchase_date')->orderByDesc('created_at'));
    }
}
