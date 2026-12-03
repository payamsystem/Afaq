<?php
declare(strict_types=1);

namespace App\Core;

use App\Core\Contracts\ModuleInterface;
use App\Core\Contracts\TimelineProviderInterface;
use App\Core\Foundation\DateRange;
use App\Core\Foundation\TimelineItem;
use PDO;
use RuntimeException;
use Throwable;
use App\Core\Modules\ModuleManifest;
final class Kernel
{
    private const MODULE_REGISTRY = [
        'events' => [
            'version' => '1.0.0',
            'enabled' => true,
            'dependencies' => [],
        ],
        'habits' => [
            'version' => '1.0.0',
            'enabled' => true,
            'dependencies' => [],
        ],
        'notes' => [
            'version' => '1.0.0',
            'enabled' => true,
            'dependencies' => [],
        ],
        'reminders' => [
            'version' => '1.0.0',
            'enabled' => true,
            'dependencies' => [],
        ],
        'todos' => [
            'version' => '1.0.0',
            'enabled' => true,
            'dependencies' => [],
        ],
    ];

    private array $registry;
    private array $modules = [];
    private array $timelineProviders = [];
    private array $moduleTimelineProviders = [];
    private array $moduleStatuses = [];
    private array $moduleErrors = [];
    private array $lifecycleLog = [];
private array $manifests = [];
private array $manifestErrors = [];
    private ?string $registeringModule = null;

    private static ?self $instance = null;

    public function __construct(private PDO $pdo)
    {
        $this->registry = self::MODULE_REGISTRY;
    }

    /* DATABASE SETTINGS */

    private function loadPersistentSettings(): void
    {
        $stmt = $this->pdo->query(
            'SELECT module_name, enabled FROM system_modules'
        );

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = strtolower(trim($row['module_name']));

            if (isset($this->registry[$name])) {
                $this->registry[$name]['enabled'] =
                    (bool) $row['enabled'];
            }
        }

        $insert = $this->pdo->prepare(
            'INSERT IGNORE INTO system_modules
            (module_name, version, enabled, dependencies)
            VALUES (:name, :version, :enabled, :dependencies)'
        );

        foreach ($this->registry as $name => $config) {
            $insert->execute([
                ':name' => $name,
                ':version' => $config['version'],
                ':enabled' => $config['enabled'] ? 1 : 0,
                ':dependencies' => json_encode(
                    $config['dependencies'],
                    JSON_THROW_ON_ERROR
                ),
            ]);
        }
    }

    private function persistEnabled(
        string $name,
        bool $enabled
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE system_modules
             SET enabled = :enabled
             WHERE module_name = :name'
        );

        $stmt->execute([
            ':enabled' => $enabled ? 1 : 0,
            ':name' => $name,
        ]);

        if ($stmt->rowCount() === 0) {
            $check = $this->pdo->prepare(
                'SELECT id FROM system_modules
                 WHERE module_name = ?'
            );

            $check->execute([$name]);

            if (!$check->fetchColumn()) {
                throw new RuntimeException(
                    "Module settings not found: {$name}"
                );
            }
        }
    }

    /* REGISTRY VALIDATION */

    private function validateModuleRegistry(): void
    {
        foreach ($this->registry as $name => $config) {
            if (!preg_match('/^[a-z][a-z0-9_-]*$/', $name)) {
                throw new RuntimeException(
                    "Invalid module name: {$name}"
                );
            }

            if (
                !isset($config['version']) ||
                !preg_match('/^\d+\.\d+\.\d+$/', $config['version'])
            ) {
                throw new RuntimeException(
                    "Invalid module version: {$name}"
                );
            }

            foreach ($config['dependencies'] ?? [] as $dependency) {
                if (
                    !is_string($dependency) ||
                    !isset($this->registry[$dependency]) ||
                    $dependency === $name
                ) {
                    throw new RuntimeException(
                        "Invalid dependency in module '{$name}'"
                    );
                }
            }
        }
    }

    private function validateDependencyCycles(): void
    {
        $visited = [];
        $visiting = [];

        $visit = function (string $name) use (
            &$visit,
            &$visited,
            &$visiting
        ): void {
            if (isset($visited[$name])) {
                return;
            }

            if (isset($visiting[$name])) {
                throw new RuntimeException(
                    "Circular dependency detected: {$name}"
                );
            }

            $visiting[$name] = true;

            foreach (
                $this->registry[$name]['dependencies'] ?? []
                as $dependency
            ) {
                $visit($dependency);
            }

            unset($visiting[$name]);
            $visited[$name] = true;
        };

        foreach (array_keys($this->registry) as $name) {
            $visit($name);
        }
    }

    /* MODULE DISCOVERY */

/* MODULE MANIFEST DISCOVERY */

private function discoverModuleManifests(array $dirs): void
{
    foreach ($dirs as $dir) {
        $folderName = strtolower(basename($dir));
        $manifestPath = $dir . '/module.json';

        // ماژول‌های قدیمی فعلاً با Registry فعلی کار می‌کنند.
        if (!is_file($manifestPath)) {
            continue;
        }

        try {
            $manifest = ModuleManifest::load($manifestPath);

            if ($manifest->id() !== $folderName) {
                throw new RuntimeException(
                    "Manifest ID '{$manifest->id()}' does not match folder '{$folderName}'."
                );
            }

            // فعلاً فقط ماژول‌های ثبت‌شده در Registry پذیرفته می‌شوند.
            if (!isset($this->registry[$folderName])) {
                throw new RuntimeException(
                    "Module '{$folderName}' is not registered in the Kernel registry."
                );
            }

            $this->manifests[$folderName] = $manifest;

            // مشخصات ثابت ماژول از Manifest دریافت می‌شود.
            $this->registry[$folderName]['version'] =
                $manifest->version();

            $this->registry[$folderName]['dependencies'] =
                $manifest->dependencies();

        } catch (Throwable $e) {
            $this->manifestErrors[$folderName] = $e->getMessage();

            error_log(
                "[FCS] Invalid module manifest: {$folderName}: " .
                $e->getMessage()
            );
        }
    }
}

    private function resolveModuleLoadOrder(array $dirs): array
    {
        $available = [];

        foreach ($dirs as $dir) {
            $available[strtolower(basename($dir))] = $dir;
        }

        $ordered = [];
        $visited = [];
        $visiting = [];

        $visit = function (string $name) use (
            &$visit,
            &$ordered,
            &$visited,
            &$visiting,
            $available
        ): bool {
            if (isset($visited[$name])) {
                return true;
            }

            if (isset($visiting[$name])) {
                return false;
            }

            $config = $this->registry[$name] ?? null;

            if (
                $config === null ||
                !$config['enabled'] ||
                !isset($available[$name])
            ) {
                return false;
            }

            $visiting[$name] = true;

            foreach ($config['dependencies'] ?? [] as $dependency) {
                if (!$visit($dependency)) {
                    unset($visiting[$name]);
                    return false;
                }
            }

            unset($visiting[$name]);

            $visited[$name] = true;
            $ordered[] = $available[$name];

            return true;
        };

        foreach (array_keys($this->registry) as $name) {
            $visit($name);
        }

        return $ordered;
    }

    private function findModuleDirectory(string $name): ?string
    {
        $modulesPath = __DIR__ . '/../Modules';
        $dirs = glob($modulesPath . '/*', GLOB_ONLYDIR) ?: [];

        foreach ($dirs as $dir) {
            if (strtolower(basename($dir)) === $name) {
                return $dir;
            }
        }

        return null;
    }

    /* BOOT */

    public static function boot(PDO $pdo): self
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

       $kernel = new self($pdo);

$modulesPath = __DIR__ . '/../Modules';
$dirs = glob($modulesPath . '/*', GLOB_ONLYDIR) ?: [];

// ابتدا Manifestها خوانده می‌شوند.
$kernel->discoverModuleManifests($dirs);

// سپس تنظیمات دیتابیس بارگذاری می‌شوند.
$kernel->loadPersistentSettings();

// Manifest نامعتبر نباید باعث توقف کل سیستم شود.
foreach ($kernel->manifestErrors as $name => $error) {
    if (isset($kernel->registry[$name])) {
        $kernel->registry[$name]['enabled'] = false;
    }
}

$kernel->validateModuleRegistry();
$kernel->validateDependencyCycles();

       foreach ($kernel->registry as $name => $config) {
    if (isset($kernel->manifestErrors[$name])) {
        $kernel->setModuleStatus($name, 'FAILED');
        $kernel->setModuleError(
            $name,
            $kernel->manifestErrors[$name]
        );

        $kernel->logLifecycle(
            $name,
            'MANIFEST_INVALID',
            $kernel->manifestErrors[$name]
        );

        continue;
    }

    $kernel->setModuleStatus(
        $name,
        $config['enabled'] ? 'DISCOVERED' : 'DISABLED'
    );
}
        $availableNames = array_map(
            static fn($dir) => strtolower(basename($dir)),
            $dirs
        );

        foreach ($kernel->registry as $name => $config) {
            if (
                $config['enabled'] &&
                !in_array($name, $availableNames, true)
            ) {
                $kernel->setModuleStatus($name, 'NOT_FOUND');
                $kernel->logLifecycle(
                    $name,
                    'MODULE_NOT_FOUND',
                    'Module directory does not exist.'
                );
            }
        }

        $orderedDirs = $kernel->resolveModuleLoadOrder($dirs);

        foreach ($orderedDirs as $dir) {
            $name = strtolower(basename($dir));

            try {
                $kernel->loadModule($name, $dir);
            } catch (Throwable $e) {
                $kernel->setModuleStatus($name, 'FAILED');
                $kernel->setModuleError($name, $e->getMessage());

                $kernel->logLifecycle(
                    $name,
                    'LOAD_FAILED',
                    $e->getMessage()
                );

                error_log(
                    "[FCS] Module load failed: {$name}: " .
                    $e->getMessage()
                );
            }
        }

        foreach ($kernel->moduleStatuses as $name => $status) {
            if ($status === 'DISCOVERED') {
                $kernel->setModuleStatus(
                    $name,
                    'DEPENDENCY_FAILED'
                );
            }
        }

        self::$instance = $kernel;

        return $kernel;
    }

    /* MODULE LOADING */

    private function loadModule(
        string $name,
        ?string $dir = null
    ): bool {
        $name = strtolower($name);

        if (!isset($this->registry[$name])) {
            throw new RuntimeException(
                "Unknown module: {$name}"
            );
        }

        if (!$this->registry[$name]['enabled']) {
            throw new RuntimeException(
                "Module '{$name}' is disabled."
            );
        }

        if ($this->hasModule($name)) {
            return true;
        }

        foreach (
            $this->registry[$name]['dependencies'] ?? []
            as $dependency
        ) {
            if (!$this->hasModule($dependency)) {
                throw new RuntimeException(
                    "Dependency '{$dependency}' is not loaded."
                );
            }
        }

        $dir ??= $this->findModuleDirectory($name);

        if ($dir === null) {
            throw new RuntimeException(
                "Module directory not found: {$name}"
            );
        }

        $folderName = basename($dir);
        $class = "App\\Modules\\{$folderName}\\Module";

        if (!class_exists($class)) {
            throw new RuntimeException(
                "Module class not found: {$class}"
            );
        }

        $module = new $class();

        if (!$module instanceof ModuleInterface) {
            throw new RuntimeException(
                "Invalid module interface: {$class}"
            );
        }

        $this->setModuleStatus($name, 'LOADING');

        $this->register($module);

        $this->setModuleStatus($name, 'ACTIVE');
        unset($this->moduleErrors[$name]);

        return true;
    }

    public static function clearModuleCache(): void
    {
        self::$instance = null;
    }

    /* REGISTER */

    public function register(ModuleInterface $module): void
    {
        $name = strtolower(trim($module->name()));

        if ($name === '') {
            throw new RuntimeException(
                'Module name cannot be empty.'
            );
        }

        if (isset($this->modules[$name])) {
            throw new RuntimeException(
                "Module '{$name}' already registered."
            );
        }

        if (
            !isset($this->registry[$name]) ||
            !$this->registry[$name]['enabled']
        ) {
            throw new RuntimeException(
                "Module '{$name}' is not enabled."
            );
        }

        $modulesSnapshot = $this->modules;
        $providersSnapshot = $this->timelineProviders;
        $moduleProvidersSnapshot = $this->moduleTimelineProviders;

        $this->modules[$name] = $module;
        $this->registeringModule = $name;

        try {
            $module->register($this);
        } catch (Throwable $e) {
            $this->modules = $modulesSnapshot;
            $this->timelineProviders = $providersSnapshot;
            $this->moduleTimelineProviders = $moduleProvidersSnapshot;

            throw $e;
        } finally {
            $this->registeringModule = null;
        }
    }

    /* LIFECYCLE MANAGEMENT */

    public function enableModule(string $name): bool
    {
        $name = strtolower(trim($name));

        if (!isset($this->registry[$name])) {
            $this->logLifecycle(
                $name,
                'ENABLE_FAILED',
                'Unknown module.'
            );

            return false;
        }

        try {
            if ($this->hasModule($name)) {
                return true;
            }

            foreach (
                $this->registry[$name]['dependencies'] ?? []
                as $dependency
            ) {
                if (!$this->hasModule($dependency)) {
                    throw new RuntimeException(
                        "Dependency '{$dependency}' must be loaded first."
                    );
                }
            }

            $this->persistEnabled($name, true);
            $this->registry[$name]['enabled'] = true;

            $this->loadModule($name);

            $this->logLifecycle($name, 'ENABLED');

            return true;

        } catch (Throwable $e) {
            $this->registry[$name]['enabled'] = false;

            try {
                $this->persistEnabled($name, false);
            } catch (Throwable $dbError) {
                error_log(
                    '[FCS] Could not rollback module setting: ' .
                    $dbError->getMessage()
                );
            }

            $this->setModuleStatus($name, 'FAILED');
            $this->setModuleError($name, $e->getMessage());

            $this->logLifecycle(
                $name,
                'ENABLE_FAILED',
                $e->getMessage()
            );

            return false;
        }
    }

    public function disableModule(string $name): bool
    {
        $name = strtolower(trim($name));

        if (!isset($this->registry[$name])) {
            $this->logLifecycle(
                $name,
                'DISABLE_FAILED',
                'Unknown module.'
            );

            return false;
        }

        foreach ($this->registry as $otherName => $config) {
            if (
                $otherName !== $name &&
                $config['enabled'] &&
                in_array(
                    $name,
                    $config['dependencies'] ?? [],
                    true
                )
            ) {
                $details = "Required by {$otherName}";

                $this->setModuleError($name, $details);

                $this->logLifecycle(
                    $name,
                    'DISABLE_BLOCKED',
                    $details
                );

                return false;
            }
        }

        try {
            $this->persistEnabled($name, false);
        } catch (Throwable $e) {
            $this->setModuleError($name, $e->getMessage());

            $this->logLifecycle(
                $name,
                'DISABLE_FAILED',
                $e->getMessage()
            );

            return false;
        }

        $providers = $this->moduleTimelineProviders[$name] ?? [];

        if ($providers !== []) {
            $this->timelineProviders = array_values(
                array_filter(
                    $this->timelineProviders,
                    static fn($provider) => !in_array(
                        $provider,
                        $providers,
                        true
                    )
                )
            );
        }

        unset(
            $this->modules[$name],
            $this->moduleTimelineProviders[$name],
            $this->moduleErrors[$name]
        );

        $this->registry[$name]['enabled'] = false;
        $this->setModuleStatus($name, 'DISABLED');

        $this->logLifecycle($name, 'DISABLED');

        return true;
    }

    public function reloadModule(string $name): bool
    {
        $name = strtolower(trim($name));

        if (!isset($this->registry[$name])) {
            $this->logLifecycle(
                $name,
                'RELOAD_FAILED',
                'Unknown module.'
            );

            return false;
        }

        if (!$this->hasModule($name)) {
            return $this->enableModule($name);
        }

        $modulesSnapshot = $this->modules;
        $providersSnapshot = $this->timelineProviders;
        $moduleProvidersSnapshot = $this->moduleTimelineProviders;
        $statusesSnapshot = $this->moduleStatuses;
        $errorsSnapshot = $this->moduleErrors;

        if (!$this->disableModule($name)) {
            $this->logLifecycle(
                $name,
                'RELOAD_FAILED',
                'Could not disable module before reload.'
            );

            return false;
        }

        if ($this->enableModule($name)) {
            $this->logLifecycle($name, 'RELOADED');
            return true;
        }

        $this->modules = $modulesSnapshot;
        $this->timelineProviders = $providersSnapshot;
        $this->moduleTimelineProviders = $moduleProvidersSnapshot;
        $this->moduleStatuses = $statusesSnapshot;
        $this->moduleErrors = $errorsSnapshot;

        try {
            $this->persistEnabled($name, true);
            $this->registry[$name]['enabled'] = true;
        } catch (Throwable $e) {
            error_log(
                '[FCS] Module reload rollback failed: ' .
                $e->getMessage()
            );
        }

        $this->logLifecycle(
            $name,
            'RELOAD_ROLLBACK'
        );

        return false;
    }

    public function reloadAllModules(): bool
    {
        $modulesSnapshot = $this->modules;
        $providersSnapshot = $this->timelineProviders;
        $moduleProvidersSnapshot = $this->moduleTimelineProviders;
        $statusesSnapshot = $this->moduleStatuses;
        $errorsSnapshot = $this->moduleErrors;

        $this->modules = [];
        $this->timelineProviders = [];
        $this->moduleTimelineProviders = [];
        $this->moduleErrors = [];

        $dirs = glob(__DIR__ . '/../Modules/*', GLOB_ONLYDIR) ?: [];
        $orderedDirs = $this->resolveModuleLoadOrder($dirs);

        try {
            foreach ($orderedDirs as $dir) {
                $name = strtolower(basename($dir));
                $this->loadModule($name, $dir);
            }

            $this->logLifecycle('all', 'RELOADED_ALL');

            return true;

        } catch (Throwable $e) {
            $this->modules = $modulesSnapshot;
            $this->timelineProviders = $providersSnapshot;
            $this->moduleTimelineProviders = $moduleProvidersSnapshot;
            $this->moduleStatuses = $statusesSnapshot;
            $this->moduleErrors = $errorsSnapshot;

            $this->logLifecycle(
                'all',
                'RELOAD_ALL_ROLLBACK',
                $e->getMessage()
            );

            return false;
        }
    }

    /* PERSISTENT LIFECYCLE LOG */

    private function logLifecycle(
        string $name,
        string $action,
        ?string $details = null
    ): void {
        $status = 'SUCCESS';

        if (
            str_contains($action, 'FAILED') ||
            str_contains($action, 'BLOCKED')
        ) {
            $status = 'FAILED';
        } elseif (str_contains($action, 'ROLLBACK')) {
            $status = 'ROLLBACK';
        }

        $entry = [
            'module' => $name,
            'action' => $action,
            'status' => $status,
            'details' => $details,
            'time' => date('Y-m-d H:i:s'),
        ];

        $this->lifecycleLog[] = $entry;

        if (count($this->lifecycleLog) > 100) {
            array_shift($this->lifecycleLog);
        }

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO system_module_logs
                (module_name, action, status, details)
                VALUES (:module, :action, :status, :details)'
            );

            $stmt->execute([
                ':module' => $name,
                ':action' => $action,
                ':status' => $status,
                ':details' => $details,
            ]);

        } catch (Throwable $e) {
            error_log(
                '[FCS] Module audit log failed: ' .
                $e->getMessage()
            );
        }
    }

    public function moduleLifecycle(): array
    {
        return [
            'operations' => $this->lifecycleLog,
        ];
    }

    public function moduleLifecycleHistory(
        int $limit = 100
    ): array {
        $limit = max(1, min(500, $limit));

        $stmt = $this->pdo->prepare(
            'SELECT id, module_name, action, status,
                    details, performed_by, created_at
             FROM system_module_logs
             ORDER BY id DESC
             LIMIT :limit'
        );

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /* TIMELINE */

    public function addTimelineProvider(
        TimelineProviderInterface $provider
    ): void {
        $this->timelineProviders[] = $provider;

        if ($this->registeringModule !== null) {
            $this->moduleTimelineProviders[
                $this->registeringModule
            ][] = $provider;
        }
    }

    public function collectTimeline(
        int $userId,
        DateRange $range
    ): array {
        $items = [];

        foreach ($this->timelineProviders as $provider) {
            foreach ($provider->itemsFor($userId, $range) as $item) {
                if ($item instanceof TimelineItem) {
                    $items[] = $item;
                }
            }
        }

        usort(
            $items,
            fn($a, $b) => $a->date <=> $b->date
        );

        return $items;
    }

    /* ACCESSORS */

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function modules(): array
    {
        return $this->modules;
    }

    public function hasModule(string $name): bool
    {
        return isset($this->modules[strtolower($name)]);
    }

    public function getModule(string $name): ?ModuleInterface
    {
        return $this->modules[strtolower($name)] ?? null;
    }

    public function moduleNames(): array
    {
        return array_keys($this->modules);
    }

    public function setModuleStatus(
        string $name,
        string $status
    ): void {
        $this->moduleStatuses[strtolower($name)] = $status;
    }

    public function moduleStatuses(): array
    {
        return $this->moduleStatuses;
    }

    public function setModuleError(
        string $name,
        string $error
    ): void {
        $this->moduleErrors[strtolower($name)] = $error;
    }

    public function moduleErrors(): array
    {
        return $this->moduleErrors;
    }

    public function moduleVersions(): array
    {
        $versions = [];

        foreach ($this->modules as $name => $module) {
            $versions[$name] =
                $this->registry[$name]['version'] ?? 'unknown';
        }

        return $versions;
    }

    public function moduleHealth(): array
    {
        $health = [];

        foreach ($this->registry as $name => $config) {
            $health[$name] = [
                'name' => $name,
                'version' => $config['version'],
                'enabled' => $config['enabled'],
                'status' => $this->moduleStatuses[$name] ?? 'UNKNOWN',
                'loaded' => $this->hasModule($name),
                'dependencies' => $config['dependencies'],
                'error' => $this->moduleErrors[$name] ?? null,
            ];
        }

        return $health;
    }
    public function getModuleManifest(string $name): ?ModuleManifest
{
    return $this->manifests[strtolower(trim($name))] ?? null;
}

public function moduleManifests(): array
{
    return $this->manifests;
}
}
