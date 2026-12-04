<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();

$userId = (int) currentUserId();
$itemId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$itemId || $itemId < 1 || $userId < 1) {
    http_response_code(404);
    exit('فایل پیدا نشد.');
}

$stmt = $pdo->prepare(
    "SELECT attachment, title
     FROM items
     WHERE id = ? AND user_id = ? AND item_type = 'note' AND deleted_at IS NULL
     LIMIT 1"
);
$stmt->execute([$itemId, $userId]);
$item = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$item || empty($item['attachment'])) {
    http_response_code(404);
    exit('فایل پیدا نشد.');
}

$uploadRoot = realpath(UPLOAD_DIR);
$storedName = basename((string) $item['attachment']);
if ($uploadRoot === false || $storedName === '' || $storedName !== (string) $item['attachment']) {
    http_response_code(404);
    exit('فایل پیدا نشد.');
}

$filePath = realpath($uploadRoot . DIRECTORY_SEPARATOR . $storedName);
if (
    $filePath === false ||
    !is_file($filePath) ||
    !is_readable($filePath) ||
    dirname($filePath) !== $uploadRoot
) {
    http_response_code(404);
    exit('فایل پیدا نشد.');
}

$mimeType = 'application/octet-stream';
if (class_exists(finfo::class)) {
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detected = $finfo->file($filePath);
    if (is_string($detected) && $detected !== '') {
        $mimeType = $detected;
    }
}

// Always download user attachments; never render uploaded content as active page content.
$downloadName = preg_replace('/[^A-Za-z0-9._-]/', '_', $storedName) ?: 'attachment';
header('Content-Type: ' . $mimeType);
header('Content-Length: ' . (string) filesize($filePath));
header('Content-Disposition: attachment; filename="' . $downloadName . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
readfile($filePath);
exit;
