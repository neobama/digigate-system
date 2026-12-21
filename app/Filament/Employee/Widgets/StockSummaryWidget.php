<?php

namespace App\Filament\Employee\Widgets;

use App\Filament\Widgets\StockSummaryWidget as BaseStockSummaryWidget;
use Filament\Tables\Table;

class StockSummaryWidget extends BaseStockSummaryWidget
{
    protected static ?int $sort = 1;

    public function table(Table $table): Table
    {
        return parent::table($table)->description('Breakdown stock per komponen yang tersedia');
    }
}

