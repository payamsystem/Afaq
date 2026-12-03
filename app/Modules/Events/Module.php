<?php

namespace App\Modules\Events;

use App\Core\Contracts\ModuleInterface;
use App\Core\Kernel;

class Module implements ModuleInterface
{
    public function name(): string
    {
        return 'events';
    }

    public function register(Kernel $kernel): void
    {
        $kernel->addTimelineProvider(
            new EventsTimelineProvider($kernel->pdo())
        );
    }
}