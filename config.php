<?php
ob_start();

// ======================================================
// تنظیمات اتصال به دیتابیس
// ======================================================

// بارگذاری تنظیمات محلی دیتابیس
$localConfig = __DIR__ . '/config.local.php';

if (!file_exists($localConfig)) {
    die('Configuration file is missing.');
}

require_once $localConfig;

if (
    !defined('DB_HOST') ||
    !defined('DB_NAME') ||
    !defined('DB_USER') ||
    !defined('DB_PASS')
) {
    die('Database configuration is incomplete.');
}

// اگر DB_CHARSET در config.local.php تعریف نشده باشد
if (!defined('DB_CHARSET')) {
    define('DB_CHARSET', 'utf8mb4');
}


// ======================================================
// تنظیمات سایت
// ======================================================

define('SITE_NAME', 'دفتر کار من');
define('SITE_URL', '');
define('UPLOAD_DIR', __DIR__ . '/uploads/');
define('MAX_FILE_SIZE', 5 * 1024 * 1024); // 5 مگابایت


// ======================================================
// تنظیمات امن Session
// ======================================================

if (session_status() === PHP_SESSION_NONE) {

    $sessionCookieParams = [
        'lifetime' => 0,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax'
    ];

    session_set_cookie_params($sessionCookieParams);

    session_start();
}


// ======================================================
// اتصال به دیتابیس
// ======================================================

try {

    $dsn = "mysql:host=" . DB_HOST .
           ";dbname=" . DB_NAME .
           ";charset=" . DB_CHARSET;

  // ═══════════════════════════════════════════════════════════
// Query Counter (برای دیباگ — بعداً حذف کن)
// ═══════════════════════════════════════════════════════════
class CountingPDOStatement extends PDOStatement {
    protected function __construct() {}
    
    public function execute(?array $params = null): bool {
        $GLOBALS['__query_count'] = ($GLOBALS['__query_count'] ?? 0) + 1;
        $GLOBALS['__query_log'][] = $this->queryString;
        return parent::execute($params);
    }
}

$GLOBALS['__query_count'] = 0;
$GLOBALS['__query_log'] = [];

try {
    $dsn = "mysql:host=" . DB_HOST .
           ";dbname=" . DB_NAME .
           ";charset=" . DB_CHARSET;

    $pdo = new PDO(
        $dsn,
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STATEMENT_CLASS => [CountingPDOStatement::class],
        ]
    );
} catch (PDOException $e) {
    error_log('Database connection error: ' . $e->getMessage());
    die('خطا در اتصال به دیتابیس. لطفاً بعداً دوباره تلاش کنید.');
}

} catch (PDOException $e) {

    // در محیط Production جزئیات دیتابیس را به کاربر نشان نده
    error_log(
        'Database connection error: ' . $e->getMessage()
    );

    die('خطا در اتصال به دیتابیس. لطفاً بعداً دوباره تلاش کنید.');
}


// ======================================================
// لود کردن تاریخ شمسی
// ======================================================

require_once __DIR__ . '/includes/jdf.php';
require_once __DIR__ . '/app/Core/ModuleRegistry.php';
require_once __DIR__ . '/includes/empty_state.php';
// ======================================================
// Autoloader برای کلاس‌های معماری جدید
// ======================================================
// این به PHP می‌گه: هر کلاسی که با App\ شروع شه،
// توی پوشه‌ی app/ بگرد.
// مثلاً App\Core\Foundation\DateRange
//   → app/Core/Foundation/DateRange.php
spl_autoload_register(function ($class) {
    $prefix = 'App\\';
    if (strpos($class, $prefix) !== 0) {
        return; // کلاس‌های قدیمی (بدون App\) رو نمی‌شناسیم
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/app/' . str_replace('\\', '/', $relative) . '.php';
    if (file_exists($file)) {
        require_once $file;
    }
});

// ======================================================
// خواندن نام سایت از دیتابیس
// ======================================================

try {

    $stmt = $pdo->query(
        "SELECT setting_value
         FROM settings
         WHERE setting_key = 'site_name'
         LIMIT 1"
    );

    $db_site_name = $stmt->fetchColumn();

    if ($db_site_name) {
        $_SESSION['site_name'] = $db_site_name;
    }

} catch (Exception $e) {

    error_log(
        'Site name loading error: ' . $e->getMessage()
    );
}


// ======================================================
// توابع عمومی
// ======================================================

function siteName()
{
    return $_SESSION['site_name'] ?? SITE_NAME;
}


function isLoggedIn()
{
    return isset($_SESSION['user_id']);
}


function currentUserId()
{
    return $_SESSION['user_id'] ?? null;
}


function currentUserRole()
{
    return $_SESSION['role'] ?? 'user';
}


function isAdmin()
{
    return isLoggedIn() && currentUserRole() === 'admin';
}


function requireLogin()
{
    if (!isLoggedIn()) {
        redirect('login.php');
    }
}


function requireAdmin()
{
    requireLogin();

    if (!isAdmin()) {
        redirect('index.php');
    }
}


function redirect($url)
{
    header("Location: $url");
    exit;
}


function e($str)
{
    return htmlspecialchars(
        $str ?? '',
        ENT_QUOTES,
        'UTF-8'
    );
}


function formatDate($datetime, $withTime = false)
{
    if (!$datetime) {
        return '—';
    }

    $ts = strtotime($datetime);

    if ($withTime) {
        return jdate('Y/m/d H:i', $ts);
    }

    return jdate('Y/m/d', $ts);
}


// ======================================================
// تنظیمات سایت
// ======================================================

function getSetting($key, $default = '')
{
    global $pdo;

    static $cache = [];

    if (isset($cache[$key])) {
        return $cache[$key];
    }

    try {

        $stmt = $pdo->prepare(
            "SELECT setting_value
             FROM settings
             WHERE setting_key = ?"
        );

        $stmt->execute([$key]);

        $val = $stmt->fetchColumn();

        $cache[$key] = ($val !== false)
            ? $val
            : $default;

        return $cache[$key];

    } catch (Exception $e) {

        error_log(
            'getSetting error: ' . $e->getMessage()
        );

        return $default;
    }
}


function setSetting($key, $value)
{
    global $pdo;

    $stmt = $pdo->prepare(
        "INSERT INTO settings
            (setting_key, setting_value)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE
            setting_value = ?"
    );

    $stmt->execute([
        $key,
        $value,
        $value
    ]);
}


// ======================================================
// سیستم چندزبانه
// ======================================================

function currentLang()
{
    if (!empty($_SESSION['lang'])) {
        return $_SESSION['lang'];
    }

    if (
        isLoggedIn() &&
        !empty($_SESSION['user_lang'])
    ) {
        return $_SESSION['user_lang'];
    }

    return getSetting(
        'default_language',
        'fa'
    );
}


function currentDirection()
{
    static $dir = null;

    if ($dir !== null) {
        return $dir;
    }

    global $pdo;

    try {

        $stmt = $pdo->prepare(
            "SELECT direction
             FROM languages
             WHERE code = ?
             AND is_active = 1"
        );

        $stmt->execute([
            currentLang()
        ]);

        $dir = $stmt->fetchColumn() ?: 'rtl';

    } catch (Exception $e) {

        $dir = 'rtl';
    }

    return $dir;
}


function loadTranslations($lang = null)
{
    global $pdo;

    static $cache = [];

    $lang = $lang ?: currentLang();

    if (isset($cache[$lang])) {
        return $cache[$lang];
    }

    $trans = [];

    try {

        $stmt = $pdo->prepare(
            "SELECT trans_key, trans_value
             FROM translations
             WHERE lang_code = ?"
        );

        $stmt->execute([$lang]);

        foreach ($stmt->fetchAll() as $row) {

            $trans[$row['trans_key']]
                = $row['trans_value'];
        }

    } catch (Exception $e) {

        error_log(
            'Translation loading error: ' .
            $e->getMessage()
        );
    }

    $cache[$lang] = $trans;

    return $trans;
}


function __(
    string $key,
    string $fallback = null
): string {

    $trans = loadTranslations();

    if (isset($trans[$key])) {
        return $trans[$key];
    }

    // fallback به فارسی
    if (currentLang() !== 'fa') {

        $fa = loadTranslations('fa');

        if (isset($fa[$key])) {
            return $fa[$key];
        }
    }

    return $fallback ?? $key;
}


function setUserLanguage($langCode)
{
    global $pdo;

    $_SESSION['lang'] = $langCode;

    if (isLoggedIn()) {

        try {

            $pdo->prepare(
                "UPDATE users
                 SET language = ?
                 WHERE id = ?"
            )->execute([
                $langCode,
                currentUserId()
            ]);

            $_SESSION['user_lang'] = $langCode;

        } catch (Exception $e) {

            error_log(
                'User language update error: ' .
                $e->getMessage()
            );
        }
    }
}


// ======================================================
// دسترسی بر اساس گروه
// ======================================================

function getUserModules()
{
    static $modules = null;

    if ($modules !== null) {
        return $modules;
    }

    if (!isLoggedIn()) {
        $modules = [];
        return $modules;
    }

    if (isAdmin()) {

        $modules = [
            'todos',
            'notes',
            'reminders',
            'contacts',
            'calendar',
            'habits',
            'search',
            'backup',
            'profile',
            'settings'
        ];

        return $modules;
    }

    global $pdo;

    $uid = currentUserId();

    try {

        $stmt = $pdo->prepare(
            "SELECT DISTINCT gp.module
             FROM user_groups ug
             JOIN group_permissions gp
                 ON gp.group_id = ug.group_id
             WHERE ug.user_id = ?"
        );

        $stmt->execute([$uid]);

        $modules = $stmt->fetchAll(
            PDO::FETCH_COLUMN
        );

        /*
         * مهم:
         * اگر کاربر Permission نداشته باشد،
         * دیگر همه ماژول‌ها را باز نمی‌کنیم.
         */
        if (empty($modules)) {
            $modules = [];
        }

    } catch (Exception $e) {

        error_log(
            'Permission loading error: ' .
            $e->getMessage()
        );

        $modules = [];
    }

    return $modules;
}


function canAccess($module)
{
    if (isAdmin()) {
        return true;
    }

    return in_array(
        $module,
        getUserModules(),
        true
    );
}


function requireModule($module)
{
    requireLogin();

    if (!canAccess($module)) {
        redirect('index.php');
    }
}


// ======================================================
// CSRF
// ======================================================

function csrfToken()
{
    if (empty($_SESSION['csrf_token'])) {

        $_SESSION['csrf_token'] =
            bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}


function csrfField()
{
    return '<input type="hidden" name="csrf_token" value="' .
        e(csrfToken()) .
        '">';
}


function verifyCsrf()
{
    $token = $_POST['csrf_token'] ?? '';

    if (
        !$token ||
        empty($_SESSION['csrf_token']) ||
        !hash_equals(
            $_SESSION['csrf_token'],
            $token
        )
    ) {
        return false;
    }

    return true;
}

?>