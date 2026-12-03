<?php

namespace App\Modules\Todos;

use App\Core\Contracts\ModuleInterface;
use App\Core\Kernel;

/**
 * ماژول Todos.
 * 
 * تنها کاری که می‌کنه:
 *   1. اسم خودش رو اعلام می‌کنه
 *   2. Provider خودش رو به Kernel معرفی می‌کنه
 */
class Module implements ModuleInterface
{
    public function name(): string
    {
        return 'todos';
    }

    public function register(Kernel $kernel): void
    {
        $kernel->addTimelineProvider(
            new TodosTimelineProvider($kernel->pdo())
        );
    }
}