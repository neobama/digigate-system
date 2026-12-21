<?php

namespace App\Filament\Employee\Widgets;

use App\Filament\Support\TechnicalInvoiceTable;
use App\Models\Invoice;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class UnassembledInvoicesWidget extends BaseWidget
{
    protected int | string | array $columnSpan = 'full';
    
    protected static ?int $sort = 2;

    public function table(Table $table): Table
    {
        $employee = auth()->user()?->employee;
        $query = Invoice::withAssemblySlots();
        $table
            ->heading('Siap dirakit')
            ->description('Invoice yang masih memiliki unit untuk dirakit.')
            ->queryStringIdentifier('assemblyQueue')
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10);

        if ($employee?->isTechnical()) {
            return TechnicalInvoiceTable::configure($table, $query);
        }

        $finance = $employee?->isFinance() ?? false;
        if (! $finance) {
            $query->select(['id', 'invoice_number', 'items']);
        }

        return $table
            ->query($query->withCount('assemblies'))
            ->columns([
                Tables\Columns\TextColumn::make('invoice_number')
                    ->label('Nomor Invoice')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('client_name')
                    ->visible($finance)
                    ->label('Client')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('po_number')
                    ->visible($finance)
                    ->label('PO Number')
                    ->searchable()
                    ->default('-'),
                Tables\Columns\TextColumn::make('invoice_date')
                    ->visible($finance)
                    ->label('Tanggal Invoice')
                    ->date('d/m/Y')
                    ->sortable(),
                Tables\Columns\TextColumn::make('total_amount')
                    ->visible($finance)
                    ->label('Total')
                    ->money('IDR')
                    ->sortable(),
                Tables\Columns\TextColumn::make('assembly_progress')
                    ->label('Progress Assembly')
                    ->state(fn (Invoice $record) => $record->assemblyCount().' / '.$record->expectedAssemblyCount())
                    ->badge()
                    ->color('warning'),
                Tables\Columns\BadgeColumn::make('status')
                    ->visible($finance)
                    ->label('Status')
                    ->colors([
                        'success' => 'paid',
                    ]),
            ])
            ->defaultSort('invoice_date', 'desc');
    }
}

