<?php

namespace App\Filament\Employee\Pages;

use App\Models\Assembly;
use App\Models\Component;
use App\Services\AssemblyInvoiceValidator;
use App\Services\DeviceTypeCatalog;
use App\Support\AssemblySerialNumberGenerator;
use Filament\Forms;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MyAssembly extends Page implements Tables\Contracts\HasTable
{
    use Tables\Concerns\InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static string $view = 'filament.employee.pages.my-assembly';
    protected static ?string $navigationGroup = 'Operasional';
    protected static ?string $navigationLabel = 'Perakitan';
    protected static ?string $title = 'Daftar Perakitan';

    public function table(Table $table): Table
    {
        return $table
            ->query(Assembly::with('invoice:id,invoice_number'))
            ->defaultSort('assembly_date', 'desc')
            ->searchPlaceholder('SN perangkat, SN komponen, invoice atau produk')
            ->recordAction('view')
            ->columns([
                Tables\Columns\TextColumn::make('serial_number')
                    ->label('SN perangkat')
                    ->searchable(['serial_number', 'sn_details'])
                    ->sortable(),
                Tables\Columns\TextColumn::make('invoice.invoice_number')
                    ->label('Invoice')
                    ->searchable(),
                Tables\Columns\TextColumn::make('product_type')
                    ->label('Produk')
                    ->searchable(),
                Tables\Columns\TextColumn::make('assembly_date')
                    ->label('Tanggal perakitan')
                    ->date('d M Y')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('product_type')
                    ->options(fn () => DeviceTypeCatalog::deviceTypeOptions(false)),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->form([
                        Forms\Components\Select::make('invoice_id')
                            ->relationship(
                                name: 'invoice',
                                titleAttribute: 'invoice_number',
                                modifyQueryUsing: fn (Builder $query) => $query
                                    ->withAssemblySlots()
                                    ->orderByDesc('invoice_date')->orderBy('invoice_number')
                            )
                            ->label('Pilih Invoice (Paid / Delivered)')
                            ->preload()
                            ->searchable(['invoice_number'])
                            ->optionsLimit(25)
                            ->required()
                            ->helperText('Cari nomor invoice. Hanya invoice dengan sisa unit yang ditampilkan.'),
                        
                        Forms\Components\Select::make('product_type')
                            ->label('Produk Yang Dirakit')
                            ->options(fn () => DeviceTypeCatalog::productTypeOptions())
                            ->live()
                            ->afterStateUpdated(fn (Forms\Set $set) => $set('sn_details', DeviceTypeCatalog::emptyAssemblySnDetails()))
                            ->required()
                            ->helperText('Daftar dari tipe perangkat yang didefinisikan admin'),
                        
                        Forms\Components\DatePicker::make('assembly_date')
                            ->label('Tanggal Assembly')
                            ->default(now())
                            ->required(),

                        Forms\Components\Section::make('Pilih Serial Number Komponen')
                            ->description('Slot mengikuti BOM tipe perangkat yang didefinisikan admin. Pilih produk dulu.')
                            ->schema(DeviceTypeCatalog::assemblySnDetailFields())
                            ->visible(fn (Forms\Get $get) => filled($get('product_type')))
                    ])
                    ->mutateFormDataUsing(function (array $data): array {
                        AssemblyInvoiceValidator::ensureCanCreateAssembly($data['invoice_id']);

                        $data['serial_number'] = AssemblySerialNumberGenerator::nextForDate(
                            $data['assembly_date'] ?? now()
                        );

                        if (isset($data['sn_details']) && is_array($data['sn_details'])) {
                            $data['sn_details'] = array_filter(
                                $data['sn_details'],
                                fn ($sn) => filled($sn)
                            );
                        }

                        return $data;
                    })
                    ->after(function (Assembly $record) {
                        $serialNumbers = array_values(array_filter($record->sn_details ?? []));
                        if ($serialNumbers !== []) {
                            Component::whereIn('sn', $serialNumbers)->update(['status' => 'used']);
                        }
                    }),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->label('Cek komponen')
                    ->modalHeading(fn (Assembly $record) => 'Perakitan · '.$record->serial_number)
                    ->modalWidth('2xl')
                    ->modalContent(function (Assembly $record) {
                        $serials = array_filter($record->sn_details ?? [], fn ($sn) => filled($sn));

                        return view('filament.employee.components.assembly-details', [
                            'assembly' => $record,
                            'serials' => $serials,
                            'components' => Component::whereIn('sn', array_values($serials))
                                ->get(['sn', 'name', 'status'])->keyBy('sn'),
                        ]);
                    }),
            ]);
    }
}

