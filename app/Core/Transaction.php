<?php
declare(strict_types=1);

final class Transaction
{
    public static function run(callable $callback): mixed
    {
        $pdo = Database::connection();

        $pdo->beginTransaction();

        try {
            $result = $callback($pdo);
            $pdo->commit();

            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            Logger::error('Database transaction failed', [
                'exception' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
