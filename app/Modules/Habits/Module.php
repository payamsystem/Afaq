<?php

namespace App\Modules\Habits;

use App\Core\Contracts\ModuleInterface;
use App\Core\Kernel;

class Module implements ModuleInterface
{
    public function name(): string
    {
        return 'habits';
    }

    public function register(Kernel $kernel): void
    {
        $kernel->addTimelineProvider(
            new HabitsTimelineProvider($kernel->pdo())
        );
    }
}