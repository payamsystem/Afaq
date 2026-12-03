<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class ModuleManager
{
    public function __construct(
        private Kernel $kernel
    ) {
    }

    /**
     * Get all modules with their health information.
     */
    public function all(): array
    {
        return $this->kernel->moduleHealth();
    }

    /**
     * Get one module.
     */
    public function get(string $name): ?array
    {
        $name = strtolower(trim($name));

        $modules = $this->all();

        return $modules[$name] ?? null;
    }

    /**
     * Enable a module.
     */
    public function enable(string $name): bool
    {
        $this->assertModuleExists($name);

        return $this->kernel->enableModule($name);
    }

    /**
     * Disable a module.
     */
    public function disable(string $name): bool
    {
        $this->assertModuleExists($name);

        return $this->kernel->disableModule($name);
    }

    /**
     * Reload one module.
     */
    public function reload(string $name): bool
    {
        $this->assertModuleExists($name);

        return $this->kernel->reloadModule($name);
    }

    /**
     * Reload all modules.
     */
    public function reloadAll(): bool
    {
        return $this->kernel->reloadAllModules();
    }

    /**
     * Get module lifecycle history.
     */
    public function history(int $limit = 100): array
    {
        return $this->kernel->moduleLifecycleHistory($limit);
    }

    /**
     * Get module errors.
     */
    public function errors(): array
    {
        return $this->kernel->moduleErrors();
    }

    /**
     * Get dashboard summary.
     */
    public function summary(): array
    {
        $modules = $this->all();

        $summary = [
            'total' => count($modules),
            'active' => 0,
            'disabled' => 0,
            'failed' => 0,
            'not_found' => 0,
            'loaded' => 0,
        ];

        foreach ($modules as $module) {
            if ($module['loaded']) {
                $summary['loaded']++;
            }

            switch ($module['status']) {
                case 'ACTIVE':
                    $summary['active']++;
                    break;

                case 'DISABLED':
                    $summary['disabled']++;
                    break;

                case 'FAILED':
                case 'DEPENDENCY_FAILED':
                    $summary['failed']++;
                    break;

                case 'NOT_FOUND':
                    $summary['not_found']++;
                    break;
            }
        }

        return $summary;
    }

    private function assertModuleExists(string $name): void
    {
        if ($this->get($name) === null) {
            throw new RuntimeException(
                "Unknown module: {$name}"
            );
        }
    }
}
