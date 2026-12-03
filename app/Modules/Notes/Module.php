<?php
declare(strict_types=1);

namespace App\Modules\Notes;

use App\Core\Kernel;
use App\Core\Contracts\ModuleInterface;

final class Module implements ModuleInterface
{
    public function name(): string
    {
        return 'notes';
    }

    public function register(Kernel $kernel): void
    {
        // Notes module registration
    }
}
