<?php
declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use RuntimeException;

final class MigrationManager
{
    private readonly PDO $pdo;
    private readonly MigrationRepository $repository;
    private readonly MigrationRunner $runner;
    private readonly MigrationDiscovery $discovery;
    private readonly DatabaseLock $lock;
    private readonly BaselineManager $baselineManager;
    private readonly BaselineVerifier $baselineVerifier;

    public function __construct(
        PDO $pdo,
        ?MigrationDiscovery $discovery = null
    ) {
        $this->pdo = $pdo;

        /*
         * تنها یک نمونه قفل برای تمام اجزای Migration.
         */
        $this->lock = new DatabaseLock($pdo);

        $this->repository = new MigrationRepository($pdo);

        /*
         * تزریق قفل مشترک به BaselineManager.
         */
        $this->baselineManager = new BaselineManager(
            $pdo,
            $this->lock
        );

        $this->baselineVerifier = new BaselineVerifier(
            $pdo,
            $this->baselineManager,
            $this->lock
        );

        $this->runner = new MigrationRunner(
            $pdo,
            $this->repository,
            $this->baselineVerifier,
            $this->lock
        );

        $this->discovery = $discovery
            ?? new MigrationDiscovery();
    }

    /**
     * آماده‌سازی جدول ثبت Migration.
     */
    public function initialize(): void
    {
        $this->lock->synchronized(
            function (): void {
                $this->repository->ensureTable();
            }
        );
    }

    /**
     * کشف Migrationهای یک ماژول.
     */
    public function discover(string $module): array
    {
        return $this->discovery->discover(
            $this->validateModule($module)
        );
    }

    /**
     * کشف Migrationهای تمام ماژول‌ها.
     */
    public function discoverAll(): array
    {
        return $this->discovery->discoverAll();
    }

    /**
     * پیش‌نمایش Migrationها بدون اجرای تغییرات.
     */
    public function preview(?string $module = null): array
    {
        $this->initialize();

        if ($module !== null) {
            $module = $this->validateModule($module);

            $discovered = [
                $module => $this->discover($module),
            ];
        } else {
            $discovered = $this->discoverAll();
        }

        $result = [];

        foreach ($discovered as $moduleName => $migrations) {
            foreach ($migrations as $entry) {
                $migration = $entry['migration'];

                $existing = $this->repository->find(
                    $moduleName,
                    $entry['migration_id']
                );

                $storedChecksum = $existing['checksum'] ?? null;

                $checksumMatches = is_string($storedChecksum)
                    && hash_equals(
                        strtolower($storedChecksum),
                        strtolower($entry['checksum'])
                    );

                $result[] = [
                    'module' => $moduleName,
                    'migration_id' => $entry['migration_id'],
                    'version' => $migration->getVersion(),
                    'description' => $migration->getDescription(),
                    'checksum' => $entry['checksum'],
                    'checksum_matches' => $existing === null
                        ? null
                        : $checksumMatches,
                    'status' => $existing['status'] ?? 'not_registered',
                    'file' => $entry['file'],
                ];
            }
        }

        return $result;
    }

    /**
     * اجرای Migrationهای یک ماژول.
     */
    public function migrateModule(string $module): array
    {
        $this->initialize();

        $module = $this->validateModule($module);

        /*
         * تمام فایل‌ها قبل از شروع اجرا کشف و اعتبارسنجی می‌شوند.
         */
        $migrations = $this->discover($module);

        $results = [];

        foreach ($migrations as $entry) {
            $results[] = $this->runner->run(
                $entry['module'],
                $entry['migration'],
                $entry['checksum']
            );
        }

        return $results;
    }

    /**
     * اجرای Migrationهای تمام ماژول‌ها.
     */
    public function migrateAll(): array
    {
        $this->initialize();

        /*
         * ابتدا تمام Migrationها کشف می‌شوند.
         * خطای کشف مانع شروع هرگونه اجرا خواهد شد.
         */
        $discovered = $this->discoverAll();

        $results = [];

        foreach ($discovered as $module => $migrations) {
            foreach ($migrations as $entry) {
                $results[] = $this->runner->run(
                    $module,
                    $entry['migration'],
                    $entry['checksum']
                );
            }
        }

        return $results;
    }

    /**
     * Rollback یک Migration مشخص.
     */
    public function rollback(
        string $module,
        string $migrationId
    ): array {
        $this->initialize();

        $module = $this->validateModule($module);
        $migrationId = $this->validateMigrationId($migrationId);

        $migrations = $this->discover($module);

        foreach ($migrations as $entry) {
            if ($entry['migration_id'] !== $migrationId) {
                continue;
            }

            return $this->runner->rollback(
                $module,
                $entry['migration'],
                $entry['checksum']
            );
        }

        throw new RuntimeException(
            "Migration not found: {$module}/{$migrationId}"
        );
    }

    /**
     * آماده‌سازی Migration ناموفق یا Rollback‌شده برای Retry.
     *
     * این متد Migration را اجرا نمی‌کند.
     */
    public function prepareRetry(
        string $module,
        string $migrationId
    ): void {
        $this->initialize();

        $module = $this->validateModule($module);
        $migrationId = $this->validateMigrationId($migrationId);

        $migrations = $this->discover($module);

        foreach ($migrations as $entry) {
            if ($entry['migration_id'] !== $migrationId) {
                continue;
            }

            $this->lock->synchronized(
                function () use (
                    $module,
                    $migrationId,
                    $entry
                ): void {
                    $this->repository->prepareRetry(
                        $module,
                        $migrationId,
                        $entry['checksum']
                    );
                }
            );

            return;
        }

        throw new RuntimeException(
            "Migration not found: {$module}/{$migrationId}"
        );
    }

    /**
     * دریافت Migrationهای ثبت‌شده.
     */
    public function getMigrations(?string $module = null): array
    {
        $this->initialize();

        if ($module !== null) {
            $module = $this->validateModule($module);
        }

        return $this->repository->all($module);
    }

    /**
     * دریافت Migrationهای در انتظار.
     */
    public function getPending(?string $module = null): array
    {
        $this->initialize();

        if ($module !== null) {
            $module = $this->validateModule($module);
        }

        return $this->repository->pending($module);
    }

    /**
     * یافتن Migration ثبت‌شده.
     */
    public function find(
        string $module,
        string $migrationId
    ): ?array {
        $this->initialize();

        return $this->repository->find(
            $this->validateModule($module),
            $this->validateMigrationId($migrationId)
        );
    }

    /**
     * دریافت Repository.
     */
    public function getRepository(): MigrationRepository
    {
        return $this->repository;
    }

    /**
     * دریافت Runner.
     */
    public function getRunner(): MigrationRunner
    {
        return $this->runner;
    }

    /**
     * دریافت Discovery.
     */
    public function getDiscovery(): MigrationDiscovery
    {
        return $this->discovery;
    }

    /**
     * دریافت BaselineManager.
     */
    public function getBaselineManager(): BaselineManager
    {
        return $this->baselineManager;
    }

    /**
     * دریافت BaselineVerifier.
     */
    public function getBaselineVerifier(): BaselineVerifier
    {
        return $this->baselineVerifier;
    }

    /**
     * دریافت قفل مشترک دیتابیس.
     */
    public function getDatabaseLock(): DatabaseLock
    {
        return $this->lock;
    }

    /**
     * اعتبارسنجی نام ماژول.
     */
    private function validateModule(string $module): string
    {
        $module = strtolower(trim($module));

        if (
            !preg_match(
                '/\A[a-z][a-z0-9_-]{0,99}\z/',
                $module
            )
        ) {
            throw new RuntimeException(
                'Invalid module identifier.'
            );
        }

        return $module;
    }

    /**
     * اعتبارسنجی شناسه Migration.
     */
    private function validateMigrationId(
        string $migrationId
    ): string {
        $migrationId = trim($migrationId);

        if (
            $migrationId === ''
            || strlen($migrationId) > 190
            || !preg_match(
                '/\A[A-Za-z0-9][A-Za-z0-9._:-]*\z/',
                $migrationId
            )
        ) {
            throw new RuntimeException(
                'Invalid migration identifier.'
            );
        }

        return $migrationId;
    }
}
