<?php
// Behind a proxy or CDN that handles HTTPS (for example Cloudflare), the server itself sees plain HTTP and the proxy
// says so in a header. Treat the request as HTTPS then, so links, cookies and sitemaps use https://.
if (empty($_SERVER['HTTPS']) && (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || strpos($_SERVER['HTTP_CF_VISITOR'] ?? '', '"scheme":"https"') !== false)) {
    $_SERVER['HTTPS'] = 'on';
}

// Visitors never see PHP error details (file paths, queries) on the live site; they go to the error log.
// On this computer (localhost) errors stay visible to help development.
$is_local_request = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) || PHP_SAPI === 'cli';
if (!$is_local_request) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

// Session cookie: not readable by JavaScript, not sent with cross-site requests, HTTPS-only when the site uses HTTPS
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
}

// Database Configuration
// On Windows (XAMPP) "localhost" first tries IPv6 and can add ~2 seconds to every page;
// 127.0.0.1 connects straight away. Linux hosting (cPanel) keeps "localhost", its fast local socket.
// The live server keeps its own database name, user and password in includes/config.local.php.
// That file is never committed to Git, so deploying new code never overwrites it and the
// password never appears on GitHub. Copy includes/config.local.example.php to create it.
if (is_file(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}
// Defaults for this computer (XAMPP), used when config.local.php doesn't set a value
defined('DB_HOST') || define('DB_HOST', PHP_OS_FAMILY === 'Windows' ? '127.0.0.1' : 'localhost');
defined('DB_USER') || define('DB_USER', 'root');
defined('DB_PASS') || define('DB_PASS', '');
defined('DB_NAME') || define('DB_NAME', 'national_edu_sys');

// Create connection. If the database server is not running, show a short friendly page
// instead of PHP's raw error (which would reveal file paths and the database user).
$db_error = '';
// A space copied by accident at the end of the database name, user or host breaks the connection ("Incorrect database name",
// "Access denied"), and it is invisible in the file. Host, name and user can never contain spaces, so they are trimmed.
$db_attempts = [DB_PASS];
if (DB_PASS !== trim(DB_PASS)) {
    $db_attempts[] = trim(DB_PASS);     // the password as typed first; if that is refused, the same without stray spaces
}
$conn = false;
foreach ($db_attempts as $db_pass_try) {
    try {
        $conn = mysqli_connect(trim(DB_HOST), trim(DB_USER), $db_pass_try, trim(DB_NAME));
    } catch (mysqli_sql_exception $e) {
        $db_error = $e->getMessage();
        $conn = false;
    }
    if ($conn) {
        break;
    }
}
if (!$conn && $db_error === '') {
    $db_error = (string) mysqli_connect_error();
}
if (!$conn) {
    error_log('Database connection failed: ' . $db_error . (is_file(__DIR__ . '/config.local.php') ? '' : ' (includes/config.local.php does not exist on this server)'));
}

/**
 * Shown on the "We will be right back" page ONLY while the owner has created an empty file includes/debug.on on the server
 * (File Manager > New File). It lists why the database could not be reached, never the password. Delete the file afterwards.
 */
function owner_debug_box($reason) {
    $line = function ($k, $v) { return '<tr><td style="padding:3px 12px 3px 0;color:#64748B">' . htmlspecialchars($k) . '</td><td style="text-align:left"><strong>' . htmlspecialchars($v) . '</strong></td></tr>'; };
    $local = is_file(__DIR__ . '/config.local.php');
    return '<div class="hint" style="margin-top:16px;text-align:left"><strong>Site owner check (delete includes/debug.on when done)</strong>'
        . '<table style="margin-top:8px;font-size:13px">'
        . $line('PHP version', PHP_VERSION)
        . $line('mysqli extension', extension_loaded('mysqli') ? 'on' : 'MISSING')
        . $line('includes/config.local.php', $local ? 'found' : 'NOT FOUND (create it from config.local.example.php)')
        . $line('Database host', "'" . DB_HOST . "'")
        . $line('Database name', "'" . DB_NAME . "'")
        . $line('Database user', "'" . DB_USER . "'")
        . $line('Database password', DB_PASS === '' ? '(empty)' : '(' . strlen(DB_PASS) . ' characters)')
        . $line('Reason', $reason !== '' ? $reason : 'unknown')
        . '</table></div>';
}

if (!$conn) {
    http_response_code(503);
    header('Retry-After: 120');
    $on_this_computer = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>Temporarily unavailable</title>'
        . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#F8FAFC;color:#0B2A4A;font-family:Segoe UI,Arial,sans-serif;text-align:center;padding:24px}'
        . '.box{max-width:520px}h1{color:#001C3E;font-size: 28px;margin:0 0 12px}p{line-height:1.7;color:#64748B;margin:0 0 12px}'
        . '.hint{background:#E6F4FF;border:1px solid #DCE6F0;border-radius:10px;padding:14px 16px;font-size: 14px;color:#0B2A4A}</style></head><body><div class="box">'
        . '<h1>We will be right back</h1>'
        . '<p>The website is temporarily unavailable. Please try again in a few minutes.</p>'
        . (is_file(__DIR__ . '/debug.on') ? owner_debug_box($db_error) : '')
        . ($on_this_computer ? '<p class="hint"><strong>For the site owner:</strong> the MySQL database is not running. Open the XAMPP Control Panel, press <strong>Start</strong> next to MySQL, then refresh this page.</p>' : '')
        . '</div></body></html>';
    exit;
}

// Set charset to UTF-8
mysqli_set_charset($conn, "utf8mb4");

// Site Configuration
define('SITE_NAME', 'National Education System');
// Full address of the site root, worked out from the address it is opened on (https://nationaleducationsystem.com/ on the live
// domain, http://localhost/national_education_system/ on this computer). includes/config.local.php may define SITE_URL to fix it.
if (!defined('SITE_URL')) {
    $site_host = preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $_SERVER['HTTP_HOST'] ?? '') ? $_SERVER['HTTP_HOST'] : 'localhost';
    $site_docroot = rtrim(str_replace('\\', '/', (string) realpath($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
    $site_root = str_replace('\\', '/', (string) realpath(dirname(__DIR__)));
    $site_path = ($site_docroot !== '' && strpos($site_root, $site_docroot) === 0) ? substr($site_root, strlen($site_docroot)) : '';
    define('SITE_URL', ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . $site_host . $site_path . '/');
}
define('ADMIN_EMAIL', 'hr.nes.edu@gmail.com');

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Database compatibility helpers (work with or without the mysqlnd driver)
require_once __DIR__ . '/db_compat.php';

// Include settings helper functions
require_once __DIR__ . '/settings_helper.php';

// Include theme helper functions
require_once __DIR__ . '/theme_helper.php';

// Spam protection and server-side checks for the public forms
require_once __DIR__ . '/form_helper.php';

// Multi-campus directory (campuses.php, campus.php)
require_once __DIR__ . '/campus_helper.php';

// Online admission inquiries (admission.php, track-inquiry.php, AdminCP > Admissions)
require_once __DIR__ . '/admission_helper.php';

// Notices & circulars (notices.php, notice.php, AdminCP > Notices)
require_once __DIR__ . '/notice_helper.php';

// Contact page and messages (contact.php, AdminCP > Contact Messages)
require_once __DIR__ . '/contact_helper.php';

// Campus administrators, student and staff records (AdminCP)
require_once __DIR__ . '/operations_helper.php';

// Bulk import and export of students, parents, teachers and staff (AdminCP > Import / Export)
require_once __DIR__ . '/xlsx_helper.php';
require_once __DIR__ . '/import_helper.php';
?>