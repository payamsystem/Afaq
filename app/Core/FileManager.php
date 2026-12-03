<?php
declare(strict_types=1);

final class FileManager
{
    private const MAX_SIZE = 10 * 1024 * 1024;

    private const ALLOWED_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'application/pdf',
    ];

    public static function upload(
        array $file,
        string $directory
    ): string {
        if (
            !isset($file['error'], $file['tmp_name'], $file['size'])
            || $file['error'] !== UPLOAD_ERR_OK
        ) {
            throw new RuntimeException('خطا در دریافت فایل.');
        }

        if ($file['size'] > self::MAX_SIZE) {
            throw new RuntimeException('حجم فایل بیش از حد مجاز است.');
        }

        if (!is_uploaded_file($file['tmp_name'])) {
            throw new RuntimeException('فایل ارسالی معتبر نیست.');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))
            ->file($file['tmp_name']);

        if (!in_array($mime, self::ALLOWED_TYPES, true)) {
            throw new RuntimeException('نوع فایل مجاز نیست.');
        }

        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
        };

        $base = dirname(__DIR__, 2) . '/storage/uploads';
        $target = realpath($base);

        if ($target === false) {
            if (!mkdir($base, 0750, true)) {
                throw new RuntimeException('ساخت پوشه آپلود ناموفق بود.');
            }

            $target = realpath($base);
        }

        if ($target === false) {
            throw new RuntimeException('مسیر ذخیره‌سازی معتبر نیست.');
        }

        $relative = trim($directory, '/');

        if (
            $relative !== ''
            && !preg_match('/\A[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)*\z/', $relative)
        ) {
            throw new RuntimeException('مسیر ذخیره‌سازی نامعتبر است.');
        }

        $folder = $target;

        if ($relative !== '') {
            $folder .= '/' . $relative;

            if (!is_dir($folder) && !mkdir($folder, 0750, true)) {
                throw new RuntimeException('ساخت پوشه ناموفق بود.');
            }
        }

        $filename = bin2hex(random_bytes(24)) . '.' . $extension;
        $destination = $folder . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new RuntimeException('ذخیره فایل ناموفق بود.');
        }

        return ($relative !== '' ? $relative . '/' : '') . $filename;
    }

    public static function delete(string $path): bool
    {
        if (
            $path === ''
            || str_contains($path, '..')
            || str_contains($path, '\\')
            || str_starts_with($path, '/')
        ) {
            return false;
        }

        $base = realpath(dirname(__DIR__, 2) . '/storage/uploads');

        if ($base === false) {
            return false;
        }

        $file = realpath($base . '/' . $path);

        if (
            $file === false
            || !str_starts_with($file, $base . DIRECTORY_SEPARATOR)
            || !is_file($file)
        ) {
            return false;
        }

        return unlink($file);
    }
}
