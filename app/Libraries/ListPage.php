<?php

declare(strict_types=1);

namespace App\Libraries;

final class ListPage
{
    private bool $more = false;
    public readonly int $number;

    public function __construct(mixed $requested, public readonly int $size = 30)
    {
        $this->number = filter_var($requested, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 1_000_000],
        ]) ?: 1;
    }

    public function offset(): int
    {
        return ($this->number - 1) * $this->size;
    }

    public function limit(): int
    {
        return $this->size + 1;
    }

    public function take(array $rows): array
    {
        $this->more = count($rows) > $this->size;
        return array_slice($rows, 0, $this->size);
    }

    public function hasNext(): bool
    {
        return $this->more && $this->number < 1_000_000;
    }
}
