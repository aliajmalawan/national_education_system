<?php
/**
 * Shared protection for every admin page (included right after config.php).
 *
 *  - Only a logged-in admin gets past this point; everyone else goes to the login page.
 *  - An admin who has been idle for 2 hours is logged out.
 *  - CSRF protection: every form post and every link that changes something
 *    (delete, toggle, approve...) must carry this session's secret token, so
 *    another website can't make a logged-in admin's browser change data.
 *    The token is added to the page's forms and action links automatically.
 *  - The admin pages can't be framed by other sites or stored in shared caches.
 */

const ADMIN_IDLE_LIMIT = 7200;  // seconds (2 hours)

// The only screens a Campus Administrator may open. Everything else is refused (default deny), so a new admin page
// is never reachable by a campus account by accident.
const ADMIN_CAMPUS_PAGES = ['manage_admissions.php', 'view_inquiry.php', 'manage_contacts.php', 'manage_notices.php', 'manage_campuses.php', 'manage_students.php', 'manage_staff.php', 'manage_news.php', 'reports.php', 'data_management.php', 'account.php', 'logout.php'];

// GET parameters that change data rather than just show it
const ADMIN_ACTION_PARAMS = ['action', 'delete', 'delete_detail', 'delete_id', 'toggle', 'toggle_status'];

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: login.php');
    exit;
}

// Idle timeout
$now = time();
if (!empty($_SESSION['admin_last_seen']) && $now - (int) $_SESSION['admin_last_seen'] > ADMIN_IDLE_LIMIT) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php?expired=1');
    exit;
}
$_SESSION['admin_last_seen'] = $now;

// ---- who is this, right now? ----
// The account is read again on every request, so deactivating an account, changing its role or moving it to
// another campus takes effect immediately - not at the next login.
ensureOperationsSchema();
$guard_id = (int) ($_SESSION['admin_id'] ?? 0);
$guard_stmt = mysqli_prepare($conn, 'SELECT role, status, campus_id, full_name FROM admin_users WHERE id = ?');
mysqli_stmt_bind_param($guard_stmt, 'i', $guard_id);
mysqli_stmt_execute($guard_stmt);
$guard_acct = dbFetchOne($guard_stmt);
mysqli_stmt_close($guard_stmt);
if (!$guard_acct || $guard_acct['status'] !== 'active') {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php?expired=1');
    exit;
}
$_SESSION['admin_role'] = $guard_acct['role'];
$_SESSION['admin_campus_id'] = (int) $guard_acct['campus_id'];
$_SESSION['admin_name'] = $guard_acct['full_name'];

if ($guard_acct['role'] === 'campus_admin') {
    $guard_campus = mysqli_prepare($conn, 'SELECT COUNT(*) FROM campuses WHERE id = ?');
    $guard_cid = (int) $guard_acct['campus_id'];
    mysqli_stmt_bind_param($guard_campus, 'i', $guard_cid);
    mysqli_stmt_execute($guard_campus);
    mysqli_stmt_bind_result($guard_campus, $guard_campus_exists);
    mysqli_stmt_fetch($guard_campus);
    mysqli_stmt_close($guard_campus);
    if (!$guard_campus_exists) {
        $_SESSION = [];
        session_destroy();
        header('Location: login.php?expired=1');
        exit;
    }
    $guard_page = basename($_SERVER['SCRIPT_NAME']);
    if ($guard_page === 'dashboard.php' || $guard_page === 'index.php') {
        header('Location: reports.php');   // a campus account has its own start page: its campus report
        exit;
    }
    if (!in_array($guard_page, ADMIN_CAMPUS_PAGES, true)) {
        adminDeny('Campus administrators can open only the screens for their own campus.');
    }
}

if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}

/** Role of the logged-in admin: super_admin, admin or moderator (older sessions without a role count as admin). */
function adminRole() {
    return $_SESSION['admin_role'] ?? 'admin';
}

/** True for a Campus Administrator: every list and every save must then be limited to their own campus. */
function adminIsScoped() {
    return adminRole() === 'campus_admin';
}

/** The campus a Campus Administrator belongs to (0 for every other role = not restricted). */
function adminCampusId() {
    return adminIsScoped() ? (int) ($_SESSION['admin_campus_id'] ?? 0) : 0;
}

/** May the logged-in admin see or change records of this campus? */
function adminCanAccessCampus($campusId) {
    return !adminIsScoped() || (int) $campusId === adminCampusId();
}

/** SQL piece " AND <column> = <own campus>" for a Campus Administrator, an empty string for everyone else. */
function adminScopeSql($column) {
    return adminIsScoped() ? " AND $column = " . adminCampusId() : '';
}

/** Stops the page with a "no access" message (HTTP 403). */
function adminDeny($text = 'This section is for the Super Admin. Please ask the Super Admin if you need a change made.') {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Not allowed</title>'
        . '<style>body{font-family:Segoe UI,Arial,sans-serif;background:#F8FAFC;color:#0B2A4A;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0;padding:24px;text-align:center}'
        . '.box{max-width:460px}h1{color:#001C3E;font-size:24px}a{color:#001C3E;font-weight:600}</style></head><body><main class="box">'
        . '<h1>You do not have access to this page</h1><p>' . htmlspecialchars($text) . '</p>'
        . '<p><a href="' . (adminIsScoped() ? 'reports.php' : 'dashboard.php') . '">Back to the start page</a></p></main></body></html>';
    exit;
}

/** Stops the page with a clear message unless the logged-in admin has one of the given roles. */
function requireAdminRole(array $roles) {
    if (in_array(adminRole(), $roles, true)) {
        return;
    }
    adminDeny();
}

/** This session's CSRF token (for pages that build forms or links in JavaScript). */
function adminCsrfToken() {
    return $_SESSION['admin_csrf'];
}

// Reject a post or action link without the right token
$needs_token = $_SERVER['REQUEST_METHOD'] === 'POST'
    || count(array_intersect(array_keys($_GET), ADMIN_ACTION_PARAMS)) > 0;
if ($needs_token) {
    $sent = (string) ($_POST['csrf_token'] ?? $_GET['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['admin_csrf'], $sent)) {
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Request blocked</title>'
            . '<style>body{font-family:Segoe UI,Arial,sans-serif;background:#F8FAFC;color:#0B2A4A;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0;padding:24px;text-align:center}'
            . '.box{max-width:460px}h1{color:#001C3E;font-size:24px}a{color:#001C3E;font-weight:600}</style></head><body><div class="box">'
            . '<h1>This action was blocked</h1><p>For your safety the change was not made, because the request did not come from an admin page opened in this session (or the page was open too long).</p>'
            . '<p><a href="' . htmlspecialchars(basename($_SERVER['SCRIPT_NAME'])) . '">Reload the page</a> and try again.</p></div></body></html>';
        exit;
    }
}

// Admin pages are never stored in shared caches (framing is blocked site-wide in .htaccess)
header('Cache-Control: no-store, private');
header('Referrer-Policy: same-origin');

// Add the token to every POST form and every action link on the page
ob_start(function ($html) {
    $token = htmlspecialchars($_SESSION['admin_csrf'] ?? '', ENT_QUOTES);
    if ($token === '') {
        return $html;
    }
    $html = preg_replace(
        '~(<form\b[^>]*\bmethod\s*=\s*["\']?post["\']?[^>]*>)~i',
        '$1<input type="hidden" name="csrf_token" value="' . $token . '">',
        $html
    );
    $params = implode('|', ADMIN_ACTION_PARAMS);
    return preg_replace_callback(
        '~\bhref=(["\'])([^"\']*\?[^"\']*\b(?:' . $params . ')=[^"\']*)\1~i',
        function ($m) use ($token) {
            if (strpos($m[2], 'csrf_token=') !== false) {
                return $m[0];
            }
            [$url, $hash] = array_pad(explode('#', $m[2], 2), 2, null);
            return 'href=' . $m[1] . $url . '&amp;csrf_token=' . $token . ($hash !== null ? '#' . $hash : '') . $m[1];
        },
        $html
    );
});
