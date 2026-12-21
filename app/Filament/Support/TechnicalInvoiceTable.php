<?php

namespace App\Filament\Support;

use App\Models\Invoice;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class TechnicalInvoiceTable
{
    public static function configure(Table $table, Builder $query): Table
    {
        return $table
            ->query($query->select(['id', 'invoice_number', 'client_name', 'items']))
            ->columns([
                TextColumn::make('invoice_number')
                    ->label('Nomor invoice')
                    ->weight('bold')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('client_name')
                    ->label('Pelanggan')
                    ->wrap()
                    ->searchable()
                    ->sortable(),
                // The stored items also contain prices. Only render the allowed fields.
                TextColumn::make('products')
                    ->label('Barang')
                    ->state(fn (Invoice $record): array => collect($record->items)
                        ->map(fn (array $item): string => ($item['quantity'] ?? 1).' × '.($item['name'] ?? 'Tanpa nama'))
                        ->values()->all())
                    ->listWithLineBreaks()
                    ->wrap()
                    ->placeholder('Belum ada barang'),
            ])
            ->searchPlaceholder('Nomor invoice atau pelanggan')
            ->defaultSort('invoice_date', 'desc');
    }
}
