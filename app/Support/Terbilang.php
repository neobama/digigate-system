<?php

namespace App\Support;

final class Terbilang
{
    private const UNITS = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];

    public static function rupiah(float|int|string|null $amount): string
    {
        $value = (int) round((float) $amount);
        $words = $value === 0 ? 'nol' : self::words(abs($value));

        return ucfirst(($value < 0 ? 'minus ' : '').$words).' rupiah';
    }

    private static function words(int $value): string
    {
        return match (true) {
            $value < 12 => self::UNITS[$value],
            $value < 20 => self::UNITS[$value - 10].' belas',
            $value < 100 => self::group($value, 10, 'puluh'),
            $value < 200 => self::withRemainder('seratus', $value - 100),
            $value < 1000 => self::group($value, 100, 'ratus'),
            $value < 2000 => self::withRemainder('seribu', $value - 1000),
            $value < 1000000 => self::group($value, 1000, 'ribu'),
            $value < 1000000000 => self::group($value, 1000000, 'juta'),
            $value < 1000000000000 => self::group($value, 1000000000, 'miliar'),
            default => self::group($value, 1000000000000, 'triliun'),
        };
    }

    private static function group(int $value, int $scale, string $label): string
    {
        return self::withRemainder(self::words(intdiv($value, $scale)).' '.$label, $value % $scale);
    }

    private static function withRemainder(string $head, int $remainder): string
    {
        return $remainder > 0 ? $head.' '.self::words($remainder) : $head;
    }
}
