<?php

declare(strict_types=1);

namespace App\Libraries\Progress;

use DomainException;

final class ProgressScore
{
    public const SCALES = ['points' => 'Баллы', 'percent' => 'Проценты', 'five' => 'Шкала 1–5', 'ten' => 'Шкала 1–10'];

    public static function parse(mixed $scale, mixed $score, mixed $maximum): array
    {
        if (! is_string($scale) || ! isset(self::SCALES[$scale])) {
            throw new DomainException('Выберите шкалу оценивания.');
        }
        $score = self::hundredths($score);
        $maximum = match ($scale) {
            'five' => 500, 'ten' => 1000, 'percent' => 10000, 'points' => self::hundredths($maximum),
        };
        $wholeMark = in_array($scale, ['five', 'ten'], true);
        if ($maximum < 1 || $score > $maximum || ($wholeMark && ($score < 100 || $score % 100 !== 0))) {
            throw new DomainException('Оценка выходит за пределы выбранной шкалы.');
        }
        return ['scale' => $scale, 'score' => self::decimal($score), 'max_score' => self::decimal($maximum)];
    }

    private static function hundredths(mixed $number): int
    {
        if (! is_string($number) || ! preg_match('/^(\d{1,7})(?:[.,](\d{1,2}))?$/D', trim($number), $matches)) {
            throw new DomainException('Введите число с точностью до двух знаков после запятой.');
        }
        return (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private static function decimal(int $value): string
    {
        return sprintf('%d.%02d', intdiv($value, 100), $value % 100);
    }

    public static function label(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
