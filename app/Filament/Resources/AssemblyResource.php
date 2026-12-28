<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AssemblyResource\Pages;
use App\Filament\Resources\AssemblyResource\RelationManagers;
use App\Models\Assembly;
use App\Models\Invoice;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class AssemblyResource extends Resource
{
    protected static ?string $model = Assembly::class;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static ?string $navigationGroup = 'Operational';
    protected static ?string $modelLabel = 'Perakitan';
    protected static ?string $pluralModelLabel = 'Perakitan';
    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form
        ->schema([
            Forms\Components\Card::make()->schema([
                Forms\Components\Select::make('invoice_id')
                    ->relationship(
                        name: 'invoice',
                        titleAttribute: 'invoice_number',
                        modifyQueryUsing: fn (Builder $query, $livewire) => $query
                            ->withAssemblySlots($livewire instanceof EditRecord ? $livewire->record?->invoice_id : null)
                            ->orderByDesc('invoice_date')->orderBy('invoice_number')
                    )
                    ->label('Pilih Invoice (Paid / Delivered)')
                    ->default(function () {
                        $id = request()->query('invoice_id');

                        return is_string($id) && Str::isUuid($id) && Invoice::withAssemblySlots()->whereKey($id)->exists()
                            ? $id : null;
                    })
                    ->preload()
                    ->searchable(['invoice_number'])
                    ->optionsLimit(25)
                    ->required()
                    ->helperText('Cari nomor invoice. Invoice yang sudah selesai dirakit tidak ditampilkan, kecuali invoice rakitan ini.'),
                
                Forms\Components\Select::make('product_type')
                    ->label('Produk Yang Dirakit')
                    ->options(fn () => \App\Services\DeviceTypeCatalog::productTypeOptions())
                    ->live()
                    ->afterStateUpdated(fn (Forms\Set $set) => $set('sn_details', \App\Services\DeviceTypeCatalog::emptyAssemblySnDetails()))
                    ->required()
                    ->helperText('Daftar dari menu Tipe Perangkat'),
                
                Forms\Components\DatePicker::make('assembly_date')
                    ->label('Tanggal Assembly')
                    ->default(now())
                    ->required(),
                
                Forms\Components\TextInput::make('serial_number')
                    ->label('Serial Number Perangkat')
                    ->placeholder('Kosongkan untuk auto-generate (DGYYYYMM001)')
                    ->helperText('Admin bisa override SN. Nomor urut bulan tetap increment dari 001 berdasarkan SN yang sudah ada di bulan tersebut.')
                    ->nullable()
                    ->regex('/^DG\d{4}(0[1-9]|1[0-2])\d{3}$/')
                    ->unique(
                        table: Assembly::class,
                        column: 'serial_number',
                        ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule, $livewire) => $livewire instanceof EditRecord
                            ? $rule->ignore($livewire->record)
                            : $rule
                    ),

                Forms\Components\Section::make('Pilih Serial Number Komponen')
                    ->description('Slot mengikuti BOM tipe perangkat yang didefinisikan admin. Pilih produk dulu.')
                    ->schema(\App\Services\DeviceTypeCatalog::assemblySnDetailFields())
                    ->visible(fn (Forms\Get $get) => filled($get('product_type')))
            ])
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Informasi Assembly')
                    ->schema([
                        Infolists\Components\TextEntry::make('serial_number')
                            ->label('Serial Number')
                            ->size('lg')
                            ->weight('bold')
                            ->copyable()
                            ->copyMessage('Serial Number disalin!'),
                        Infolists\Components\TextEntry::make('invoice.invoice_number')
                            ->label('Invoice')
                            ->badge()
                            ->color('info'),
                        Infolists\Components\TextEntry::make('product_type')
                            ->label('Produk')
                            ->formatStateUsing(fn ($state) => \App\Services\DeviceTypeCatalog::deviceTypeOptions(false)[$state] ?? $state)
                            ->badge()
                            ->color('success'),
                        Infolists\Components\TextEntry::make('assembly_date')
                            ->label('Tanggal Assembly')
                            ->date('d/m/Y'),
                        Infolists\Components\TextEntry::make('created_at')
                            ->label('Dibuat')
                            ->dateTime('d/m/Y H:i'),
                    ])->columns(2),
                Infolists\Components\Section::make('Serial Number Komponen')
                    ->description('Detail Serial Number komponen yang digunakan dalam assembly ini')
                    ->schema([
                        Infolists\Components\TextEntry::make('sn_details.chassis')
                            ->label(fn (Assembly $record) => 'SN ' . match($record->product_type) {
                                'Macan' => 'Chassis Macan',
                                'Maleo' => 'Chassis Maleo',
                                'Komodo' => 'Chassis Komodo',
                                default => 'Chassis',
                            })
                            ->badge()
                            ->color('info')
                            ->copyable()
                            ->copyMessage('SN Chassis disalin!'),
                        Infolists\Components\TextEntry::make('sn_details.processor')
                            ->label(fn (Assembly $record) => 'SN ' . match($record->product_type) {
                                'Macan' => 'Processor i7 11700K',
                                'Maleo' => 'Processor i7 8700K',
                                'Komodo' => 'Processor i7 14700K',
                                default => 'Processor',
                            })
                            ->badge()
                            ->color('primary')
                            ->copyable()
                            ->copyMessage('SN Processor disalin!'),
                        Infolists\Components\TextEntry::make('sn_details.ram_1')
                            ->label(fn (Assembly $record) => 'SN ' . ($record->product_type === 'Komodo' ? 'RAM DDR5' : 'RAM DDR4') . ' (Slot 1)')
                            ->badge()
                            ->color('warning')
                            ->copyable()
                            ->copyMessage('SN RAM 1 disalin!'),
                        Infolists\Components\TextEntry::make('sn_details.ram_2')
                            ->label(fn (Assembly $record) => 'SN ' . ($record->product_type === 'Komodo' ? 'RAM DDR5' : 'RAM DDR4') . ' (Slot 2)')
                            ->badge()
                            ->color('warning')
                            ->copyable()
                            ->copyMessage('SN RAM 2 disalin!'),
                        Infolists\Components\TextEntry::make('sn_details.ssd')
                            ->label('SN SSD')
                            ->badge()
                            ->color('success')
                            ->copyable()
                            ->copyMessage('SN SSD disalin!'),
                    ])->columns(2),
                Infolists\Components\Section::make('Informasi Invoice')
                    ->schema([
                        Infolists\Components\TextEntry::make('invoice.client_name')
                            ->label('Client'),
                        Infolists\Components\TextEntry::make('invoice.invoice_date')
                            ->label('Tanggal Invoice')
                            ->date('d/m/Y'),
                        Infolists\Components\TextEntry::make('invoice.total_amount')
                            ->label('Total Invoice')
                            ->money('IDR'),
                        Infolists\Components\TextEntry::make('invoice.status')
                            ->label('Status Invoice')
                            ->badge()
                            ->formatStateUsing(fn ($state) => match($state) {
                                'proforma' => 'Proforma',
                                'paid' => 'Paid',
                                'delivered' => 'Delivered',
                                'cancelled' => 'Cancelled',
                                default => $state,
                            })
                            ->color(fn ($state) => match($state) {
                                'paid' => 'success',
                                'proforma' => 'warning',
                                'delivered' => 'info',
                                'cancelled' => 'danger',
                                default => 'gray',
                            }),
                    ])->columns(2)
                    ->visible(fn (Assembly $record) => $record->invoice !== null),
                Infolists\Components\Section::make('Riwayat penggantian komponen')
                    ->schema([
                        Infolists\Components\ViewEntry::make('replacement_history')
                            ->label('')
                            ->view('filament.infolists.components.warranty-logs')
                            ->viewData(fn (Assembly $record) => [
                                'logs' => collect(),
                                'replacements' => \App\Services\WarrantyCoverage::replacements($record->serial_number),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('serial_number')
                    ->label('Serial Number')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('invoice.invoice_number')
                    ->label('Invoice')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('product_type')
                    ->label('Produk')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('assembly_date')
                    ->label('Tanggal Assembly')
                    ->date()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Dibuat')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('product_type')
                    ->options(fn () => \App\Services\DeviceTypeCatalog::deviceTypeOptions(false)),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
            ])
            ->defaultSort('created_at', 'desc')
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAssemblies::route('/'),
            'create' => Pages\CreateAssembly::route('/create'),
            'edit' => Pages\EditAssembly::route('/{record}/edit'),
        ];
    }
}
