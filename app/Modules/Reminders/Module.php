<?php

namespace App\Modules\Reminders;

use App\Core\Contracts\ModuleInterface;
use App\Core\Kernel;

class Module implements ModuleInterface
{
    public function name(): string
    {
        return 'reminders';
    }

    public function register(Kernel $kernel): void
    {
        $kernel->addTimelineProvider(
            new RemindersTimelineProvider($kernel->pdo())
        );
    }
}