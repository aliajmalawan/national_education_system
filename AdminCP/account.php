<?php
require_once '../includes/config.php';
require_once __DIR__ . '/includes/admin_guard.php';   // login check, idle timeout, CSRF protection, role and campus rules

if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}
$me = (int) $_SESSION['admin_id'];
$message = '';
$message_ok = true;
$which = '';

$stmt = mysqli_prepare($conn, 'SELECT a.*, c.name AS campus_name FROM admin_users a LEFT JOIN campuses c ON c.id = a.campus_id WHERE a.id = ?');
mysqli_stmt_bind_param($stmt, 'i', $me);
mysqli_stmt_execute($stmt);
$account = dbFetchOne($stmt);
mysqli_stmt_close($stmt);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $which = (string) ($_POST['form'] ?? '');
    if ($which === 'password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $again = (string) ($_POST['confirm_password'] ?? '');
        if (!password_verify($current, $account['password'])) {
            $message = 'The current password is not correct.';
            $message_ok = false;
        } elseif ($new !== $again) {
            $message = 'The two new passwords do not match.';
            $message_ok = false;
        } elseif (($problem = adminPasswordProblem($new)) !== '') {
            $message = $problem;
            $message_ok = false;
        } elseif (password_verify($new, $account['password'])) {
            $message = 'Please choose a password you have not used before.';
            $message_ok = false;
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $up = mysqli_prepare($conn, 'UPDATE admin_users SET password = ? WHERE id = ?');
            mysqli_stmt_bind_param($up, 'si', $hash, $me);
            mysqli_stmt_execute($up);
            session_regenerate_id(true);   // a fresh session id after a password change
            $message = 'Your password was changed.';
        }
    } elseif ($which === 'profile') {
        $name = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 100) {
            $message = 'Please enter your name and a valid email address.';
            $message_ok = false;
        } else {
            $clash = mysqli_prepare($conn, 'SELECT COUNT(*) FROM admin_users WHERE email = ? AND id <> ?');
            mysqli_stmt_bind_param($clash, 'si', $email, $me);
            mysqli_stmt_execute($clash);
            mysqli_stmt_bind_result($clash, $n);
            mysqli_stmt_fetch($clash);
            mysqli_stmt_close($clash);
            if ($n > 0) {
                $message = 'That email address is used by another account.';
                $message_ok = false;
            } else {
                $up = mysqli_prepare($conn, 'UPDATE admin_users SET full_name = ?, email = ? WHERE id = ?');
                mysqli_stmt_bind_param($up, 'ssi', $name, $email, $me);
                mysqli_stmt_execute($up);
                $account['full_name'] = $name;
                $account['email'] = $email;
                $_SESSION['admin_name'] = $name;
                $message = 'Your details were saved.';
            }
        }
    }
}
$roles = adminRoleLabels();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>My Account - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
    <style>
        .acc-form .ad-field input { width: 100%; padding: 10px 12px; border: 1px solid #DCE6F0; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
        .acc-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 24px; align-items: start; }
        @media (max-width: 900px) { .acc-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body style="background: var(--bg-light);">
<div class="admin-shell">
<?php $active_page = 'account.php'; include 'includes/sidebar.php'; ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="main-content" role="main">
    <div class="container ad-wrap" style="padding: 30px 20px;">
        <div class="ad-head">
            <div class="ad-head-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-expanded="false" aria-controls="adminSidebar"><i class="fas fa-bars"></i></button>
                <div><h1>My Account</h1><p><?php echo htmlspecialchars($account['username']); ?> &middot; <?php echo htmlspecialchars($roles[$account['role']] ?? $account['role']); ?><?php echo $account['campus_name'] ? ' &middot; ' . htmlspecialchars($account['campus_name']) : ''; ?></p></div>
            </div>
        </div>
        <?php if ($message): ?><div class="ad-alert <?php echo $message_ok ? 'ok' : 'bad'; ?>" role="status"><i class="fas fa-<?php echo $message_ok ? 'circle-check' : 'triangle-exclamation'; ?>"></i> <?php echo htmlspecialchars($message); ?></div><?php endif; ?>
        <div class="acc-grid acc-form">
            <div class="ad-panel">
                <div class="ad-panel-head"><h2><i class="fas fa-key"></i> Change password</h2></div>
                <div class="ad-panel-body">
                    <form method="POST" autocomplete="off">
                        <input type="hidden" name="form" value="password">
                        <div class="ad-field" style="margin-bottom:14px;"><label for="cp">Current password</label><input type="password" id="cp" name="current_password" required autocomplete="current-password"></div>
                        <div class="ad-field" style="margin-bottom:14px;"><label for="np">New password</label><input type="password" id="np" name="new_password" required autocomplete="new-password"><small>At least 10 characters, with a letter and a number.</small></div>
                        <div class="ad-field" style="margin-bottom:18px;"><label for="rp">New password again</label><input type="password" id="rp" name="confirm_password" required autocomplete="new-password"></div>
                        <button type="submit" class="ad-btn primary"><i class="fas fa-save"></i> Change password</button>
                    </form>
                </div>
            </div>
            <div class="ad-panel">
                <div class="ad-panel-head"><h2><i class="fas fa-id-card"></i> My details</h2></div>
                <div class="ad-panel-body">
                    <form method="POST">
                        <input type="hidden" name="form" value="profile">
                        <div class="ad-field" style="margin-bottom:14px;"><label for="fn">Full name</label><input type="text" id="fn" name="full_name" required maxlength="100" value="<?php echo htmlspecialchars($account['full_name']); ?>"></div>
                        <div class="ad-field" style="margin-bottom:18px;"><label for="em">Email</label><input type="email" id="em" name="email" required maxlength="100" value="<?php echo htmlspecialchars($account['email']); ?>"></div>
                        <button type="submit" class="ad-btn primary"><i class="fas fa-save"></i> Save details</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
</div>
<script src="assets/admin.js?v=<?php echo assetVersion('AdminCP/assets/admin.js'); ?>"></script>
</body>
</html>
