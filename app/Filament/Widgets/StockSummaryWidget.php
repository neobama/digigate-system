<?php

namespace App\Filament\Widgets;

use App\Models\Component;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;

class StockSummaryWidget extends BaseWidget
{
    protected int | string | array $columnSpan = 'full';
    
    protected static ?int $sort = 2;

    public function table(Table $table): Table
    {
        return $table
            ->heading('Ringkasan Stock Komponen')
            ->description('Breakdown stock per komponen')
            ->query(
                Component::query()
                    ->selectRaw('MIN(id) as id, name, 
                        SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as available', 
                        ['available'])
                    ->groupBy('name')
            )
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Nama Komponen')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('available')
                    ->label('Tersedia (pcs)')
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy('available', $direction)->orderBy('name'))
                    ->alignCenter()
                    ->color('success')
                    ->formatStateUsing(fn ($state) => $state . ' pcs'),
            ])
            ->defaultSort('name', 'asc')
            ->defaultKeySort(false)
            ->queryStringIdentifier('stock')
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10);
    }
}
