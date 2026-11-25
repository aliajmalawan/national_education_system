<?php
require_once '../includes/config.php';
require_once __DIR__ . '/includes/admin_guard.php';   // login check, idle timeout, CSRF protection

if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}
requireAdminRole(['super_admin', 'admin', 'campus_admin']);
ensureNoticeSchema();
ensureCampusSchema();

const NOTICE_DIR = '../uploads/notices/';
const NOTICE_MAX_FILES = 5;

$categories = noticeCategories();
$campus_rows = [];
$cres = mysqli_query($conn, 'SELECT id, name FROM campuses WHERE 1=1' . adminScopeSql('id') . ' ORDER BY display_order ASC, id ASC');
while ($cres && ($c = mysqli_fetch_assoc($cres))) {
    $campus_rows[(int) $c['id']] = $c['name'];
}
$server_now = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT NOW() AS t'))['t'];
$scoped = adminIsScoped();

/**
 * SQL: a notice a Campus Administrator may manage = it is for their campus AND for no other campus.
 * (Notices for all campuses, or shared with other campuses, belong to the head office.)
 */
function noticeManageSql($a = 'n') {
    $c = adminCampusId();
    return "(EXISTS (SELECT 1 FROM notice_campuses mc WHERE mc.notice_id = $a.id AND mc.campus_id = $c) AND NOT EXISTS (SELECT 1 FROM notice_campuses mo WHERE mo.notice_id = $a.id AND mo.campus_id <> $c))";
}

/** May the logged-in admin change this notice? Always true for the head office; for a campus account only its own notices. */
function noticeIsManageable($id) {
    global $conn;
    if (!adminIsScoped()) {
        return true;
    }
    $r = mysqli_query($conn, 'SELECT COUNT(*) AS n FROM notices n WHERE n.id = ' . (int) $id . ' AND ' . noticeManageSql('n'));
    return $r && (int) mysqli_fetch_assoc($r)['n'] > 0;
}

$messages = [
    'saved' => 'Notice saved.', 'archived' => 'Notice archived. It now appears in the public archive.', 'restored' => 'Notice restored and published again.',
    'published' => 'Notice published.', 'unpublished' => 'Notice moved back to drafts.', 'deleted' => 'Notice deleted.',
    'denied' => 'You can only change notices that are for your campus alone.',
];
$message = $messages[$_GET['msg'] ?? ''] ?? '';
$message_ok = ($_GET['msg'] ?? '') !== 'denied';

/** Removes the PDF file behind an attachment row (only inside uploads/notices/). */
function noticeRemoveFile($relPath) {
    $relPath = (string) $relPath;
    if (strpos($relPath, 'uploads/notices/') === 0 && strpos($relPath, '..') === false && is_file('../' . $relPath)) {
        @unlink('../' . $relPath);
    }
}

// ---- quick actions from the list (links carry the CSRF token automatically) ----
if (isset($_GET['action'], $_GET['id'])) {
    $id = (int) $_GET['id'];
    $act = (string) $_GET['action'];
    if (!noticeIsManageable($id)) {
        header('Location: manage_notices.php?msg=denied');   // another campus's notice, or an all-campus notice
        exit;
    }
    $map = ['archive' => ['archived', 'archived'], 'restore' => ['published', 'restored'], 'publish' => ['published', 'published'], 'unpublish' => ['draft', 'unpublished']];
    if (isset($map[$act])) {
        $stmt = mysqli_prepare($conn, 'UPDATE notices SET status = ? WHERE id = ?');
        mysqli_stmt_bind_param($stmt, 'si', $map[$act][0], $id);
        mysqli_stmt_execute($stmt);
        header('Location: manage_notices.php?msg=' . $map[$act][1]);
        exit;
    }
    if ($act === 'delete') {
        $res = mysqli_query($conn, 'SELECT file_path FROM notice_attachments WHERE notice_id = ' . $id);
        while ($res && ($f = mysqli_fetch_assoc($res))) {
            noticeRemoveFile($f['file_path']);
        }
        foreach (['notice_attachments' => 'notice_id', 'notice_campuses' => 'notice_id', 'notices' => 'id'] as $table => $col) {
            $stmt = mysqli_prepare($conn, "DELETE FROM $table WHERE $col = ?");
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);
        }
        header('Location: manage_notices.php?msg=deleted');
        exit;
    }
}

/** datetime-local text ("2026-11-23T09:30") -> "2026-11-23 09:30:00", or null when empty, or false when invalid. */
function noticeParseLocal($text) {
    $text = trim((string) $text);
    if ($text === '') {
        return null;
    }
    $d = DateTime::createFromFormat('Y-m-d\TH:i', $text);
    return ($d && $d->format('Y-m-d\TH:i') === $text) ? $d->format('Y-m-d H:i:00') : false;
}

// ---- save (add or edit) ----
$edit = null;
$edit_files = [];
$edit_campus_ids = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['notice_id'] ?? 0);
    $title = trim((string) ($_POST['title'] ?? ''));
    $category = (string) ($_POST['category'] ?? '');
    $summary = mb_substr(trim((string) ($_POST['summary'] ?? '')), 0, 300);
    $body = trim((string) ($_POST['body'] ?? ''));
    $publish = noticeParseLocal($_POST['publish_at'] ?? '');
    $expires = noticeParseLocal($_POST['expires_at'] ?? '');
    $status = ($_POST['status'] ?? '') === 'draft' ? 'draft' : 'published';
    $pinned = empty($_POST['is_pinned']) ? 0 : 1;
    $ticker = empty($_POST['show_in_ticker']) ? 0 : 1;
    $scope = ($_POST['audience'] ?? 'all') === 'selected' ? 'selected' : 'all';
    $picked = array_values(array_filter(array_map('intval', (array) ($_POST['campus_ids'] ?? [])), fn($i) => isset($campus_rows[$i])));
    if ($scoped) {
        $scope = 'selected';                       // a campus account can only publish for its own campus,
        $picked = [adminCampusId()];               // whatever the form says
    }
    $denied = $scoped && $id > 0 && !noticeIsManageable($id);

    $error = '';
    if ($denied) {
        $error = 'You can only change notices that are for your campus alone.';
    } elseif ($title === '') {
        $error = 'Please enter the notice title.';
    } elseif (!isset($categories[$category])) {
        $error = 'Please choose a category.';
    } elseif ($publish === false || $expires === false) {
        $error = 'Please enter the publication and expiry dates in the date pickers.';
    } elseif ($expires !== null && $publish !== null && $expires <= $publish) {
        $error = 'The expiry date must be after the publication date.';
    } elseif ($scope === 'selected' && empty($picked)) {
        $error = 'Choose at least one campus, or select "All campuses".';
    }

    // new PDFs
    $new_files = [];
    if ($error === '' && !empty($_FILES['attachments']['name'][0])) {
        $count_existing = 0;
        if ($id) {
            $r = mysqli_query($conn, 'SELECT COUNT(*) AS n FROM notice_attachments WHERE notice_id = ' . $id);
            $count_existing = (int) mysqli_fetch_assoc($r)['n'] - count((array) ($_POST['remove_att'] ?? []));
        }
        $incoming = count(array_filter($_FILES['attachments']['name']));
        if ($count_existing + $incoming > NOTICE_MAX_FILES) {
            $error = 'A notice can have up to ' . NOTICE_MAX_FILES . ' PDF files.';
        }
        for ($i = 0; $error === '' && $i < count($_FILES['attachments']['name']); $i++) {
            if ($_FILES['attachments']['error'][$i] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $one = ['name' => $_FILES['attachments']['name'][$i], 'tmp_name' => $_FILES['attachments']['tmp_name'][$i], 'error' => $_FILES['attachments']['error'][$i], 'size' => $_FILES['attachments']['size'][$i]];
            $saved = noticeSavePdf($one, NOTICE_DIR);
            if (isset($saved['error'])) {
                $error = $saved['error'];
            } else {
                $new_files[] = $saved;
            }
        }
        if ($error !== '') {
            foreach ($new_files as $nf) {
                noticeRemoveFile($nf['path']);   // do not keep half of a failed upload
            }
            $new_files = [];
        }
    }

    if ($error === '') {
        $by = $_SESSION['admin_name'] ?? 'Admin';
        if ($id) {
            $stmt = mysqli_prepare($conn, 'UPDATE notices SET title=?, category=?, summary=?, body=?, publish_at=COALESCE(?, publish_at), expires_at=?, is_pinned=?, show_in_ticker=?, status=? WHERE id=?');
            mysqli_stmt_bind_param($stmt, 'ssssssiisi', $title, $category, $summary, $body, $publish, $expires, $pinned, $ticker, $status, $id);
            mysqli_stmt_execute($stmt);
        } else {
            $stmt = mysqli_prepare($conn, 'INSERT INTO notices (title, category, summary, body, publish_at, expires_at, is_pinned, show_in_ticker, status, created_by) VALUES (?, ?, ?, ?, COALESCE(?, NOW()), ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($stmt, 'ssssssiiss', $title, $category, $summary, $body, $publish, $expires, $pinned, $ticker, $status, $by);
            mysqli_stmt_execute($stmt);
            $id = (int) mysqli_insert_id($conn);
        }
        // campuses: no rows = all campuses
        $stmt = mysqli_prepare($conn, 'DELETE FROM notice_campuses WHERE notice_id = ?');
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        if ($scope === 'selected') {
            $ins = mysqli_prepare($conn, 'INSERT INTO notice_campuses (notice_id, campus_id) VALUES (?, ?)');
            foreach ($picked as $cid) {
                mysqli_stmt_bind_param($ins, 'ii', $id, $cid);
                mysqli_stmt_execute($ins);
            }
        }
        // removed PDFs
        foreach ((array) ($_POST['remove_att'] ?? []) as $att_id) {
            $att_id = (int) $att_id;
            $stmt = mysqli_prepare($conn, 'SELECT file_path FROM notice_attachments WHERE id = ? AND notice_id = ?');
            mysqli_stmt_bind_param($stmt, 'ii', $att_id, $id);
            mysqli_stmt_execute($stmt);
            if ($row = dbFetchOne($stmt)) {
                noticeRemoveFile($row['file_path']);
                $del = mysqli_prepare($conn, 'DELETE FROM notice_attachments WHERE id = ?');
                mysqli_stmt_bind_param($del, 'i', $att_id);
                mysqli_stmt_execute($del);
            }
        }
        foreach ($new_files as $nf) {
            $stmt = mysqli_prepare($conn, 'INSERT INTO notice_attachments (notice_id, file_path, display_name, file_size) VALUES (?, ?, ?, ?)');
            mysqli_stmt_bind_param($stmt, 'issi', $id, $nf['path'], $nf['name'], $nf['size']);
            mysqli_stmt_execute($stmt);
        }
        header('Location: manage_notices.php?msg=saved');
        exit;
    }
    $message = $error;
    $message_ok = false;
    $edit = ['id' => $id, 'title' => $title, 'category' => $category, 'summary' => $summary, 'body' => $body, 'publish_at' => $publish, 'expires_at' => $expires, 'is_pinned' => $pinned, 'show_in_ticker' => $ticker, 'status' => $status];
    $edit_campus_ids = $scope === 'selected' ? $picked : [];
    $show_form = true;
}

// ---- form: new or edit ----
$show_form = $show_form ?? (isset($_GET['new']) || isset($_GET['edit']));
if ($edit === null && !empty($_GET['edit'])) {
    $stmt = mysqli_prepare($conn, 'SELECT * FROM notices WHERE id = ?');
    $eid = (int) $_GET['edit'];
    mysqli_stmt_bind_param($stmt, 'i', $eid);
    mysqli_stmt_execute($stmt);
    $edit = dbFetchOne($stmt) ?: null;
    if ($edit && !noticeIsManageable((int) $edit['id'])) {
        $edit = null;
        $message = 'That notice is not one you can change.';
        $message_ok = false;
        $show_form = false;   // do not show an empty "new notice" form in its place
    }
    if ($edit) {
        $res = mysqli_query($conn, 'SELECT campus_id FROM notice_campuses WHERE notice_id = ' . (int) $edit['id']);
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $edit_campus_ids[] = (int) $r['campus_id'];
        }
    }
}
if ($edit && !empty($edit['id'])) {
    $res = mysqli_query($conn, 'SELECT * FROM notice_attachments WHERE notice_id = ' . (int) $edit['id'] . ' ORDER BY id');
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $edit_files[] = $r;
    }
}
$val = fn($k, $d = '') => htmlspecialchars((string) ($edit[$k] ?? $d));
$local = function ($dt) {
    $t = $dt ? strtotime($dt) : 0;
    return $t ? date('Y-m-d\TH:i', $t) : '';
};

// ---- list ----
$q = trim((string) ($_GET['q'] ?? ''));
$f_cat = isset($categories[$_GET['category'] ?? '']) ? $_GET['category'] : '';
$f_state = in_array($_GET['state'] ?? '', ['live', 'scheduled', 'draft', 'archived'], true) ? $_GET['state'] : '';
$f_campus = (string) ($_GET['campus'] ?? '');
$where = [];
$params = [];
$types = '';
if ($q !== '') {
    $where[] = '(n.title LIKE ? OR n.summary LIKE ? OR n.body LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like);
    $types .= 'sss';
}
if ($f_cat !== '') {
    $where[] = 'n.category = ?';
    $params[] = $f_cat;
    $types .= 's';
}
if ($f_state === 'live') {
    $where[] = noticeLiveSql('n');
} elseif ($f_state === 'scheduled') {
    $where[] = "n.status = 'published' AND n.publish_at > NOW()";
} elseif ($f_state === 'draft') {
    $where[] = "n.status = 'draft'";
} elseif ($f_state === 'archived') {
    $where[] = noticeArchiveSql('n');
}
if ($f_campus === 'all') {
    $where[] = 'NOT EXISTS (SELECT 1 FROM notice_campuses x WHERE x.notice_id = n.id)';
} elseif ($f_campus !== '' && ctype_digit($f_campus)) {
    $where[] = 'EXISTS (SELECT 1 FROM notice_campuses y WHERE y.notice_id = n.id AND y.campus_id = ?)';
    $params[] = (int) $f_campus;
    $types .= 'i';
}
if ($scoped) {
    $where[] = noticeManageSql('n');   // a campus account lists only the notices it may manage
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
$per_page = 20;
$page = max(1, (int) ($_GET['page'] ?? 1));
$matching = (int) $run('SELECT COUNT(*) AS n FROM notices n' . $where_sql)[0]['n'];
$pages = max(1, (int) ceil($matching / $per_page));
$page = min($page, $pages);
$list = $run('SELECT n.*, ' . noticeStateSql('n') . ' AS state, (SELECT COUNT(*) FROM notice_attachments a WHERE a.notice_id = n.id) AS files FROM notices n' . $where_sql . ' ORDER BY n.publish_at DESC, n.id DESC LIMIT ' . $per_page . ' OFFSET ' . (($page - 1) * $per_page));
$rows = [];
foreach ($list as $r) {
    $rows[] = $r;
}
noticeAttachDetails($rows);

$cnt = function ($cond) use ($conn) {
    return (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS n FROM notices n WHERE ($cond)" . (adminIsScoped() ? ' AND ' . noticeManageSql('n') : '')))['n'];
};
$n_live = $cnt(noticeLiveSql('n'));
$n_sched = $cnt("n.status = 'published' AND n.publish_at > NOW()");
$n_draft = $cnt("n.status = 'draft'");
$n_arch = $cnt(noticeArchiveSql('n'));

$link = function (array $extra = []) {
    $keep = array_filter(['q' => $_GET['q'] ?? '', 'category' => $_GET['category'] ?? '', 'state' => $_GET['state'] ?? '', 'campus' => $_GET['campus'] ?? ''], fn($v) => $v !== '');
    $m = array_filter(array_merge($keep, $extra), fn($v) => $v !== '' && $v !== null);
    return 'manage_notices.php' . ($m ? '?' . http_build_query($m) : '');
};
$state_colors = ['live' => '#07823D', 'scheduled' => '#9A5B00', 'draft' => '#64748B', 'expired' => '#0B2A4A', 'archived' => '#0B2A4A'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>Notices &amp; Circulars - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
    <style>
        .nt-filters { display: grid; grid-template-columns: 2fr repeat(3, 1fr) auto; gap: 12px; align-items: end; padding: 18px 24px; }
        .nt-filters input[type=search], .nt-filters select { width: 100%; padding: 10px 12px; border: 1px solid #DCE6F0; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
        .nt-form .ad-field input[type=datetime-local], .nt-form .ad-field input[type=text], .nt-form .ad-field select, .nt-form .ad-field textarea { width: 100%; padding: 10px 12px; border: 1px solid #DCE6F0; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
        .nt-checks { display: flex; flex-wrap: wrap; gap: 10px 22px; }
        .nt-checks label { display: inline-flex; gap: 8px; align-items: center; font-weight: 400; margin: 0; cursor: pointer; }
        .nt-campuses { margin-top: 10px; padding: 14px 16px; border: 1px dashed #c9cfb2; border-radius: 10px; background: #fafbf5; }
        .nt-files li { display: flex; gap: 10px; align-items: center; padding: 8px 0; border-bottom: 1px solid #eef0e6; font-size: 14px; }
        .nt-files { list-style: none; margin: 0 0 12px; padding: 0; }
        .nt-state { display: inline-block; padding: 4px 11px; border-radius: 8px; color: #fff; font-size: 12px; font-weight: 600; white-space: nowrap; }
        .ad-table.nt-list { min-width: 960px; }
        .nt-list td:first-child { max-width: 320px; overflow-wrap: anywhere; }
        .nt-pager { display: flex; gap: 8px; justify-content: space-between; align-items: center; padding: 16px 24px; border-top: 1px solid #eef0e6; font-size: 13.5px; color: #6b7064; }
        .nt-pager a { padding: 6px 12px; border-radius: 8px; border: 1px solid #DCE6F0; background: #fff; color: var(--text); text-decoration: none; font-weight: 600; }
        @media (max-width: 1000px) { .nt-filters { grid-template-columns: 1fr 1fr; } }
    </style>
</head>
<body style="background: var(--bg-light);">
<div class="admin-shell">
<?php $active_page = 'manage_notices.php'; include 'includes/sidebar.php'; ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="main-content" role="main">
    <div class="container ad-wrap" style="padding: 30px 20px;">

        <div class="ad-head">
            <div class="ad-head-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-expanded="false" aria-controls="adminSidebar"><i class="fas fa-bars"></i></button>
                <div>
                    <h1>Notices &amp; Circulars</h1>
                    <p>Publish notices with PDF attachments for all campuses or selected ones. Short scrolling messages are under <a href="manage_notifications.php">Notifications</a>.</p>
                </div>
            </div>
            <div class="ad-form-actions" style="padding:0;">
                <a class="ad-btn primary" href="manage_notices.php?new=1"><i class="fas fa-plus"></i> New notice</a>
                <a class="ad-btn ghost" href="../notices" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square"></i> Public board</a>
            </div>
        </div>

        <?php if ($message): ?><div class="ad-alert <?php echo $message_ok ? 'ok' : 'bad'; ?>" role="status"><i class="fas fa-<?php echo $message_ok ? 'circle-check' : 'triangle-exclamation'; ?>"></i> <?php echo htmlspecialchars($message); ?></div><?php endif; ?>

        <?php if ($show_form): ?>
        <!-- ===================== add / edit form ===================== -->
        <div class="ad-panel nt-form">
            <div class="ad-panel-head"><h2><i class="fas fa-file-lines"></i> <?php echo !empty($edit['id']) ? 'Edit notice' : 'New notice'; ?></h2><a class="ad-btn ghost" href="manage_notices.php">Cancel</a></div>
            <div class="ad-panel-body">
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="notice_id" value="<?php echo (int) ($edit['id'] ?? 0); ?>">
                    <div class="ad-grid c2">
                        <div class="ad-field"><label for="nt_title">Title *</label><input type="text" id="nt_title" name="title" required maxlength="200" value="<?php echo $val('title'); ?>"></div>
                        <div class="ad-field"><label for="nt_cat">Category *</label>
                            <select id="nt_cat" name="category" required><option value="">Choose a category</option>
                                <?php foreach ($categories as $key => $info): ?><option value="<?php echo $key; ?>" <?php echo ($edit['category'] ?? '') === $key ? 'selected' : ''; ?>><?php echo htmlspecialchars($info[0]); ?></option><?php endforeach; ?>
                            </select></div>
                    </div>
                    <div class="ad-field" style="margin-bottom:16px;"><label for="nt_sum">Short summary (shown in lists, up to 300 characters)</label><input type="text" id="nt_sum" name="summary" maxlength="300" value="<?php echo $val('summary'); ?>"></div>
                    <div class="ad-field" style="margin-bottom:16px;"><label for="nt_body">Full notice</label><textarea id="nt_body" name="body" rows="8"><?php echo $val('body'); ?></textarea><small>Plain text. Line breaks are kept and web addresses become links.</small></div>

                    <div class="ad-form-section">PDF attachments (up to <?php echo NOTICE_MAX_FILES; ?>, 10 MB each)</div>
                    <?php if (!empty($edit_files)): ?>
                    <ul class="nt-files">
                        <?php foreach ($edit_files as $f): ?>
                        <li><i class="fas fa-file-pdf" style="color:#C5161D;font-size:20px;"></i> <a href="../<?php echo htmlspecialchars($f['file_path']); ?>" target="_blank" rel="noopener"><?php echo htmlspecialchars($f['display_name']); ?></a> <span class="muted">(<?php echo htmlspecialchars(noticeFileSize($f['file_size'])); ?>)</span>
                            <label style="margin-left:auto;display:inline-flex;gap:6px;align-items:center;font-weight:400;"><input type="checkbox" name="remove_att[]" value="<?php echo (int) $f['id']; ?>"> Remove</label></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                    <div class="ad-field" style="margin-bottom:20px;"><label for="nt_files">Add PDF files</label><input type="file" id="nt_files" name="attachments[]" accept="application/pdf,.pdf" multiple><small>Only real PDF files are accepted.</small></div>

                    <div class="ad-form-section">When it is shown</div>
                    <div class="ad-grid c3">
                        <div class="ad-field"><label for="nt_pub">Publication date and time</label><input type="datetime-local" id="nt_pub" name="publish_at" value="<?php echo $local($edit['publish_at'] ?? ''); ?>"><small>Leave empty to publish immediately. Server time now: <?php echo htmlspecialchars(date('d M Y, h:i A', strtotime($server_now))); ?></small></div>
                        <div class="ad-field"><label for="nt_exp">Expiry date and time (optional)</label><input type="datetime-local" id="nt_exp" name="expires_at" value="<?php echo $local($edit['expires_at'] ?? ''); ?>"><small>After this moment the notice moves to the archive by itself.</small></div>
                        <div class="ad-field"><label for="nt_status">Status</label>
                            <select id="nt_status" name="status"><option value="published" <?php echo ($edit['status'] ?? 'published') !== 'draft' ? 'selected' : ''; ?>>Published</option><option value="draft" <?php echo ($edit['status'] ?? '') === 'draft' ? 'selected' : ''; ?>>Draft (hidden)</option></select></div>
                    </div>

                    <?php if ($scoped): ?>
                    <div class="ad-form-section">Who it is for</div>
                    <input type="hidden" name="audience" value="selected">
                    <?php foreach ($campus_rows as $cid => $cname): ?><input type="hidden" name="campus_ids[]" value="<?php echo (int) $cid; ?>"><?php endforeach; ?>
                    <p style="margin:0 0 6px;"><i class="fas fa-school"></i> This notice is shown for <strong><?php echo htmlspecialchars(reset($campus_rows) ?: 'your campus'); ?></strong> only.</p>

                    <?php else: ?>
                    <div class="ad-form-section">Who it is for</div>
                    <?php $is_selected = !empty($edit_campus_ids); ?>
                    <div class="nt-checks">
                        <label><input type="radio" name="audience" value="all" <?php echo !$is_selected ? 'checked' : ''; ?>> All campuses</label>
                        <?php if (!empty($campus_rows)): ?><label><input type="radio" name="audience" value="selected" <?php echo $is_selected ? 'checked' : ''; ?>> Selected campuses only</label><?php endif; ?>
                    </div>
                    <?php if (!empty($campus_rows)): ?>
                    <div class="nt-campuses nt-checks">
                        <?php foreach ($campus_rows as $cid => $cname): ?><label><input type="checkbox" name="campus_ids[]" value="<?php echo (int) $cid; ?>" <?php echo in_array((int) $cid, $edit_campus_ids, true) ? 'checked' : ''; ?>> <?php echo htmlspecialchars($cname); ?></label><?php endforeach; ?>
                    </div>
                    <?php else: ?><p class="muted" style="margin:8px 0 0;">No campuses added yet, so every notice is for all campuses. <a href="manage_campuses.php">Add campuses</a> to target specific ones.</p><?php endif; ?>

                    <?php endif; ?>

                    <div class="ad-form-section" style="margin-top:22px;">Display options</div>
                    <div class="nt-checks" style="margin-bottom:22px;">
                        <label><input type="checkbox" name="is_pinned" value="1" <?php echo !empty($edit['is_pinned']) ? 'checked' : ''; ?>> Pin to the top of the notice board</label>
                        <label><input type="checkbox" name="show_in_ticker" value="1" <?php echo !empty($edit['show_in_ticker']) ? 'checked' : ''; ?>> Also show in the scrolling bar on the home page</label>
                    </div>
                    <div class="ad-form-actions"><button type="submit" class="ad-btn primary"><i class="fas fa-save"></i> Save notice</button><a class="ad-btn ghost" href="manage_notices.php">Cancel</a></div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <div class="ad-stats">
            <a class="ad-stat good <?php echo $f_state === 'live' ? 'is-active' : ''; ?>" href="manage_notices.php?state=live"><i class="fas fa-tower-broadcast"></i><div><b><?php echo $n_live; ?></b><span>Live now</span></div></a>
            <a class="ad-stat warn <?php echo $f_state === 'scheduled' ? 'is-active' : ''; ?>" href="manage_notices.php?state=scheduled"><i class="fas fa-calendar-check"></i><div><b><?php echo $n_sched; ?></b><span>Scheduled</span></div></a>
            <a class="ad-stat <?php echo $f_state === 'draft' ? 'is-active' : ''; ?>" href="manage_notices.php?state=draft"><i class="fas fa-pen-ruler"></i><div><b><?php echo $n_draft; ?></b><span>Drafts</span></div></a>
            <a class="ad-stat <?php echo $f_state === 'archived' ? 'is-active' : ''; ?>" href="manage_notices.php?state=archived"><i class="fas fa-box-archive"></i><div><b><?php echo $n_arch; ?></b><span>Archived / expired</span></div></a>
        </div>

        <div class="ad-panel">
            <form method="GET" class="nt-filters" role="search" aria-label="Filter notices">
                <div class="ad-field"><label for="fq">Search</label><input type="search" id="fq" name="q" placeholder="Title or text" value="<?php echo htmlspecialchars($q); ?>"></div>
                <div class="ad-field"><label for="fcat">Category</label><select id="fcat" name="category"><option value="">All categories</option><?php foreach ($categories as $key => $info): ?><option value="<?php echo $key; ?>" <?php echo $f_cat === $key ? 'selected' : ''; ?>><?php echo htmlspecialchars($info[0]); ?></option><?php endforeach; ?></select></div>
                <div class="ad-field"><label for="fst">Status</label><select id="fst" name="state"><option value="">All</option><?php foreach (['live' => 'Live now', 'scheduled' => 'Scheduled', 'draft' => 'Drafts', 'archived' => 'Archived / expired'] as $k => $lab): ?><option value="<?php echo $k; ?>" <?php echo $f_state === $k ? 'selected' : ''; ?>><?php echo $lab; ?></option><?php endforeach; ?></select></div>
                <div class="ad-field"><label for="fcp">Campus</label><select id="fcp" name="campus"><option value="">Any</option><option value="all" <?php echo $f_campus === 'all' ? 'selected' : ''; ?>>All-campus notices</option><?php foreach ($campus_rows as $cid => $cname): ?><option value="<?php echo (int) $cid; ?>" <?php echo $f_campus === (string) $cid ? 'selected' : ''; ?>><?php echo htmlspecialchars($cname); ?></option><?php endforeach; ?></select></div>
                <div class="ad-form-actions" style="padding:0;"><button type="submit" class="ad-btn primary"><i class="fas fa-filter"></i> Filter</button><?php if ($where): ?><a class="ad-btn ghost" href="manage_notices.php">Reset</a><?php endif; ?></div>
            </form>
            <div class="ad-table-wrap" tabindex="0">
                <table class="ad-table nt-list">
                    <thead><tr><th>Notice</th><th>Category</th><th>For</th><th>Published</th><th>Expires</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="7"><div class="ad-empty"><i class="fas fa-file-lines"></i><?php echo $where ? 'No notices match these filters.' : 'No notices yet. Use "New notice" to publish the first one.'; ?></div></td></tr>
                    <?php else: foreach ($rows as $r): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($r['title']); ?></strong>
                                <div class="muted"><?php echo $r['is_pinned'] ? '<i class="fas fa-thumbtack"></i> Pinned &nbsp;' : ''; ?><?php echo $r['show_in_ticker'] ? '<i class="fas fa-bullhorn"></i> In ticker &nbsp;' : ''; ?><?php echo (int) $r['files'] ? '<i class="fas fa-file-pdf"></i> ' . (int) $r['files'] . ' PDF' : ''; ?></div></td>
                            <td><?php echo noticeCategoryPill($r['category']); ?></td>
                            <td><?php echo htmlspecialchars(noticeAudience($r)); ?></td>
                            <td><?php echo htmlspecialchars(date('d M Y', strtotime($r['publish_at']))); ?><div class="muted"><?php echo htmlspecialchars(date('h:i A', strtotime($r['publish_at']))); ?></div></td>
                            <td><?php echo $r['expires_at'] ? htmlspecialchars(date('d M Y', strtotime($r['expires_at']))) . '<div class="muted">' . htmlspecialchars(date('h:i A', strtotime($r['expires_at']))) . '</div>' : '<span class="muted">Never</span>'; ?></td>
                            <td><span class="nt-state" style="background: <?php echo $state_colors[$r['state']] ?? '#64748B'; ?>;"><?php echo htmlspecialchars(noticeStateLabel($r['state'])); ?></span></td>
                            <td><div class="ad-actions" style="flex-wrap:nowrap;max-width:none;">
                                <a class="ad-icon-btn" href="manage_notices.php?edit=<?php echo (int) $r['id']; ?>" title="Edit" aria-label="Edit <?php echo htmlspecialchars($r['title']); ?>"><i class="fas fa-pen"></i></a>
                                <a class="ad-icon-btn" href="../notice?id=<?php echo (int) $r['id']; ?>" target="_blank" rel="noopener" title="View (admins can preview drafts)" aria-label="View <?php echo htmlspecialchars($r['title']); ?>"><i class="fas fa-eye"></i></a>
                                <?php if ($r['state'] === 'draft'): ?><a class="ad-icon-btn ok" href="?action=publish&id=<?php echo (int) $r['id']; ?>" title="Publish" aria-label="Publish"><i class="fas fa-upload"></i></a>
                                <?php elseif ($r['state'] === 'archived' || $r['state'] === 'expired'): ?><a class="ad-icon-btn ok" href="?action=restore&id=<?php echo (int) $r['id']; ?>" title="Restore (publish again; clear the expiry date first if it has passed)" aria-label="Restore"><i class="fas fa-rotate-left"></i></a>
                                <?php else: ?><a class="ad-icon-btn" href="?action=archive&id=<?php echo (int) $r['id']; ?>" title="Move to the archive" aria-label="Archive"><i class="fas fa-box-archive"></i></a><?php endif; ?>
                                <a class="ad-icon-btn del" href="?action=delete&id=<?php echo (int) $r['id']; ?>" title="Delete" aria-label="Delete <?php echo htmlspecialchars($r['title']); ?>" onclick="return confirm('Delete this notice and its PDF files? This cannot be undone. (To hide it but keep it, use Archive.)')"><i class="fas fa-trash"></i></a>
                            </div></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($matching > $per_page): ?>
            <div class="nt-pager"><span><?php echo $matching; ?> notices</span><span style="display:flex;gap:8px;align-items:center;">
                <?php if ($page > 1): ?><a href="<?php echo htmlspecialchars($link(['page' => $page - 1])); ?>">&laquo; Previous</a><?php endif; ?>
                Page <?php echo $page; ?> of <?php echo $pages; ?>
                <?php if ($page < $pages): ?><a href="<?php echo htmlspecialchars($link(['page' => $page + 1])); ?>">Next &raquo;</a><?php endif; ?></span></div>
            <?php endif; ?>
        </div>
    </div>
</div>
</div>
<script src="assets/admin.js?v=<?php echo assetVersion('AdminCP/assets/admin.js'); ?>"></script>
</body>
</html>
