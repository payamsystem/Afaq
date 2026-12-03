<?php

namespace App\Core\Contracts;

use App\Core\Foundation\DateRange;
use App\Core\Foundation\TimelineItem;

interface TimelineProviderInterface
{
    /**
     * @return TimelineItem[]
     */
    public function itemsFor(int $userId, DateRange $range): array;
}