<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class VerifyRestoredBackup extends Command
{
    protected $signature = 'backup:verify-restore {--disk= : Disk berisi salinan berkas yang dipulihkan}';

    protected $description = 'Uji baca tabel keuangan dan lampiran pada salinan pemulihan terisolasi';

    public function handle(): int
    {
        $name = $this->option('disk');
        if (! app()->environment(['local', 'testing', 'staging']) || ! $name || ! config("filesystems.disks.{$name}")) {
            $this->error('Gunakan lingkungan pemulihan nonproduksi dan tentukan --disk untuk salinan berkas.');

            return self::INVALID;
        }

        $storage = Storage::disk($name);
        foreach (['invoices', 'invoice_payments', 'incomes', 'expenses', 'employees', 'salary_payments',
            'cashbons', 'reimbursements', 'budget_requests', 'assemblies', 'components', 'documents',
            'attendances', 'logbooks'] as $table) {
            $this->line($table.': '.DB::table($table)->count());
        }

        $checked = $errors = 0;
        foreach ([
            'documents' => ['file_path'],
            'attendances' => ['photo'],
            'logbooks' => ['photo'],
            'expenses' => ['proof_of_payment'],
            'reimbursements' => ['proof_of_payment'],
            'budget_requests' => ['invoice', 'proof_of_payment', 'realization_proof_images'],
        ] as $table => $columns) {
            $select = ['id', ...$columns];
            if ($table === 'documents') {
                $select[] = 'file_size';
            }
            foreach (DB::table($table)->select($select)->cursor() as $row) {
                foreach ($columns as $column) {
                    $value = $row->{$column};
                    if (blank($value)) {
                        continue;
                    }
                    $paths = str_starts_with(ltrim($value), '[') ? json_decode($value, true, 512, JSON_THROW_ON_ERROR) : [$value];
                    foreach ($paths as $path) {
                        $checked++;
                        try {
                            $size = $storage->size($path);
                            if ($size > 0 && ($table !== 'documents' || $size === (int) $row->file_size)) {
                                continue;
                            }
                        } catch (Throwable) {
                            // Continue checking the other references without printing private paths.
                        }
                        $errors++;
                        $this->warn("Lampiran hilang, tidak terbaca atau ukuran berbeda: {$table} {$row->id} ({$column})");
                    }
                }
            }
        }

        $this->line("Referensi lampiran: {$checked}; bermasalah: {$errors}.");
        if ($checked === 0) {
            $this->warn('Tidak ada lampiran untuk memverifikasi penyimpanan.');
        }
        $finance = $this->call('finance:reconcile');

        return $checked > 0 && $errors === 0 && $finance === self::SUCCESS ? self::SUCCESS : self::FAILURE;
    }
}
