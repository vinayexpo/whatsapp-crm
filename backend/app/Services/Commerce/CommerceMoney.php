<?php

namespace App\Services\Commerce;

use Illuminate\Validation\ValidationException;

class CommerceMoney
{
    public static function format(int $minor, string $currency = 'INR'): string
    {
        $places = self::places($currency);

        return $currency.' '.number_format($minor / (10 ** $places), $places, '.', ',');
    }

    public static function decimal(int $minor, string $currency): string
    {
        $places = self::places($currency);

        return number_format($minor / (10 ** $places), $places, '.', '');
    }

    private static function places(string $currency): int
    {
        return in_array(strtoupper($currency), ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'], true) ? 0 : (in_array(strtoupper($currency), ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'], true) ? 3 : 2);
    }

    public static function minor(string|int|float $value, string $currency): int
    {
        $places = self::places($currency);
        if (! preg_match('/^\d+(?:\.(\d+))?$/', (string) $value, $m) || trim(substr($m[1] ?? '', $places), '0') !== '' || strlen((string) $value) > 14) {
            throw ValidationException::withMessages(['amount' => 'Invalid store amount or unsupported currency precision.']);
        }
        [$whole, $fraction] = array_pad(explode('.', (string) $value), 2, '');

        return (int) $whole * (10 ** $places) + (int) str_pad(substr($fraction, 0, $places), $places, '0');
    }
}
