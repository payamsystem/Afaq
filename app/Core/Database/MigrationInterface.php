<?php

declare(strict_types=1);

namespace App\Core\Database;

use PDO;

interface MigrationInterface
{
    /**
     * شناسه یکتای Migration در محدوده ماژول
     *
     * مثال: 202611230001
     */
    public function getId(): string;

    /**
     * نسخه Migration
     *
     * مثال: 1.0.0
     */
    public function getVersion(): string;

    /**
     * توضیح کوتاه درباره تغییرات Migration
     */
    public function getDescription(): string;

    /**
     * اعمال تغییرات ساختاری یا داده‌ای
     */
    public function up(PDO $pdo): void;

    /**
     * بازگرداندن تغییرات اعمال‌شده
     */
    public function down(PDO $pdo): void;
}