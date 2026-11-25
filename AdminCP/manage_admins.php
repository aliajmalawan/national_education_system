<?php
require_once '../includes/config.php';
require_once __DIR__ . '/includes/admin_guard.php';   // login check, idle timeout, CSRF protection, role and campus rules

if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}
requireAdminRole(['super_admin']);   // only the Super Admin creates and manages accounts
ensureOperationsSchema();
ensureCampusSchema();

$roles = adminRoleLabels();
$me = (int) $_SESSION['admin_id'];
$message = '';
$message_ok = true;

$campus_rows = [];
$cres = mysqli_query($conn, 'SELECT id, name, status FROM campuses ORDER BY display_order ASC, id ASC');
while ($cres && ($c = mysqli_fetch_assoc($cres))) {
    $campus_rows[(int) $c['id']] = $c;
}

/** How many active Super Admins are there, not counting $exceptId? (the last one must never be removed) */
function otherActiveSuperAdmins($exceptId) {
    global $conn;
    $stmt = mysqli_prepare($conn, "SELECT COUNT(*) FROM admin_users WHERE role = 'super_admin' AND status = 'active' AND id <> ?");
    mysqli_stmt_bind_param($stmt, 'i', $exceptId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $n);
    mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);
    return (int) $n;
}

$flash = ['saved' => 'Account saved.', 'toggled' => 'Account status updated.', 'deleted' => 'Account deleted.'];
$message = $flash[$_GET['msg'] ?? ''] ?? '';

// ---- activate / deactivate / delete (links carry the CSRF token automatically) ----
if (isset($_GET['action'], $_GET['id'])) {
    $id = (int) $_GET['id'];
    $act = (string) $_GET['action'];
    $stmt = mysqli_prepare($conn, 'SELECT id, role, status FROM admin_users WHERE id = ?');
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $target = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
    if (!$target) {
        $message = 'That account does not exist.';
        $message_ok = false;
    } elseif ($id === $me) {
        $message = 'You cannot deactivate or delete your own account. Ask another Super Admin.';
        $message_ok = false;
    } elseif ($target['role'] === 'super_admin' && $target['status'] === 'active' && otherActiveSuperAdmins($id) === 0) {
        $message = 'This is the last active Super Admin. Create or activate another Super Admin first.';
        $message_ok = false;
    } elseif ($act === 'toggle') {
        $stmt = mysqli_prepare($conn, "UPDATE admin_users SET status = IF(status = 'active', 'inactive', 'active') WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        header('Location: manage_admins.php?msg=toggled');
        exit;
    } elseif ($act === 'delete') {
        $stmt = mysqli_prepare($conn, 'DELETE FROM admin_users WHERE id = ?');
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        header('Location: manage_admins.php?msg=deleted');
        exit;
    }
}

// ---- save (add or edit) ----
$edit = null;
$show_form = isset($_GET['new']) || isset($_GET['edit']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['account_id'] ?? 0);
    $username = trim((string) ($_POST['username'] ?? ''));
    $full_name = trim((string) ($_POST['full_name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $role = (string) ($_POST['role'] ?? '');
    $campus_id = (int) ($_POST['campus_id'] ?? 0);
    $status = ($_POST['status'] ?? '') === 'inactive' ? 'inactive' : 'active';
    $password = (string) ($_POST['password'] ?? '');

    $error = '';
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
        $error = 'The username must be 3 to 50 characters: letters, numbers, dot, dash or underscore.';
    } elseif ($full_name === '' || mb_strlen($full_name) > 100) {
        $error = 'Please enter the full name.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 100) {
        $error = 'Please enter a valid email address.';
    } elseif (!isset($roles[$role])) {
        $error = 'Please choose a role.';
    } elseif ($role === 'campus_admin' && !isset($campus_rows[$campus_id])) {
        $error = 'A Campus Admin must be assigned to a campus.';
    } elseif ($id === 0 && ($problem = adminPasswordProblem($password)) !== '') {
        $error = $problem;
    } elseif ($id > 0 && $password !== '' && ($problem = adminPasswordProblem($password)) !== '') {
        $error = $problem;
    }
    if ($role !== 'campus_admin') {
        $campus_id = 0;   // only a Campus Admin is tied to a campus
    }
    if ($error === '') {
        // username and email must be unique among the OTHER accounts
        $stmt = mysqli_prepare($conn, 'SELECT username, email FROM admin_users WHERE (username = ? OR email = ?) AND id <> ?');
        mysqli_stmt_bind_param($stmt, 'ssi', $username, $email, $id);
        mysqli_stmt_execute($stmt);
        $clash = dbFetchOne($stmt);
        mysqli_stmt_close($stmt);
        if ($clash) {
            $error = strcasecmp($clash['username'], $username) === 0 ? 'That username is already taken.' : 'That email address is already used by another account.';
        }
    }
    if ($error === '' && $id > 0) {
        $stmt = mysqli_prepare($conn, 'SELECT role, status FROM admin_users WHERE id = ?');
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $before = dbFetchOne($stmt);
        mysqli_stmt_close($stmt);
        if (!$before) {
            $error = 'That account does not exist.';
        } elseif ($id === $me && ($role !== $before['role'] || $status !== 'active')) {
            $error = 'You cannot change your own role or deactivate yourself. Ask another Super Admin.';
        } elseif ($before['role'] === 'super_admin' && $before['status'] === 'active' && ($role !== 'super_admin' || $status !== 'active') && otherActiveSuperAdmins($id) === 0) {
            $error = 'This is the last active Super Admin, so its role cannot be changed or deactivated.';
        }
    }

    if ($error === '') {
        $cid = $campus_id > 0 ? $campus_id : null;
        if ($id > 0) {
            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = mysqli_prepare($conn, 'UPDATE admin_users SET username=?, full_name=?, email=?, role=?, campus_id=?, status=?, password=? WHERE id=?');
                mysqli_stmt_bind_param($stmt, 'ssssissi', $username, $full_name, $email, $role, $cid, $status, $hash, $id);
            } else {
                $stmt = mysqli_prepare($conn, 'UPDATE admin_users SET username=?, full_name=?, email=?, role=?, campus_id=?, status=? WHERE id=?');
                mysqli_stmt_bind_param($stmt, 'ssssisi', $username, $full_name, $email, $role, $cid, $status, $id);
            }
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = mysqli_prepare($conn, 'INSERT INTO admin_users (username, password, full_name, email, role, campus_id, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($stmt, 'sssssis', $username, $hash, $full_name, $email, $role, $cid, $status);
        }
        mysqli_stmt_execute($stmt);
        header('Location: manage_admins.php?msg=saved');
        exit;
    }
    $message = $error;
    $message_ok = false;
    $show_form = true;
    $edit = ['id' => $id, 'username' => $username, 'full_name' => $full_name, 'email' => $email, 'role' => $role, 'campus_id' => $campus_id, 'status' => $status];
}
if ($edit === null && !empty($_GET['edit'])) {
    $stmt = mysqli_prepare($conn, 'SELECT * FROM admin_users WHERE id = ?');
    $eid = (int) $_GET['edit'];
    mysqli_stmt_bind_param($stmt, 'i', $eid);
    mysqli_stmt_execute($stmt);
    $edit = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
}
$val = fn($k, $d = '') => htmlspecialchars((string) ($edit[$k] ?? $d));

$accounts = [];
$res = mysqli_query($conn, 'SELECT a.*, c.name AS campus_name FROM admin_users a LEFT JOIN campuses c ON c.id = a.campus_id ORDER BY FIELD(a.role, "super_admin", "admin", "campus_admin", "moderator"), a.username');
while ($res && ($r = mysqli_fetch_assoc($res))) {
    $accounts[] = $r;
}
$role_colors = ['super_admin' => '#0B2A4A', 'admin' => '#00679E', 'campus_admin' => '#9A5B00', 'moderator' => '#64748B'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>Admin Accounts - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
    <style>
        .am-form .ad-field input[type=text], .am-form .ad-field input[type=email], .am-form .ad-field input[type=password], .am-form .ad-field select { width: 100%; padding: 10px 12px; border: 1px solid #DCE6F0; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
        .am-pill { display: inline-block; padding: 4px 11px; border-radius: 8px; color: #fff; font-size: 12px; font-weight: 600; white-space: nowrap; }
        .ad-table.am-list { min-width: 860px; }
        .am-help { background: var(--light-blue); border-radius: 10px; padding: 14px 18px; margin-bottom: 20px; font-size: 14px; line-height: 1.6; color: var(--navy); }
        .am-help strong { color: var(--navy); }
    </style>
</head>
<body style="background: var(--bg-light);">
<div class="admin-shell">
<?php $active_page = 'manage_admins.php'; include 'includes/sidebar.php'; ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="main-content" role="main">
    <div class="container ad-wrap" style="padding: 30px 20px;">

        <div class="ad-head">
            <div class="ad-head-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-expanded="false" aria-controls="adminSidebar"><i class="fas fa-bars"></i></button>
                <div><h1>Admin Accounts</h1><p>Create campus administrators and decide who can do what.</p></div>
            </div>
            <div class="ad-form-actions" style="padding:0;"><a class="ad-btn primary" href="manage_admins.php?new=1"><i class="fas fa-user-plus"></i> New account</a></div>
        </div>

        <?php if ($message): ?><div class="ad-alert <?php echo $message_ok ? 'ok' : 'bad'; ?>" role="status"><i class="fas fa-<?php echo $message_ok ? 'circle-check' : 'triangle-exclamation'; ?>"></i> <?php echo htmlspecialchars($message); ?></div><?php endif; ?>

        <div class="am-help">
            <strong>Super Admin</strong>: everything, including accounts and creating or deleting campuses. &nbsp;
            <strong>Admin</strong>: all campuses, but not accounts. &nbsp;
            <strong>Campus Admin</strong>: only their own campus: its inquiries, messages, notices, students, staff and report. &nbsp;
            <strong>Moderator</strong>: the older content-only role.
        </div>

        <?php if ($show_form): ?>
        <div class="ad-panel am-form">
            <div class="ad-panel-head"><h2><i class="fas fa-user-shield"></i> <?php echo !empty($edit['id']) ? 'Edit account' : 'New account'; ?></h2><a class="ad-btn ghost" href="manage_admins.php">Cancel</a></div>
            <div class="ad-panel-body">
                <form method="POST" autocomplete="off">
                    <input type="hidden" name="account_id" value="<?php echo (int) ($edit['id'] ?? 0); ?>">
                    <div class="ad-grid c2">
                        <div class="ad-field"><label for="am_user">Username *</label><input type="text" id="am_user" name="username" required maxlength="50" autocomplete="off" value="<?php echo $val('username'); ?>"></div>
                        <div class="ad-field"><label for="am_name">Full name *</label><input type="text" id="am_name" name="full_name" required maxlength="100" value="<?php echo $val('full_name'); ?>"></div>
                        <div class="ad-field"><label for="am_email">Email *</label><input type="email" id="am_email" name="email" required maxlength="100" value="<?php echo $val('email'); ?>"></div>
                        <div class="ad-field"><label for="am_pass"><?php echo !empty($edit['id']) ? 'New password (leave empty to keep the current one)' : 'Password *'; ?></label><input type="password" id="am_pass" name="password" autocomplete="new-password" <?php echo empty($edit['id']) ? 'required' : ''; ?>><small>At least 10 characters, with a letter and a number. Share it privately; the person can change it under My Account.</small></div>
                        <div class="ad-field"><label for="am_role">Role *</label>
                            <select id="am_role" name="role" required><?php foreach ($roles as $k => $lab): ?><option value="<?php echo $k; ?>" <?php echo ($edit['role'] ?? 'campus_admin') === $k ? 'selected' : ''; ?>><?php echo htmlspecialchars($lab); ?></option><?php endforeach; ?></select></div>
                        <div class="ad-field" id="am_campus_wrap"><label for="am_campus">Campus (for a Campus Admin) *</label>
                            <select id="am_campus" name="campus_id"><option value="">Choose a campus</option><?php foreach ($campus_rows as $cid => $c): ?><option value="<?php echo (int) $cid; ?>" <?php echo (int) ($edit['campus_id'] ?? 0) === (int) $cid ? 'selected' : ''; ?>><?php echo htmlspecialchars($c['name']); ?></option><?php endforeach; ?></select>
                            <?php if (empty($campus_rows)): ?><small>No campuses yet. <a href="manage_campuses.php">Add a campus first.</a></small><?php endif; ?></div>
                        <div class="ad-field"><label for="am_status">Status</label><select id="am_status" name="status"><option value="active" <?php echo ($edit['status'] ?? 'active') === 'active' ? 'selected' : ''; ?>>Active</option><option value="inactive" <?php echo ($edit['status'] ?? '') === 'inactive' ? 'selected' : ''; ?>>Inactive (cannot log in)</option></select></div>
                    </div>
                    <div class="ad-form-actions"><button type="submit" class="ad-btn primary"><i class="fas fa-save"></i> Save account</button><a class="ad-btn ghost" href="manage_admins.php">Cancel</a></div>
                </form>
            </div>
        </div>
        <script>
        (function () {
            var role = document.getElementById('am_role'), wrap = document.getElementById('am_campus_wrap');
            function sync() { wrap.style.display = role.value === 'campus_admin' ? '' : 'none'; }
            role.addEventListener('change', sync); sync();
        })();
        </script>
        <?php endif; ?>

        <div class="ad-panel">
            <div class="ad-table-wrap">
                <table class="ad-table am-list">
                    <thead><tr><th>Account</th><th>Role</th><th>Campus</th><th>Last login</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($accounts as $r): $is_me = (int) $r['id'] === $me; ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($r['full_name']); ?></strong><?php echo $is_me ? ' <span class="muted">(you)</span>' : ''; ?><div class="muted"><?php echo htmlspecialchars($r['username']); ?> &middot; <?php echo htmlspecialchars($r['email']); ?></div></td>
                            <td><span class="am-pill" style="background: <?php echo $role_colors[$r['role']] ?? '#64748B'; ?>;"><?php echo htmlspecialchars($roles[$r['role']] ?? $r['role']); ?></span></td>
                            <td><?php echo $r['campus_name'] ? htmlspecialchars($r['campus_name']) : '<span class="muted">' . ($r['role'] === 'campus_admin' ? 'Not set' : 'All campuses') . '</span>'; ?></td>
                            <td><?php echo $r['last_login'] ? htmlspecialchars(date('d M Y, h:i A', strtotime($r['last_login']))) : '<span class="muted">Never</span>'; ?></td>
                            <td><span class="am-pill" style="background: <?php echo $r['status'] === 'active' ? '#07823D' : '#C5161D'; ?>;"><?php echo $r['status'] === 'active' ? 'Active' : 'Inactive'; ?></span></td>
                            <td><div class="ad-actions" style="flex-wrap:nowrap;max-width:none;">
                                <a class="ad-icon-btn" href="manage_admins.php?edit=<?php echo (int) $r['id']; ?>" title="Edit" aria-label="Edit <?php echo htmlspecialchars($r['username']); ?>"><i class="fas fa-pen"></i></a>
                                <?php if (!$is_me): ?>
                                <a class="ad-icon-btn" href="?action=toggle&id=<?php echo (int) $r['id']; ?>" title="<?php echo $r['status'] === 'active' ? 'Deactivate' : 'Activate'; ?>" aria-label="<?php echo $r['status'] === 'active' ? 'Deactivate' : 'Activate'; ?> <?php echo htmlspecialchars($r['username']); ?>"><i class="fas fa-<?php echo $r['status'] === 'active' ? 'user-slash' : 'user-check'; ?>"></i></a>
                                <a class="ad-icon-btn del" href="?action=delete&id=<?php echo (int) $r['id']; ?>" title="Delete" aria-label="Delete <?php echo htmlspecialchars($r['username']); ?>" onclick="return confirm('Delete this account? This cannot be undone. (To block it but keep it, use Deactivate.)')"><i class="fas fa-trash"></i></a>
                                <?php endif; ?>
                            </div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</div>
<script src="assets/admin.js?v=<?php echo assetVersion('AdminCP/assets/admin.js'); ?>"></script>
</body>
</html>
