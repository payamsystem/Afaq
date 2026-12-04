<?php
declare(strict_types=1);

namespace App\Modules\Notes;

use App\Core\Contracts\ModuleInterface;
use App\Core\Kernel;

final class Module implements ModuleInterface
{
    public function name(): string
    {
        return 'notes';
    }

    public function register(Kernel $kernel): void
    {
        $kernel->addTimelineProvider(
            new NotesTimelineProvider($kernel->pdo())
        );
    }
}
