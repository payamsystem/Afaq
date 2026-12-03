<?php
declare(strict_types=1);

final class PasswordPolicy
{
    public static function validate(string $password): array
    {
        $errors = [];

        if (strlen($password) < 12) {
            $errors[] = 'رمز عبور باید حداقل ۱۲ کاراکتر باشد.';
        }

        if (!preg_match('/[A-Z]/', $password)) {
            $errors[] = 'حداقل یک حرف بزرگ انگلیسی لازم است.';
        }

        if (!preg_match('/[a-z]/', $password)) {
            $errors[] = 'حداقل یک حرف کوچک انگلیسی لازم است.';
        }

        if (!preg_match('/[0-9]/', $password)) {
            $errors[] = 'حداقل یک عدد لازم است.';
        }

        if (!preg_match('/[^A-Za-z0-9]/', $password)) {
            $errors[] = 'حداقل یک نماد خاص لازم است.';
        }

        return $errors;
    }

    public static function isValid(string $password): bool
    {
        return self::validate($password) === [];
    }
}
