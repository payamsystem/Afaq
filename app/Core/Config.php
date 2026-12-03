<?php
declare(strict_types=1);

final class Config
{
    private static array $values = [];

    public static function load(): void
    {
        self::$values = [
            'app_name' => 'FCS',
            'app_env' => 'production',
            'debug' => false,
            'timezone' => 'Asia/Tehran',
            'locale' => 'fa_IR',
            'default_currency' => 'IRR',
            'session_lifetime' => 7200,
        ];
    }

    public static function get(
        string $key,
        mixed $default = null
    ): mixed {
        return self::$values[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        self::$values[$key] = $value;
    }

    public static function all(): array
    {
        return self::$values;
    }
}
