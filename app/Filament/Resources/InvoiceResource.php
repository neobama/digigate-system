<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InvoiceResource\Pages;
use App\Filament\Resources\InvoiceResource\RelationManagers;
use App\Models\Invoice;
use App\Services\ActivityLogService;
use App\Services\DeviceTypeCatalog;
use App\Services\InvoicePaymentService;
use App\Services\InvoiceProgress;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InvoiceResource extends Resource
{
    private const STATUS_LABELS = [
        'proforma' => 'Proforma',
        'partially_paid' => 'Dibayar sebagian',
        'paid' => 'Lunas',
        'delivered' => 'Terkirim',
        'cancelled' => 'Dibatalkan',
    ];

    protected static ?string $model = Invoice::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';
    protected static ?string $navigationGroup = 'Operational';
    protected static ?string $modelLabel = 'Invoice';
    protected static ?string $pluralModelLabel = 'Invoice';
    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Card::make()->schema([
                    Forms\Components\TextInput::make('invoice_number')
                        ->label('Nomor Invoice')
                        ->default('INV-' . date('Ymd') . '-' . rand(100, 999))
                        ->required()
                        ->readonly(),
                    Forms\Components\TextInput::make('client_name')
                        ->label('Nama klien')
                        ->required(),
                    Forms\Components\TextInput::make('po_number')
                        ->label('Nomor PO (opsional)'),
                    Forms\Components\DatePicker::make('invoice_date')
                        ->label('Tanggal Invoice')
                        ->default(now())
                        ->required(),
                    Forms\Components\Repeater::make('items')
                        ->label('Daftar Perangkat')
                        ->schema([
                            Forms\Components\TextInput::make('name')
                                ->label('Nama Perangkat')
                                ->required(),
                            Forms\Components\Select::make('device_type_code')
                                ->label('Tipe perangkat untuk cek stok')
                                ->options(fn () => DeviceTypeCatalog::productTypeOptions())
                                ->searchable()
                                ->placeholder('Cocokkan dari nama perangkat')
                                ->helperText('Pilih jika nama barang berbeda dari kode atau nama di katalog.')
                                ->dehydrated(fn ($state) => filled($state)),
                            Forms\Components\TextInput::make('quantity')
                                ->label('Jumlah')
                                ->numeric()
                                ->default(1)
                                ->minValue(1)
                                ->required(),
                            Forms\Components\TextInput::make('price')
                                ->label('Harga')
                                ->numeric()
                                ->prefix('Rp')
                                ->required(),
                        ])
                        ->collapsible()
                        ->grid(2),
                    Forms\Components\TextInput::make('discount')
                        ->label('Diskon (opsional)')
                        ->numeric()
                        ->prefix('Rp')
                        ->default(0)
                        ->nullable(),
                    Forms\Components\TextInput::make('shipping_cost')
                        ->label('Ongkir (opsional)')
                        ->numeric()
                        ->prefix('Rp')
                        ->nullable(),
                    Forms\Components\Select::make('status')
                        ->options(self::STATUS_LABELS)
                        ->default('proforma')
                        ->required()
                        ->disabled()
                        ->dehydrated(false)
                        ->helperText('Gunakan Catat pembayaran atau Tandai lunas. Setelah lunas, buat surat jalan sebelum menandai invoice terkirim.'),
                    Forms\Components\Placeholder::make('payment_summary')
                        ->label('Ringkasan Pembayaran')
                        ->content(function (?Invoice $record) {
                            if (! $record) {
                                return 'Belum ada pembayaran.';
                            }

                            return sprintf(
                                'Dibayar: Rp %s | Sisa: Rp %s',
                                number_format((float) $record->amount_paid, 0, ',', '.'),
                                number_format($record->remainingAmount(), 0, ',', '.')
                            );
                        })
                        ->visible(fn (?Invoice $record) => $record !== null),
                ])->columns(2)
            ]);
    }
    
    public static function table(Table $table): Table
    {
        $showAssembly = static::class === self::class;

        if ($showAssembly) {
            $table->recordUrl(null)->recordAction('orderProgress');
        }

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('billingDocuments:id,related_invoice_id,name,file_name,category')
                ->when($showAssembly, fn (Builder $query) => $query->withCount('assemblies')))
            ->columns([
                Tables\Columns\TextColumn::make('invoice_number')
                    ->label('Nomor invoice')
                    ->searchable()
                    ->color($showAssembly ? 'primary' : null)
                    ->description(fn (Invoice $record) => $showAssembly ? InvoiceProgress::stage($record) : null),
                Tables\Columns\TextColumn::make('client_name')->label('Klien')->searchable(),
                Tables\Columns\TextColumn::make('total_amount')->label('Total')->money('IDR'),
                Tables\Columns\TextColumn::make('amount_paid')->label('Dibayar')->money('IDR'),
                Tables\Columns\TextColumn::make('remaining')
                    ->label('Sisa')
                    ->state(fn (Invoice $record) => $record->remainingAmount())
                    ->money('IDR'),
                Tables\Columns\BadgeColumn::make('status')
                    ->formatStateUsing(fn (?string $state) => self::STATUS_LABELS[$state] ?? $state)
                    ->colors([
                        'warning' => 'proforma',
                        'primary' => 'partially_paid',
                        'success' => 'paid',
                        'info' => 'delivered',
                        'danger' => 'cancelled',
                    ]),
                Tables\Columns\TextColumn::make('assembly_progress')
                    ->visible($showAssembly)
                    ->label('Perakitan')
                    ->placeholder('—')
                    ->badge()
                    ->state(fn (Invoice $record) => match (true) {
                        ! in_array($record->status, Invoice::ASSEMBLY_STATUSES, true) => null,
                        $record->assembly_completed_manually => 'Sudah',
                        $record->assemblyCount() === 0 => 'Belum',
                        $record->canCreateMoreAssemblies() => 'Sebagian',
                        default => 'Lengkap',
                    })
                    ->formatStateUsing(fn (string $state, Invoice $record) => $record->assembly_completed_manually
                        ? $state
                        : "{$state} · {$record->assemblyCount()}/{$record->expectedAssemblyCount()}")
                    ->color(fn (string $state) => match ($state) {
                        'Lengkap', 'Sudah' => 'success',
                        'Sebagian' => 'info',
                        default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('invoice_date')->label('Tanggal')->date('d M Y'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(self::STATUS_LABELS),
                Tables\Filters\Filter::make('awaiting_dispatch')
                    ->visible($showAssembly)
                    ->label('Pesanan belum terkirim')
                    ->query(fn (Builder $query) => $query->awaitingDispatch()),
                Tables\Filters\Filter::make('awaiting_receipt')
                    ->visible($showAssembly)
                    ->label('Terkirim, belum dikonfirmasi diterima')
                    ->query(fn (Builder $query) => $query->awaitingReceipt()),
                Tables\Filters\Filter::make('unpaid')
                    ->label('Belum lunas')
                    ->query(fn (Builder $query) => $query->awaitingPayment()),
                Tables\Filters\Filter::make('ready_for_assembly')
                    ->label('Siap dirakit')
                    ->query(fn (Builder $query) => $query->withAssemblySlots()),
                Tables\Filters\TernaryFilter::make('has_assembly')
                    ->visible($showAssembly)
                    ->label('Perakitan (lunas atau terkirim)')
                    ->placeholder('Semua invoice')
                    ->trueLabel('Sudah ada perakitan')
                    ->falseLabel('Belum ada perakitan')
                    ->queries(
                        true: fn (Builder $query) => $query->whereIn('status', Invoice::ASSEMBLY_STATUSES)
                            ->where(fn (Builder $progress) => $progress->where('assembly_completed_manually', true)->orHas('assemblies')),
                        false: fn (Builder $query) => $query->whereIn('status', Invoice::ASSEMBLY_STATUSES)
                            ->where('assembly_completed_manually', false)->doesntHave('assemblies'),
                    ),
                Tables\Filters\Filter::make('invoice_date')
                    ->form([
                        Forms\Components\Select::make('month')
                            ->label('Bulan')
                            ->placeholder('Semua Bulan')
                            ->options(function () {
                                $months = [];
                                for ($i = 1; $i <= 12; $i++) {
                                    $months[$i] = now()->startOfYear()->month($i)->locale('id')->translatedFormat('F');
                                }
                                return $months;
                            }),
                        Forms\Components\Select::make('year')
                            ->label('Tahun')
                            ->placeholder('Semua Tahun')
                            ->options(function () {
                                $years = [];
                                $currentYear = now()->year;
                                for ($i = $currentYear - 5; $i <= $currentYear + 1; $i++) {
                                    $years[$i] = $i;
                                }
                                return $years;
                            }),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['month'] && $data['year'],
                                fn (Builder $query, $date): Builder => $query->whereMonth('invoice_date', $data['month'])
                                    ->whereYear('invoice_date', $data['year']),
                            );
                    }),
            ])
            ->defaultSort('invoice_date', 'desc')
            ->actions(Tables\Actions\ActionGroup::make([
                ...($showAssembly ? [self::progressAction(), self::confirmReceiptAction()] : []),
                Tables\Actions\EditAction::make(),
                ...($showAssembly ? [self::assemblyOverrideAction(true), self::assemblyOverrideAction(false)] : []),
                Tables\Actions\Action::make('recordPayment')
                    ->label('Catat pembayaran')
                    ->icon('heroicon-o-banknotes')
                    ->color('primary')
                    ->visible(fn (Invoice $record) => in_array($record->status, ['proforma', 'partially_paid', 'paid'], true)
                        && $record->remainingAmount() > 0.009)
                    ->form([
                        Forms\Components\Hidden::make('payment_id')
                            ->default(fn () => (string) Str::uuid())->required()->uuid(),
                        Forms\Components\Placeholder::make('remaining_info')
                            ->label('Sisa tagihan')
                            ->content(fn (Invoice $record) => 'Rp '.number_format($record->remainingAmount(), 0, ',', '.')),
                        Forms\Components\TextInput::make('amount')
                            ->label('Nominal dibayar')
                            ->numeric()
                            ->prefix('Rp')
                            ->required()
                            ->minValue(0.01)
                            ->default(fn (Invoice $record) => $record->remainingAmount()),
                        Forms\Components\DatePicker::make('paid_at')
                            ->label('Tanggal bayar')
                            ->default(now())
                            ->required(),
                        Forms\Components\Select::make('method')
                            ->label('Metode')
                            ->options([
                                'transfer' => 'Transfer',
                                'cash' => 'Tunai',
                                'giro' => 'Giro/Cek',
                                'other' => 'Lainnya',
                            ]),
                        Forms\Components\TextInput::make('reference')
                            ->label('No. Referensi'),
                        Forms\Components\Textarea::make('notes')
                            ->label('Catatan')
                            ->rows(2),
                    ])
                    ->action(function (array $data, Invoice $record) {
                        try {
                            app(InvoicePaymentService::class)->recordPayment($record, $data);
                            Notification::make()->success()->title('Pembayaran tercatat')->send();
                        } catch (\InvalidArgumentException $e) {
                            throw ValidationException::withMessages(['mountedTableActionsData.0.amount' => $e->getMessage()]);
                        }
                    })
                    ->refreshAfter(),
                Tables\Actions\Action::make('markAsPaid')
                    ->label('Tandai lunas')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (Invoice $record) => in_array($record->status, ['proforma', 'partially_paid'], true)
                        && $record->remainingAmount() > 0.009)
                    ->requiresConfirmation()
                    ->modalHeading('Tandai lunas')
                    ->modalDescription(fn (Invoice $record) => 'Catat pelunasan sisa Rp '.number_format($record->remainingAmount(), 0, ',', '.').'?')
                    ->action(function (Invoice $record) {
                        try {
                            $payment = app(InvoicePaymentService::class)->markFullyPaid($record);
                            Notification::make()->success()
                                ->title($payment ? 'Invoice lunas' : 'Tidak ada sisa tagihan. Pembayaran tidak ditambahkan.')
                                ->send();
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();
                        }
                    })
                    ->refreshAfter(),
                Tables\Actions\Action::make('markAsDelivered')
                    ->label('Tandai terkirim')
                    ->icon('heroicon-o-truck')
                    ->color('info')
                    ->visible(fn (Invoice $record) => $record->status === 'paid' && $record->billingDocument('surat_jalan') !== null)
                    ->requiresConfirmation()
                    ->modalHeading('Tandai terkirim')
                    ->modalDescription('Surat jalan sudah tersedia. Pastikan barang sudah dikirim sebelum mengubah status invoice.')
                    ->action(function (Invoice $record) {
                        DB::transaction(function () use ($record) {
                            $invoice = Invoice::lockForUpdate()->findOrFail($record->id);
                            if ($invoice->status !== 'paid' || ! $invoice->isFullyPaid() || ! $invoice->billingDocument('surat_jalan')) {
                                Notification::make()->danger()->title('Periksa kembali status pembayaran dan surat jalan.')->send();

                                return;
                            }
                            $invoice->update(['status' => 'delivered']);
                        });
                    })
                    ->refreshAfter(),
                Tables\Actions\Action::make('generateProformaPdf')
                    ->label('Buat proforma')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('warning')
                    ->url(fn (Invoice $record) => route('invoices.proforma.pdf', $record))
                    ->openUrlInNewTab()
                    ->visible(fn (Invoice $record) => in_array($record->status, ['proforma', 'partially_paid'], true)
                        && ! $record->billingDocument('proforma')),
                Tables\Actions\Action::make('viewProformaDocument')
                    ->label('Lihat proforma')
                    ->icon('heroicon-o-eye')
                    ->color('info')
                    ->modalHeading(fn (Invoice $record) => 'Proforma Invoice #' . $record->invoice_number)
                    ->modalContent(fn (Invoice $record) => self::previewDocument($record, 'proforma'))
                    ->modalWidth('7xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->visible(fn (Invoice $record) => in_array($record->status, ['proforma', 'partially_paid'], true)
                        && $record->billingDocument('proforma') !== null),
                Tables\Actions\Action::make('generateInvoicePdf')
                    ->label('Buat PDF invoice')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('success')
                    ->url(fn (Invoice $record) => route('invoices.paid.pdf', $record))
                    ->openUrlInNewTab()
                    ->visible(fn (Invoice $record) => in_array($record->status, ['paid', 'delivered'], true)
                        && ! $record->billingDocument('invoice')),
                Tables\Actions\Action::make('viewInvoiceDocument')
                    ->label('Lihat invoice')
                    ->icon('heroicon-o-eye')
                    ->color('info')
                    ->modalHeading(fn (Invoice $record) => 'Invoice #' . $record->invoice_number)
                    ->modalContent(fn (Invoice $record) => self::previewDocument($record, 'invoice'))
                    ->modalWidth('7xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->visible(fn (Invoice $record) => in_array($record->status, ['paid', 'delivered'], true)
                        && $record->billingDocument('invoice') !== null),
                Tables\Actions\Action::make('generateSuratJalan')
                    ->label('Buat surat jalan')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('warning')
                    ->url(fn (Invoice $record) => route('invoices.surat-jalan.pdf', $record))
                    ->openUrlInNewTab()
                    ->visible(fn (Invoice $record) => in_array($record->status, ['paid', 'delivered'], true)
                        && (! $showAssembly || $record->assemblyCount() > 0 || $record->assembly_completed_manually)
                        && ! $record->billingDocument('surat_jalan')),
                Tables\Actions\Action::make('viewSuratJalan')
                    ->label('Lihat surat jalan')
                    ->icon('heroicon-o-eye')
                    ->color('info')
                    ->modalHeading(fn (Invoice $record) => 'Surat Jalan - Invoice #' . $record->invoice_number)
                    ->modalContent(fn (Invoice $record) => self::previewDocument($record, 'surat_jalan'))
                    ->modalWidth('7xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->visible(fn (Invoice $record) => in_array($record->status, ['paid', 'delivered'], true)
                        && $record->billingDocument('surat_jalan') !== null),
                Tables\Actions\Action::make('uploadDocument')
                    ->label('Unggah dokumen')
                    ->icon('heroicon-o-paper-clip')
                    ->color('info')
                    ->form([
                        Forms\Components\TextInput::make('name')
                            ->label('Nama Dokumen')
                            ->required()
                            ->default(fn (Invoice $record) => 'Invoice ' . $record->invoice_number),
                        Forms\Components\Textarea::make('description')
                            ->label('Deskripsi')
                            ->rows(2),
                        Forms\Components\Select::make('category')
                            ->label('Kategori')
                            ->options(fn (Invoice $record) => [
                                'invoice' => 'Invoice',
                                ...($showAssembly && in_array($record->status, Invoice::ASSEMBLY_STATUSES, true)
                                    && ! $record->billingDocument('surat_jalan') ? ['surat_jalan' => 'Surat jalan'] : []),
                                'contract' => 'Kontrak',
                                'certificate' => 'Sertifikat',
                                'other' => 'Lainnya',
                            ])
                            ->default('invoice'),
                        Forms\Components\FileUpload::make('file_path')
                            ->label('File')
                            ->directory('documents')
                            ->disk(config('filesystems.default') === 's3' ? 's3_public' : 'public')
                            ->visibility('public')
                            ->acceptedFileTypes([
                                'application/pdf',
                                'application/msword',
                                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                                'image/*',
                            ])
                            ->maxSize(10240)
                            ->required(),
                    ])
                    ->action(function (array $data, Invoice $record) {
                        $filePath = $data['file_path'];
                        $disk = config('filesystems.default') === 's3' ? 's3_public' : 'public';
                        
                        // Get file info
                        $fileSize = 0;
                        $mimeType = 'application/octet-stream';
                        try {
                            if (\Illuminate\Support\Facades\Storage::disk($disk)->exists($filePath)) {
                                // Get file size
                                $fileSize = \Illuminate\Support\Facades\Storage::disk($disk)->size($filePath);
                                
                                // Get mime type
                                try {
                                    $mimeType = \Illuminate\Support\Facades\Storage::disk($disk)->mimeType($filePath);
                                } catch (\Exception $e) {
                                    // Fallback: determine mime type from extension
                                    $extension = pathinfo($filePath, PATHINFO_EXTENSION);
                                    $mimeType = match(strtolower($extension)) {
                                        'pdf' => 'application/pdf',
                                        'doc' => 'application/msword',
                                        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                                        'xls' => 'application/vnd.ms-excel',
                                        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                        'jpg', 'jpeg' => 'image/jpeg',
                                        'png' => 'image/png',
                                        'gif' => 'image/gif',
                                        'zip' => 'application/zip',
                                        'rar' => 'application/x-rar-compressed',
                                        default => 'application/octet-stream',
                                    };
                                }
                            }
                        } catch (\Exception $e) {
                            // Fallback
                        }
                        
                        \App\Models\Document::create([
                            'name' => $data['name'],
                            'file_path' => $filePath,
                            'file_name' => basename($filePath),
                            'mime_type' => $mimeType,
                            'file_size' => $fileSize,
                            'category' => $data['category'] ?? 'invoice',
                            'description' => $data['description'] ?? null,
                            'related_invoice_id' => $record->id,
                            'uploaded_by' => auth()->id(),
                            'access_level' => 'private',
                        ]);
                        
                        \Filament\Notifications\Notification::make()
                            ->success()
                            ->title('Dokumen berhasil diunggah')
                            ->body('Dokumen telah ditambahkan dan terhubung dengan invoice ini.')
                            ->send();
                    }),
            ])->label('Tindakan')->button()->color('gray')
                ->icon('heroicon-m-chevron-down')->dropdownPlacement('bottom-start'),
                position: Tables\Enums\ActionsPosition::BeforeColumns,
            )
            ->headerActions([
                \pxlrbt\FilamentExcel\Actions\Tables\ExportAction::make()
                    ->label('Ekspor semua')
                    ->exports([
                        \pxlrbt\FilamentExcel\Exports\ExcelExport::make()
                            ->fromTable()
                            ->withFilename(fn () => 'invoices-' . date('Y-m-d-His')),
                    ]),
                \pxlrbt\FilamentExcel\Actions\Tables\ExportAction::make()
                    ->label('Ekspor bulan ini')
                    ->exports([
                        \pxlrbt\FilamentExcel\Exports\ExcelExport::make()
                            ->fromTable()
                            ->modifyQueryUsing(fn ($query) => $query->whereMonth('invoice_date', now()->month)
                                ->whereYear('invoice_date', now()->year))
                            ->withFilename(fn () => 'invoices-' . now()->format('Y-m') . '-' . date('His')),
                    ]),
            ]);
    }

    private static function progressAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('orderProgress')
            ->label('Progres pesanan')
            ->icon('heroicon-o-clipboard-document-list')
            ->modalHeading(fn (Invoice $record) => 'Progres pesanan · '.$record->invoice_number)
            ->modalDescription(fn (Invoice $record) => $record->client_name.' · '.$record->invoice_date?->translatedFormat('d M Y'))
            ->modalContent(fn (Invoice $record) => view('filament.invoices.progress', app(InvoiceProgress::class)->details($record)))
            ->modalWidth('4xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup');
    }

    private static function confirmReceiptAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('confirmReceipt')
            ->label('Konfirmasi penerimaan')
            ->icon('heroicon-o-clipboard-document-check')
            ->visible(fn (Invoice $record) => $record->status === 'delivered' && ! $record->delivery_received_on)
            ->modalHeading(fn (Invoice $record) => 'Konfirmasi penerimaan · '.$record->invoice_number)
            ->modalDescription(fn (Invoice $record) => "Isi setelah {$record->client_name} mengonfirmasi barang sudah diterima.")
            ->modalSubmitActionLabel('Simpan konfirmasi')
            ->form([
                Forms\Components\TextInput::make('delivery_received_by')
                    ->label('Nama penerima')->required()->maxLength(255),
                Forms\Components\DatePicker::make('delivery_received_on')
                    ->label('Tanggal diterima')->required()
                    ->minDate(fn (Invoice $record) => $record->invoice_date)
                    ->maxDate(today()),
            ])
            ->action(function (Invoice $record, array $data) {
                abort_unless(auth()->user()?->canAccessPanel(Filament::getPanel('admin')), 403);

                DB::transaction(function () use ($record, $data) {
                    $invoice = Invoice::awaitingReceipt()->lockForUpdate()->find($record->id);
                    $receivedOn = \Illuminate\Support\Carbon::parse($data['delivery_received_on'])->startOfDay();
                    if (! $invoice || blank(trim($data['delivery_received_by']))
                        || $invoice->invoice_date?->gt($receivedOn) || $receivedOn->isFuture()) {
                        Notification::make()->warning()->title('Periksa kembali status dan tanggal invoice.')->send();

                        return;
                    }

                    $invoice->delivery_received_by = trim($data['delivery_received_by']);
                    $invoice->delivery_received_on = $data['delivery_received_on'];
                    $invoice->saveQuietly();
                    ActivityLogService::logUpdate($invoice, [], $data, 'konfirmasi penerimaan '.$invoice->invoice_number);
                    Notification::make()->success()->title('Penerimaan barang dikonfirmasi')->send();
                });
            });
    }

    private static function assemblyOverrideAction(bool $complete): Tables\Actions\Action
    {
        $label = $complete ? 'Tandai sudah dirakit' : 'Batalkan tanda sudah dirakit';
        $canChange = static fn (Invoice $record): bool => in_array($record->status, Invoice::ASSEMBLY_STATUSES, true)
            && ($complete ? $record->canCreateMoreAssemblies() : $record->assembly_completed_manually);

        return Tables\Actions\Action::make($complete ? 'markAsAssembled' : 'undoAssemblyOverride')
            ->label($label)
            ->icon($complete ? 'heroicon-o-check-badge' : 'heroicon-o-arrow-uturn-left')
            ->color($complete ? 'success' : 'warning')
            ->visible($canChange)
            ->requiresConfirmation()
            ->modalHeading(fn (Invoice $record) => $label.' · '.$record->invoice_number)
            ->modalDescription($complete
                ? 'Invoice keluar dari daftar Siap dirakit tanpa membuat data perakitan, nomor seri, atau mengubah stok.'
                : 'Status akan kembali mengikuti jumlah perangkat yang tercatat di Perakitan.')
            ->modalSubmitActionLabel($label)
            ->action(function (Invoice $record) use ($complete, $canChange) {
                abort_unless(auth()->user()?->canAccessPanel(Filament::getPanel('admin')), 403);

                $changed = DB::transaction(function () use ($record, $complete, $canChange) {
                    $invoice = Invoice::withCount('assemblies')->lockForUpdate()->findOrFail($record->id);
                    if (! $canChange($invoice)) {
                        return false;
                    }

                    // Skip payment and income hooks: this only changes the assembly indicator.
                    $invoice->assembly_completed_manually = $complete;
                    $invoice->saveQuietly();
                    ActivityLogService::logUpdate(
                        $invoice,
                        ['assembly_completed_manually' => ! $complete],
                        ['assembly_completed_manually' => $complete],
                        'status perakitan invoice '.$invoice->invoice_number,
                    );

                    return true;
                });

                if (! $changed) {
                    Notification::make()->warning()->title('Status invoice sudah berubah. Periksa kembali perakitan.')->send();

                    return;
                }

                Notification::make()->success()->title($complete ? 'Invoice ditandai sudah dirakit' : 'Status perakitan dipulihkan')->send();
            });
    }

    private static function previewDocument(Invoice $invoice, string $type): \Illuminate\Contracts\View\View
    {
        $document = $invoice->billingDocument($type)?->fresh();
        if (! $document) {
            return view('filament.invoices.no-document', ['invoice' => $invoice]);
        }

        $disk = config('filesystems.default') === 's3' ? 's3_public' : 'public';

        return view('filament.documents.preview', [
            'document' => $document,
            'fileUrl' => \Illuminate\Support\Facades\Storage::disk($disk)->url($document->file_path),
        ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\PaymentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInvoices::route('/'),
            'create' => Pages\CreateInvoice::route('/create'),
            'edit' => Pages\EditInvoice::route('/{record}/edit'),
        ];
    }
}
