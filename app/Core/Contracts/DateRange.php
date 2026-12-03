<?php

namespace App\Core\Foundation;

use DateTimeImmutable;
use InvalidArgumentException;

final class DateRange
{
    public function __construct(
        public readonly DateTimeImmutable $from,
        public readonly DateTimeImmutable $to
    ) {
        if ($from > $to) {
            throw new InvalidArgumentException(
                'تاریخ شروع نباید بعد از تاریخ پایان باشد'
            );
        }
    }

    public static function fromStrings(string $from, string $to): self
    {
        try {
            return new self(
                new DateTimeImmutable($from),
                new DateTimeImmutable($to)
            );
        } catch (\Exception $e) {
            throw new InvalidArgumentException(
                "تاریخ نامعتبر: {$from} یا {$to}",
                0,
                $e
            );
        }
    }

    public static function today(): self
    {
        $today = new DateTimeImmutable('today');
        return new self($today, $today->setTime(23, 59, 59));
    }

    public static function singleDay(DateTimeImmutable $date): self
    {
        return new self(
            $date->setTime(0, 0, 0),
            $date->setTime(23, 59, 59)
        );
    }

    public function contains(DateTimeImmutable $date): bool
    {
        return $date >= $this->from && $date <= $this->to;
    }

    public function lengthInDays(): int
    {
        return (int)$this->from->diff($this->to)->days + 1;
    }
}