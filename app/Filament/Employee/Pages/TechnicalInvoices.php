<?php

namespace App\Filament\Employee\Pages;

use App\Filament\Support\TechnicalInvoiceTable;
use App\Models\Invoice;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class TechnicalInvoices extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $view = 'filament.employee.pages.technical-invoices';

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Operasional';

    protected static ?string $title = 'Invoice';

    public static function canAccess(): bool
    {
        return auth()->user()?->employee?->isTechnical() ?? false;
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function table(Table $table): Table
    {
        return TechnicalInvoiceTable::configure($table, Invoice::query());
    }
}
