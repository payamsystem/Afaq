<?php
declare(strict_types=1);

namespace App\Core\Database;

use RuntimeException;
use Throwable;

final class MigrationDiscovery
{
    private readonly string $projectRoot;

    public function __construct(?string $projectRoot = null)
    {
        $root = $projectRoot ?? dirname(__DIR__, 3);
        $realRoot = realpath($root);

        if ($realRoot === false || !is_dir($realRoot)) {
            throw new RuntimeException(
                'مسیر ریشه پروژه معتبر نیست.'
            );
        }

        $this->projectRoot = rtrim(
            $realRoot,
            DIRECTORY_SEPARATOR
        );
    }

    /**
     * کشف Migrationهای یک ماژول.
     *
     * خروجی هر Migration:
     * module, migration_id, migration, checksum, file
     */
    public function discover(string $module): array
    {
        $module = $this->validateModule($module);
        $directory = $this->getMigrationDirectory($module);

        if (!is_dir($directory)) {
            return [];
        }

        $realDirectory = realpath($directory);

        if (
            $realDirectory === false
            || !is_dir($realDirectory)
            || !is_readable($realDirectory)
        ) {
            throw new RuntimeException(
                "مسیر Migrationهای {$module} قابل دسترسی نیست."
            );
        }

        $files = glob(
            $realDirectory . DIRECTORY_SEPARATOR . '*.php'
        );

        if ($files === false) {
            throw new RuntimeException(
                "خواندن مسیر Migrationهای {$module} ناموفق بود."
            );
        }

        sort($files, SORT_STRING);

        $migrations = [];
        $ids = [];

        foreach ($files as $file) {
            $entry = $this->loadMigrationFile($file);

            $id = $entry['migration_id'];

            if (isset($ids[$id])) {
                throw new RuntimeException(
                    "شناسه Migration تکراری در ماژول {$module}: {$id}"
                );
            }

            $ids[$id] = true;

            $migrations[] = [
                'module' => $module,
                'migration_id' => $id,
                'migration' => $entry['migration'],
                'checksum' => $entry['checksum'],
                'file' => $entry['file'],
            ];
        }

        return $migrations;
    }

    /**
     * کشف Migrationهای Core و تمام ماژول‌ها.
     */
    public function discoverAll(): array
    {
        $result = [
            'core' => $this->discover('core'),
        ];

        $modulesDirectory = $this->projectRoot
            . DIRECTORY_SEPARATOR . 'app'
            . DIRECTORY_SEPARATOR . 'Modules';

        if (!is_dir($modulesDirectory)) {
            return $result;
        }

        $realModulesDirectory = realpath($modulesDirectory);

        if (
            $realModulesDirectory === false
            || !is_dir($realModulesDirectory)
            || !is_readable($realModulesDirectory)
        ) {
            throw new RuntimeException(
                'مسیر پوشه ماژول‌ها قابل دسترسی نیست.'
            );
        }

        $directories = glob(
            $realModulesDirectory . DIRECTORY_SEPARATOR . '*',
            GLOB_ONLYDIR
        );

        if ($directories === false) {
            throw new RuntimeException(
                'خواندن پوشه ماژول‌ها ناموفق بود.'
            );
        }

        sort($directories, SORT_STRING);

        foreach ($directories as $directory) {
            $module = $this->validateModule(
                basename($directory)
            );

            if (array_key_exists($module, $result)) {
                throw new RuntimeException(
                    "نام ماژول تکراری است: {$module}"
                );
            }

            $result[$module] = $this->discover($module);
        }

        return $result;
    }

    /**
     * بارگذاری امن‌تر و اعتبارسنجی یک فایل Migration.
     *
     * قرارداد فایل:
     * return new SomeMigration();
     */
    private function loadMigrationFile(string $file): array
    {
        $baseName = basename($file);

        if (
            !preg_match(
                '/^[0-9]{4,}_[a-zA-Z0-9_-]+\.php$/',
                $baseName
            )
        ) {
            throw new RuntimeException(
                "نام فایل Migration نامعتبر است: {$baseName}"
            );
        }

        if (is_link($file)) {
            throw new RuntimeException(
                "فایل Migration نباید symlink باشد: {$file}"
            );
        }

        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException(
                "فایل Migration قابل خواندن نیست: {$file}"
            );
        }

        $realFile = realpath($file);

        if ($realFile === false || !is_file($realFile)) {
            throw new RuntimeException(
                "مسیر واقعی فایل Migration معتبر نیست: {$file}"
            );
        }

        $expectedDirectory = realpath(dirname($file));

        if (
            $expectedDirectory === false
            || dirname($realFile) !== $expectedDirectory
        ) {
            throw new RuntimeException(
                "فایل Migration خارج از مسیر مجاز قرار دارد: {$file}"
            );
        }

        $checksumBefore = hash_file('sha256', $realFile);

        if (!is_string($checksumBefore)) {
            throw new RuntimeException(
                "محاسبه checksum ناموفق بود: {$realFile}"
            );
        }

        try {
            $migration = (static function (string $path) {
                return require $path;
            })($realFile);
        } catch (Throwable $exception) {
            throw new RuntimeException(
                "بارگذاری فایل Migration ناموفق بود: {$realFile}",
                0,
                $exception
            );
        }

        $checksumAfter = hash_file('sha256', $realFile);

        if (
            !is_string($checksumAfter)
            || !hash_equals($checksumBefore, $checksumAfter)
        ) {
            throw new RuntimeException(
                "فایل Migration هنگام بارگذاری تغییر کرده است: {$realFile}"
            );
        }

        if (!$migration instanceof MigrationInterface) {
            throw new RuntimeException(
                'فایل Migration باید یک نمونه از '
                . 'MigrationInterface را return کند: '
                . $realFile
            );
        }

        try {
            $id = trim($migration->getId());
            $version = trim($migration->getVersion());
            $description = trim($migration->getDescription());
        } catch (Throwable $exception) {
            throw new RuntimeException(
                "خواندن مشخصات Migration ناموفق بود: {$realFile}",
                0,
                $exception
            );
        }

        if (
            $id === ''
            || strlen($id) > 190
            || !preg_match(
                '/^[A-Za-z0-9][A-Za-z0-9._:-]*$/',
                $id
            )
        ) {
            throw new RuntimeException(
                "شناسه Migration نامعتبر است: {$realFile}"
            );
        }

        if (
            $version === ''
            || strlen($version) > 50
            || !preg_match(
                '/^[A-Za-z0-9][A-Za-z0-9._+-]*$/',
                $version
            )
        ) {
            throw new RuntimeException(
                "نسخه Migration نامعتبر است: {$realFile}"
            );
        }

        if (
            $description === ''
            || strlen($description) > 255
        ) {
            throw new RuntimeException(
                "توضیحات Migration نامعتبر است: {$realFile}"
            );
        }

        return [
            'migration' => $migration,
            'migration_id' => $id,
            'checksum' => $checksumAfter,
            'file' => $realFile,
        ];
    }

    /**
     * تعیین مسیر Migrationهای یک ماژول.
     */
    private function getMigrationDirectory(string $module): string
    {
        if ($module === 'core') {
            return $this->projectRoot
                . DIRECTORY_SEPARATOR . 'app'
                . DIRECTORY_SEPARATOR . 'Core'
                . DIRECTORY_SEPARATOR . 'Database'
                . DIRECTORY_SEPARATOR . 'Migrations';
        }

        $modulesRoot = $this->projectRoot
            . DIRECTORY_SEPARATOR . 'app'
            . DIRECTORY_SEPARATOR . 'Modules';

        if (!is_dir($modulesRoot)) {
            return $modulesRoot
                . DIRECTORY_SEPARATOR . $module
                . DIRECTORY_SEPARATOR . 'Database'
                . DIRECTORY_SEPARATOR . 'Migrations';
        }

        $entries = glob(
            $modulesRoot . DIRECTORY_SEPARATOR . '*',
            GLOB_ONLYDIR
        );

        if ($entries === false) {
            throw new RuntimeException(
                'خواندن مسیر ماژول‌ها ناموفق بود.'
            );
        }

        foreach ($entries as $entry) {
            if (
                strtolower(basename($entry)) !== $module
            ) {
                continue;
            }

            return $entry
                . DIRECTORY_SEPARATOR . 'Database'
                . DIRECTORY_SEPARATOR . 'Migrations';
        }

        return $modulesRoot
            . DIRECTORY_SEPARATOR . $module
            . DIRECTORY_SEPARATOR . 'Database'
            . DIRECTORY_SEPARATOR . 'Migrations';
    }

    /**
     * اعتبارسنجی شناسه ماژول.
     */
    private function validateModule(string $module): string
    {
        $module = strtolower(trim($module));

        if (
            !preg_match(
                '/^[a-z][a-z0-9_-]{0,99}$/',
                $module
            )
        ) {
            throw new RuntimeException(
                'شناسه ماژول نامعتبر است.'
            );
        }

        return $module;
    }
}
