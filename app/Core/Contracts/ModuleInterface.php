<?php

namespace App\Core\Contracts;

use App\Core\Kernel;

interface ModuleInterface
{
    public function name(): string;
    public function register(Kernel $kernel): void;
}