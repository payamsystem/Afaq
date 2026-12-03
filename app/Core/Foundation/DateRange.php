<?php

namespace App\Core\Foundation;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * DateRange = یک بازه‌ی زمانی (از تاریخ X تا تاریخ Y)
 * 
 * مثال: DateRange::fromStrings('2026-11-01', '2026-11-30')
 */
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

    /** ساخت از دو رشته (مثل '2026-11-01') */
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

    /** بازه‌ی امروز (از 00:00 تا 23:59:59) */
    public static function today(): self
    {
        $today = new DateTimeImmutable('today');
        return new self($today, $today->setTime(23, 59, 59));
    }

    /** بازه‌ی یک روز خاص */
    public static function singleDay(DateTimeImmutable $date): self
    {
        return new self(
            $date->setTime(0, 0, 0),
            $date->setTime(23, 59, 59)
        );
    }

    /** آیا این تاریخ داخل بازه هست؟ */
    public function contains(DateTimeImmutable $date): bool
    {
        return $date >= $this->from && $date <= $this->to;
    }

    /** طول بازه به روز (شامل هر دو سر) */
    public function lengthInDays(): int
    {
        return (int)$this->from->diff($this->to)->days + 1;
    }
}