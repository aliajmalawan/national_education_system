<?php
require_once '../includes/config.php';
require_once __DIR__ . '/includes/admin_guard.php';   // login check, idle timeout, CSRF protection

if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}
ensureContactSchema();
ensureCampusSchema();

$statuses = ['unread' => 'Unread', 'read' => 'Read', 'replied' => 'Replied'];
$message = '';

// ---- one message: mark read / unread / replied / delete (links carry the CSRF token automatically) ----
if (isset($_GET['action'], $_GET['id'])) {
    $id = (int) $_GET['id'];
    $act = (string) $_GET['action'];
    $map = ['mark_read' => 'read', 'mark_unread' => 'unread', 'mark_replied' => 'replied'];
    if (isset($map[$act])) {
        $stmt = mysqli_prepare($conn, 'UPDATE contacts SET status = ? WHERE id = ?' . adminScopeSql('campus_id'));
        mysqli_stmt_bind_param($stmt, 'si', $map[$act], $id);
        mysqli_stmt_execute($stmt);
        header('Location: manage_contacts.php?msg=updated');
        exit;
    }
    if ($act === 'delete') {
        $stmt = mysqli_prepare($conn, 'DELETE FROM contacts WHERE id = ?' . adminScopeSql('campus_id'));
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        header('Location: manage_contacts.php?msg=deleted');
        exit;
    }
}

// ---- several messages at once (tick boxes, choose what to do) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['ids']) && is_array($_POST['ids'])) {
    $ids = array_values(array_unique(array_filter(array_map('intval', $_POST['ids']))));
    $bulk = (string) ($_POST['bulk'] ?? '');
    if (!empty($ids) && in_array($bulk, ['read', 'unread', 'replied', 'delete'], true)) {
        $in = implode(',', $ids);   // integers only
        if ($bulk === 'delete') {
            mysqli_query($conn, "DELETE FROM contacts WHERE id IN ($in)" . adminScopeSql('campus_id'));
        } else {
            $stmt = mysqli_prepare($conn, "UPDATE contacts SET status = ? WHERE id IN ($in)" . adminScopeSql('campus_id'));
            mysqli_stmt_bind_param($stmt, 's', $bulk);
            mysqli_stmt_execute($stmt);
        }
        header('Location: manage_contacts.php?msg=bulk&n=' . count($ids));
        exit;
    }
}
$flash = ['updated' => 'Message updated.', 'deleted' => 'Message deleted.', 'bulk' => (int) ($_GET['n'] ?? 0) . ' messages updated.'];
$message = $flash[$_GET['msg'] ?? ''] ?? '';

// ---- filters ----
$campus_rows = [];
$cres = mysqli_query($conn, 'SELECT id, name FROM campuses WHERE 1=1' . adminScopeSql('id') . ' ORDER BY display_order ASC, id ASC');
while ($cres && ($c = mysqli_fetch_assoc($cres))) {
    $campus_rows[(int) $c['id']] = $c['name'];
}
$subjects = [];
$sres = mysqli_query($conn, "SELECT DISTINCT subject FROM contacts WHERE subject <> ''" . adminScopeSql('campus_id') . ' ORDER BY subject');
while ($sres && ($s = mysqli_fetch_assoc($sres))) {
    $subjects[] = $s['subject'];
}
$q = trim((string) ($_GET['q'] ?? ''));
$f_status = isset($statuses[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$f_campus = (string) ($_GET['campus'] ?? '');
$f_subject = (string) ($_GET['subject'] ?? '');
$where = [];
$params = [];
$types = '';
if ($q !== '') {
    $like = '%' . $q . '%';
    $where[] = '(c.name LIKE ? OR c.email LIKE ? OR c.phone LIKE ? OR c.message LIKE ?)';
    array_push($params, $like, $like, $like, $like);
    $types .= 'ssss';
}
if ($f_status !== '') {
    $where[] = 'c.status = ?';
    $params[] = $f_status;
    $types .= 's';
}
if ($f_campus === 'none') {
    $where[] = '(c.campus_id IS NULL OR c.campus_id = 0)';
} elseif ($f_campus !== '' && ctype_digit($f_campus)) {
    $where[] = 'c.campus_id = ?';
    $params[] = (int) $f_campus;
    $types .= 'i';
}
if ($f_subject !== '') {
    $where[] = 'c.subject = ?';
    $params[] = $f_subject;
    $types .= 's';
}
if (adminIsScoped()) {
    $where[] = 'c.campus_id = ' . adminCampusId();   // a Campus Administrator only ever sees their own campus's messages
}
$where_sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$run = function ($sql) use ($conn, $types, $params) {
    $stmt = mysqli_prepare($conn, $sql);
    if ($types !== '') {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    return dbFetchAll($stmt);
};
$per_page = 25;
$page = max(1, (int) ($_GET['page'] ?? 1));
$matching = (int) $run('SELECT COUNT(*) AS n FROM contacts c' . $where_sql)[0]['n'];
$pages = max(1, (int) ceil($matching / $per_page));
$page = min($page, $pages);
$list = $run('SELECT c.*, k.name AS campus_name FROM contacts c LEFT JOIN campuses k ON k.id = c.campus_id' . $where_sql . ' ORDER BY c.created_at DESC, c.id DESC LIMIT ' . $per_page . ' OFFSET ' . (($page - 1) * $per_page));

$count = function ($cond) use ($conn) {
    return (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS n FROM contacts WHERE ($cond)" . adminScopeSql('campus_id')))['n'];
};
$n_all = $count('1=1');
$n_unread = $count("status = 'unread'");
$n_replied = $count("status = 'replied'");
$n_month = $count("created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')");

$link = function (array $extra = []) {
    $keep = array_filter(['q' => $_GET['q'] ?? '', 'status' => $_GET['status'] ?? '', 'campus' => $_GET['campus'] ?? '', 'subject' => $_GET['subject'] ?? ''], fn($v) => $v !== '');
    $m = array_filter(array_merge($keep, $extra), fn($v) => $v !== '' && $v !== null);
    return 'manage_contacts.php' . ($m ? '?' . http_build_query($m) : '');
};
$pill = ['unread' => '#00679E', 'read' => '#64748B', 'replied' => '#07823D'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>Contact Messages - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
    <style>
        .cm-filters { display: grid; grid-template-columns: 2fr repeat(3, 1fr) auto; gap: 12px; align-items: end; padding: 18px 24px; }
        .cm-filters input[type=search], .cm-filters select { width: 100%; padding: 10px 12px; border: 1px solid #DCE6F0; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
        .cm-pill { display: inline-block; padding: 4px 11px; border-radius: 8px; color: #fff; font-size: 12px; font-weight: 600; }
        .ad-table.cm-list { min-width: 980px; }
        .cm-list td { vertical-align: top; }
        .cm-list tr.is-unread { background: #f4fbff; }
        .cm-list tr.is-unread td:nth-child(2) strong { color: var(--navy); }
        .cm-list .cm-text { max-width: 420px; overflow-wrap: anywhere; font-size: 13.5px; line-height: 1.55; color: var(--text); }
        .cm-list details summary { cursor: pointer; color: var(--cyan-text); font-weight: 600; font-size: 13px; margin-top: 4px; }
        .cm-bulk { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; padding: 14px 24px; border-top: 1px solid #eef0e6; background: #fbfbf7; }
        .cm-bulk select { padding: 8px 12px; border: 1px solid #DCE6F0; border-radius: 8px; font: inherit; font-size: 14px; }
        .cm-pager { display: flex; gap: 8px; justify-content: space-between; align-items: center; padding: 16px 24px; border-top: 1px solid #eef0e6; font-size: 13.5px; color: #6b7064; }
        .cm-pager a { padding: 6px 12px; border-radius: 8px; border: 1px solid #DCE6F0; background: #fff; color: var(--text); text-decoration: none; font-weight: 600; }
        @media (max-width: 1000px) { .cm-filters { grid-template-columns: 1fr 1fr; } }
    </style>
</head>
<body style="background: var(--bg-light);">
<div class="admin-shell">
<?php $active_page = 'manage_contacts.php'; include 'includes/sidebar.php'; ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="main-content" role="main">
    <div class="container ad-wrap" style="padding: 30px 20px;">

        <div class="ad-head">
            <div class="ad-head-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-expanded="false" aria-controls="adminSidebar"><i class="fas fa-bars"></i></button>
                <div>
                    <h1>Contact Messages</h1>
                    <p><?php echo $n_all; ?> in total &middot; <?php echo $n_month; ?> this month &middot; <?php echo $n_unread; ?> unread</p>
                </div>
            </div>
            <div class="ad-form-actions" style="padding:0;"><a class="ad-btn ghost" href="../contact" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square"></i> Public contact page</a></div>
        </div>

        <?php if ($message): ?><div class="ad-alert ok" role="status"><i class="fas fa-circle-check"></i> <?php echo htmlspecialchars($message); ?></div><?php endif; ?>

        <div class="ad-stats">
            <a class="ad-stat <?php echo $f_status === '' && !$where ? 'is-active' : ''; ?>" href="manage_contacts.php"><i class="fas fa-inbox"></i><div><b><?php echo $n_all; ?></b><span>All messages</span></div></a>
            <a class="ad-stat warn <?php echo $f_status === 'unread' ? 'is-active' : ''; ?>" href="manage_contacts.php?status=unread"><i class="fas fa-envelope"></i><div><b><?php echo $n_unread; ?></b><span>Unread</span></div></a>
            <a class="ad-stat good <?php echo $f_status === 'replied' ? 'is-active' : ''; ?>" href="manage_contacts.php?status=replied"><i class="fas fa-reply"></i><div><b><?php echo $n_replied; ?></b><span>Replied</span></div></a>
            <a class="ad-stat" href="manage_contacts.php?status=read"><i class="fas fa-envelope-open"></i><div><b><?php echo $n_all - $n_unread - $n_replied; ?></b><span>Read</span></div></a>
        </div>

        <div class="ad-panel">
            <form method="GET" class="cm-filters" role="search" aria-label="Filter messages">
                <div class="ad-field"><label for="fq">Search</label><input type="search" id="fq" name="q" placeholder="Name, email, phone or text" value="<?php echo htmlspecialchars($q); ?>"></div>
                <div class="ad-field"><label for="fs">Status</label><select id="fs" name="status"><option value="">All</option><?php foreach ($statuses as $k => $lab): ?><option value="<?php echo $k; ?>" <?php echo $f_status === $k ? 'selected' : ''; ?>><?php echo $lab; ?></option><?php endforeach; ?></select></div>
                <div class="ad-field"><label for="fc">Campus</label><select id="fc" name="campus"><option value="">All</option><?php foreach ($campus_rows as $cid => $cname): ?><option value="<?php echo (int) $cid; ?>" <?php echo $f_campus === (string) $cid ? 'selected' : ''; ?>><?php echo htmlspecialchars($cname); ?></option><?php endforeach; ?><?php if (!adminIsScoped()): ?><option value="none" <?php echo $f_campus === 'none' ? 'selected' : ''; ?>>Head office / general</option><?php endif; ?></select></div>
                <div class="ad-field"><label for="fj">Subject</label><select id="fj" name="subject"><option value="">All</option><?php foreach ($subjects as $sj): ?><option value="<?php echo htmlspecialchars($sj); ?>" <?php echo $f_subject === $sj ? 'selected' : ''; ?>><?php echo htmlspecialchars($sj); ?></option><?php endforeach; ?></select></div>
                <div class="ad-form-actions" style="padding:0;"><button type="submit" class="ad-btn primary"><i class="fas fa-filter"></i> Filter</button><?php if ($where): ?><a class="ad-btn ghost" href="manage_contacts.php">Reset</a><?php endif; ?></div>
            </form>

            <form method="POST" id="bulkForm">
            <div class="ad-table-wrap">
                <table class="ad-table cm-list">
                    <thead><tr><th><input type="checkbox" id="checkAll" aria-label="Select all messages on this page"></th><th>From</th><th>Campus</th><th>Subject and message</th><th>Received</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php if ($matching === 0): ?>
                        <tr><td colspan="7"><div class="ad-empty"><i class="fas fa-inbox"></i><?php echo $where ? 'No messages match these filters.' : 'No messages yet. They appear here when someone uses the contact form.'; ?></div></td></tr>
                    <?php else: foreach ($list as $r): $short = mb_strlen($r['message']) > 140; ?>
                        <tr class="<?php echo $r['status'] === 'unread' ? 'is-unread' : ''; ?>">
                            <td><input type="checkbox" name="ids[]" value="<?php echo (int) $r['id']; ?>" aria-label="Select message from <?php echo htmlspecialchars($r['name']); ?>"></td>
                            <td><strong><?php echo htmlspecialchars($r['name']); ?></strong><div class="muted"><a href="mailto:<?php echo htmlspecialchars($r['email']); ?>"><?php echo htmlspecialchars($r['email']); ?></a></div><div class="muted"><?php echo htmlspecialchars($r['phone']); ?></div></td>
                            <td><?php echo $r['campus_name'] ? htmlspecialchars($r['campus_name']) : '<span class="muted">Head office / general</span>'; ?></td>
                            <td><strong><?php echo htmlspecialchars($r['subject']); ?></strong>
                                <div class="cm-text"><?php echo nl2br(htmlspecialchars($short ? mb_substr($r['message'], 0, 140) . '...' : $r['message'])); ?></div>
                                <?php if ($short): ?><details><summary>Read the full message</summary><div class="cm-text" style="margin-top:6px;"><?php echo nl2br(htmlspecialchars($r['message'])); ?></div></details><?php endif; ?></td>
                            <td><?php echo htmlspecialchars(date('d M Y', strtotime($r['created_at']))); ?><div class="muted"><?php echo htmlspecialchars(date('h:i A', strtotime($r['created_at']))); ?></div></td>
                            <td><span class="cm-pill" style="background: <?php echo $pill[$r['status']] ?? '#64748B'; ?>;"><?php echo htmlspecialchars($statuses[$r['status']] ?? ucfirst($r['status'])); ?></span></td>
                            <td><div class="ad-actions" style="flex-wrap:nowrap;max-width:none;">
                                <a class="ad-icon-btn" href="mailto:<?php echo htmlspecialchars($r['email']); ?>?subject=<?php echo rawurlencode('Re: ' . $r['subject']); ?>" title="Reply by email" aria-label="Reply to <?php echo htmlspecialchars($r['name']); ?> by email"><i class="fas fa-reply"></i></a>
                                <?php if ($r['status'] !== 'replied'): ?><a class="ad-icon-btn ok" href="?action=mark_replied&id=<?php echo (int) $r['id']; ?>" title="Mark as replied" aria-label="Mark as replied"><i class="fas fa-check-double"></i></a><?php endif; ?>
                                <?php if ($r['status'] === 'unread'): ?><a class="ad-icon-btn" href="?action=mark_read&id=<?php echo (int) $r['id']; ?>" title="Mark as read" aria-label="Mark as read"><i class="fas fa-envelope-open"></i></a>
                                <?php else: ?><a class="ad-icon-btn" href="?action=mark_unread&id=<?php echo (int) $r['id']; ?>" title="Mark as unread" aria-label="Mark as unread"><i class="fas fa-envelope"></i></a><?php endif; ?>
                                <a class="ad-icon-btn del" href="?action=delete&id=<?php echo (int) $r['id']; ?>" title="Delete" aria-label="Delete message from <?php echo htmlspecialchars($r['name']); ?>" onclick="return confirm('Delete this message? This cannot be undone.')"><i class="fas fa-trash"></i></a>
                            </div></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($matching > 0): ?>
            <div class="cm-bulk">
                <label for="bulk">With the selected messages:</label>
                <select id="bulk" name="bulk"><option value="read">Mark as read</option><option value="unread">Mark as unread</option><option value="replied">Mark as replied</option><option value="delete">Delete</option></select>
                <button type="submit" class="ad-btn primary" onclick="var s=document.getElementById('bulk').value; var n=document.querySelectorAll('input[name=&quot;ids[]&quot;]:checked').length; if(!n){alert('Tick at least one message first.');return false;} return s!=='delete' || confirm('Delete '+n+' message(s)? This cannot be undone.');">Apply</button>
            </div>
            <?php endif; ?>
            </form>
            <?php if ($matching > $per_page): ?>
            <div class="cm-pager"><span><?php echo $matching; ?> messages</span><span style="display:flex;gap:8px;align-items:center;">
                <?php if ($page > 1): ?><a href="<?php echo htmlspecialchars($link(['page' => $page - 1])); ?>">&laquo; Previous</a><?php endif; ?>
                Page <?php echo $page; ?> of <?php echo $pages; ?>
                <?php if ($page < $pages): ?><a href="<?php echo htmlspecialchars($link(['page' => $page + 1])); ?>">Next &raquo;</a><?php endif; ?></span></div>
            <?php endif; ?>
        </div>
    </div>
</div>
</div>
<script>
document.getElementById('checkAll')?.addEventListener('change', function () {
    document.querySelectorAll('input[name="ids[]"]').forEach(function (c) { c.checked = this.checked; }, this);
});
</script>
<script src="assets/admin.js?v=<?php echo assetVersion('AdminCP/assets/admin.js'); ?>"></script>
</body>
</html>
