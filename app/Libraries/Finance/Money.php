<?php

namespace App\Libraries\Finance;

use DomainException;

final class Money
{
    public static function cents(string $value): int
    {
        $value = str_replace(',', '.', trim($value));
        if (! preg_match('/^(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?$/D', $value, $parts)) {
            throw new DomainException('Укажите сумму в рублях с точностью до двух знаков.');
        }
        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public static function label(int|string $cents): string
    {
        $raw = (string) $cents;
        $negative = str_starts_with($raw, '-');
        $digits = str_pad(ltrim($raw, '-'), 3, '0', STR_PAD_LEFT);
        $rubles = preg_replace('/(?<=\d)(?=(?:\d{3})+$)/', ' ', substr($digits, 0, -2));
        return ($negative ? '−' : '') . $rubles . ',' . substr($digits, -2) . ' ₽';
    }

    public static function slot(int $total, int $count, int $number): int
    {
        return intdiv($total, $count) + (int) ($number <= $total % $count);
    }
}
