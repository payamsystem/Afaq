<?php

declare(strict_types=1);

namespace App\Core\Modules;
use InvalidArgumentException;
use JsonException;

final class ModuleManifest
{
    private function __construct(
        private readonly array $data,
        private readonly string $path
    ) {
    }

    public static function load(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException(
                "Module manifest not found or unreadable: {$path}"
            );
        }

        try {
            $json = file_get_contents($path);

            if ($json === false) {
                throw new InvalidArgumentException(
                    "Unable to read module manifest: {$path}"
                );
            }

            $data = json_decode(
                $json,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            throw new InvalidArgumentException(
                "Invalid JSON in module manifest: {$e->getMessage()}",
                0,
                $e
            );
        }

        if (!is_array($data)) {
            throw new InvalidArgumentException(
                'Module manifest must contain a JSON object.'
            );
        }

        self::validate($data);

        return new self($data, $path);
    }

    private static function validate(array $data): void
    {
        $required = [
            'manifest_version',
            'id',
            'name',
            'version',
            'type',
        ];

        foreach ($required as $field) {
            if (
                !array_key_exists($field, $data) ||
                !is_string($data[$field]) ||
                trim($data[$field]) === ''
            ) {
                throw new InvalidArgumentException(
                    "Missing or invalid manifest field: {$field}"
                );
            }
        }

        if (!preg_match('/^[a-z][a-z0-9_-]*$/', $data['id'])) {
            throw new InvalidArgumentException(
                'Invalid module ID: ' . $data['id']
            );
        }

        if (!preg_match(
            '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/',
            $data['version']
        )) {
            throw new InvalidArgumentException(
                'Invalid module version.'
            );
        }

        if ($data['type'] !== 'module') {
            throw new InvalidArgumentException(
                'Unsupported module type.'
            );
        }

        $arrayFields = [
            'dependencies',
            'capabilities',
            'permissions',
        ];

        foreach ($arrayFields as $field) {
            if (isset($data[$field]) && !is_array($data[$field])) {
                throw new InvalidArgumentException(
                    "Manifest field must be an array: {$field}"
                );
            }
        }

        foreach (['compatibility', 'providers', 'frontend', 'database', 'settings'] as $field) {
            if (isset($data[$field]) && !is_array($data[$field])) {
                throw new InvalidArgumentException(
                    "Manifest field must be an object: {$field}"
                );
            }
        }

        if (isset($data['dependencies'])) {
            foreach ($data['dependencies'] as $dependency) {
                if (
                    !is_string($dependency) ||
                    !preg_match('/^[a-z][a-z0-9_-]*$/', $dependency)
                ) {
                    throw new InvalidArgumentException(
                        'Invalid module dependency.'
                    );
                }
            }
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function id(): string
    {
        return $this->data['id'];
    }

    public function name(): string
    {
        return $this->data['name'];
    }

    public function version(): string
    {
        return $this->data['version'];
    }

    public function dependencies(): array
    {
        return $this->data['dependencies'] ?? [];
    }

    public function capabilities(): array
    {
        return $this->data['capabilities'] ?? [];
    }

    public function permissions(): array
    {
        return $this->data['permissions'] ?? [];
    }

    public function providers(): array
    {
        return $this->data['providers'] ?? [];
    }

    public function all(): array
    {
        return $this->data;
    }

    public function path(): string
    {
        return $this->path;
    }
}
