<?php
/**
 * چک کردن یادآورهای نزدیک — برای AJAX polling
 * نیاز به لاگین دارد؛ خروجی JSON
 *
 * از جدول items می‌خواند:
 *   item_type = 'task'
 *   remind_at IS NOT NULL (یادآور)
 *   is_done = 0 (انجام نشده)
 *   remind_at در ۵ دقیقه اخیر
 */
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized', 'items' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

// چک دسترسی
if (function_exists('canAccess') && !canAccess('reminders') && !isAdmin()) {
    echo json_encode(['items' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$uid = currentUserId();

try {
    $stmt = $pdo->prepare("
        SELECT id, title, content, remind_at
        FROM items
        WHERE user_id = ?
          AND item_type = 'task'
          AND remind_at IS NOT NULL
          AND is_done = 0
          AND deleted_at IS NULL
          AND remind_at <= NOW()
          AND remind_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
        ORDER BY remind_at ASC
        LIMIT 10
    ");
    $stmt->execute([$uid]);
    $data = $stmt->fetchAll();

    // نگاشت به ساختار قبلی برای سازگاری با footer.php
    $items = [];
    foreach ($data as $row) {
        $items[] = [
            'id'          => (int)$row['id'],
            'title'       => $row['title'],
            'description' => $row['content'] ?? '',
            'remind_at'   => $row['remind_at'],
        ];
    }

    echo json_encode(['items' => $items], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    error_log('reminders_check error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['items' => [], 'error' => 'server_error'], JSON_UNESCAPED_UNICODE);
}