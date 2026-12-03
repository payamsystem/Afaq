<?php
declare(strict_types=1);

final class Database
{
    public static function connection(): PDO
    {
        global $pdo;

        if (!$pdo instanceof PDO) {
            throw new RuntimeException('Database connection is not initialized.');
        }

        return $pdo;
    }

    public static function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::connection()->prepare($sql);
        $stmt->execute($params);

        return $stmt;
    }

    public static function fetch(string $sql, array $params = []): ?array
    {
        $result = self::query($sql, $params)->fetch();

        return $result === false ? null : $result;
    }

    public static function fetchAll(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll();
    }

    public static function lastInsertId(): string
    {
        return self::connection()->lastInsertId();
    }
}