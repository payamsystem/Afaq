<?php
declare(strict_types=1);

final class Validator
{
    private array $errors = [];

    public function required(string $field, mixed $value): self
    {
        if (!self::isFilled($value)) {
            $this->errors[$field][] = 'این فیلد الزامی است.';
        }

        return $this;
    }

    public function email(string $field, string $value): self
    {
        if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $this->errors[$field][] = 'ایمیل معتبر نیست.';
        }

        return $this;
    }

    public function minLength(
        string $field,
        string $value,
        int $min
    ): self {
        if (mb_strlen(trim($value), 'UTF-8') < $min) {
            $this->errors[$field][] = "حداقل {$min} کاراکتر لازم است.";
        }

        return $this;
    }

    public function maxLength(
        string $field,
        string $value,
        int $max
    ): self {
        if (mb_strlen(trim($value), 'UTF-8') > $max) {
            $this->errors[$field][] = "حداکثر {$max} کاراکتر مجاز است.";
        }

        return $this;
    }

    public function integer(string $field, mixed $value): self
    {
        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            $this->errors[$field][] = 'عدد صحیح معتبر نیست.';
        }

        return $this;
    }

    public function oneOf(
        string $field,
        mixed $value,
        array $allowed
    ): self {
        if (!in_array($value, $allowed, true)) {
            $this->errors[$field][] = 'مقدار انتخاب‌شده معتبر نیست.';
        }

        return $this;
    }

    public function confirmed(
        string $field,
        mixed $value,
        mixed $confirmation
    ): self {
        if ($value !== $confirmation) {
            $this->errors[$field][] = 'مقادیر واردشده یکسان نیستند.';
        }

        return $this;
    }

    public function isValid(): bool
    {
        return empty($this->errors);
    }

    public function errors(): array
    {
        return $this->errors;
    }

    private static function isFilled(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        return !is_string($value) || trim($value) !== '';
    }
}
