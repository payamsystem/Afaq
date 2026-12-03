<?php

namespace App\Core\Foundation;

use DateTimeImmutable;

final class TimelineItem
{
    public function __construct(
        public readonly string $module,
        public readonly int $id,
        public readonly string $title,
        public readonly string $type,
        public readonly DateTimeImmutable $date,
        public readonly string $url = '',
        public readonly bool $isDone = false,
        public readonly bool $hasTime = true
    ) {}
}
