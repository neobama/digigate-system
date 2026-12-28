<?php

namespace App\Filament\Support;

use App\Services\WarrantyCoverage;

trait WarrantyReplacementHistory
{
    public string $search = '';

    public function updatedSearch(): void
    {
        $this->search = trim($this->search);
    }

    /** @return array<string, mixed> */
    protected function replacementHistoryData(): array
    {
        return [
            'rows' => WarrantyCoverage::replacements(search: $this->search),
        ];
    }
}
