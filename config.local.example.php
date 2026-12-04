<?php
/**
 * Local deployment configuration example.
 *
 * Copy this file to config.local.php on the server, or place the file
 * outside the web root and set APP_CONFIG_FILE to its absolute path.
 * Never commit real credentials.
 */

define('DB_HOST', 'localhost');
define('DB_NAME', 'your_database_name');
define('DB_USER', 'your_database_user');
define('DB_PASS', 'replace_with_a_unique_database_password');
define('DB_CHARSET', 'utf8mb4');

define('APP_ENV', 'production');
define('APP_DEBUG', false);

// Canonical public HTTPS URL, required for registration/password recovery.
// Example: https://example.com
if (!defined('SITE_URL')) {
    define('SITE_URL', 'https://example.com');
}
