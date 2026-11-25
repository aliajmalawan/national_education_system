<?php
require_once '../includes/config.php';
require_once __DIR__ . '/includes/admin_guard.php';   // login check, idle timeout, CSRF protection

if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}
ensureAdmissionSchema();
ensureCampusSchema();
ensureOperationsSchema();

// Older approve / reject links keep working (and now leave a history entry)
if (isset($_GET['action'], $_GET['id']) && in_array($_GET['action'], ['approve', 'reject'], true)) {
    $legacy_id = (int) $_GET['id'];
    $legacy_ok = mysqli_query($conn, 'SELECT id FROM admissions WHERE id = ' . $legacy_id . adminScopeSql('campus_id'));
    if ($legacy_ok && mysqli_num_rows($legacy_ok) > 0) {   // a campus account can only act on its own campus's inquiries
        admissionChangeStatus($legacy_id, $_GET['action'] === 'approve' ? 'approved' : 'rejected', 'Changed from the inquiry list', $_SESSION['admin_name'] ?? 'Admin');
    }
    header('Location: manage_admissions.php');
    exit;
}

$statuses = admissionStatuses();
$classes = admissionClasses();
$campus_rows = [];
$cres = mysqli_query($conn, 'SELECT id, name FROM campuses WHERE 1=1' . adminScopeSql('id') . ' ORDER BY display_order ASC, id ASC');
while ($cres && ($c = mysqli_fetch_assoc($cres))) {
    $campus_rows[(int) $c['id']] = $c['name'];
}

// ---- filters (all optional, all GET so a filtered list can be bookmarked or shared) ----
$q = trim((string) ($_GET['q'] ?? ''));
$f_campus = (string) ($_GET['campus'] ?? '');
$f_status = (string) ($_GET['status'] ?? '');
$f_class = (string) ($_GET['class'] ?? '');
$f_from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : '';
$f_to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : '';

$where = [];
$params = [];
$types = '';
if ($q !== '') {
    $like = '%' . $q . '%';
    $where[] = '(a.reference_no LIKE ? OR a.student_name LIKE ? OR a.father_name LIKE ? OR a.phone LIKE ? OR a.email LIKE ?)';
    array_push($params, $like, $like, $like, $like, $like);
    $types .= 'sssss';
}
if ($f_campus === 'none') {
    $where[] = '(a.campus_id IS NULL OR a.campus_id = 0)';
} elseif ($f_campus !== '' && ctype_digit($f_campus)) {
    $where[] = 'a.campus_id = ?';
    $params[] = (int) $f_campus;
    $types .= 'i';
}
if ($f_status !== '' && isset($statuses[$f_status])) {
    $where[] = 'a.status = ?';
    $params[] = $f_status;
    $types .= 's';
} elseif ($f_status === 'open') {
    $where[] = "a.status IN ('pending','contacted','visit_scheduled','under_review')";
}
if ($f_class !== '') {
    $where[] = 'a.class_applying = ?';
    $params[] = $f_class;
    $types .= 's';
}
if ($f_from !== '') {
    $where[] = 'DATE(a.created_at) >= ?';
    $params[] = $f_from;
    $types .= 's';
}
if ($f_to !== '') {
    $where[] = 'DATE(a.created_at) <= ?';
    $params[] = $f_to;
    $types .= 's';
}
if (adminIsScoped()) {
    $where[] = 'a.campus_id = ' . adminCampusId();   // a Campus Administrator only ever sees their own campus
}
$where_sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

/** Runs a prepared statement with the filter values and returns its rows. */
function inquiryQuery($sql, $types, $params) {
    global $conn;
    $stmt = mysqli_prepare($conn, $sql);
    if ($types !== '') {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    return dbFetchAll($stmt);
}

// ---- CSV export of whatever the filters show ----
if (($_GET['export'] ?? '') === 'csv') {
    $res = inquiryQuery('SELECT a.*, c.name AS campus_name FROM admissions a LEFT JOIN campuses c ON c.id = a.campus_id' . $where_sql . ' ORDER BY a.created_at DESC', $types, $params);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="admission-inquiries-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // so Excel reads Urdu and other letters correctly
    fputcsv($out, ['Reference', 'Received', 'Student', 'Father / guardian', 'Date of birth', 'Gender', 'Phone', 'Email', 'Campus', 'Class', 'Previous school', 'Program', 'Address', 'Status', 'Message']);
    // a cell starting with = + - @ could run as a formula in Excel: prefix it so it stays plain text
    $safe = fn($v) => (is_string($v) && preg_match('/^[=+\-@\t\r]/', $v)) ? "'" . $v : $v;
    foreach ($res as $r) {
        fputcsv($out, array_map($safe, [$r['reference_no'], $r['created_at'], $r['student_name'], $r['father_name'], $r['dob'], $r['gender'], $r['phone'], $r['email'], $r['campus_name'], $r['class_applying'], $r['previous_school'], admissionProgramName($r['course_id']), $r['address'], admissionStatusLabel($r['status']), $r['message']]));
    }
    fclose($out);
    exit;
}

// ---- numbers for the cards and the campus-wise table (always for ALL inquiries, not the filtered list) ----
$count = function ($condition = '1=1') use ($conn) {
    $res = mysqli_query($conn, "SELECT COUNT(*) AS n FROM admissions WHERE ($condition)" . adminScopeSql('campus_id'));
    return $res ? (int) mysqli_fetch_assoc($res)['n'] : 0;
};
$total = $count();
$n_new = $count("status = 'pending'");
$n_progress = $count("status IN ('contacted','visit_scheduled','under_review')");
$n_accepted = $count("status = 'approved'");
$n_month = $count("created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')");
$by_campus = [];
$res = mysqli_query($conn, "SELECT campus_id, COUNT(*) total, SUM(status='pending') n_new, SUM(status IN ('contacted','visit_scheduled','under_review')) n_prog, SUM(status='approved') n_ok FROM admissions WHERE 1=1" . adminScopeSql('campus_id') . " GROUP BY campus_id");
while ($res && ($r = mysqli_fetch_assoc($res))) {
    $by_campus[(int) $r['campus_id']] = $r;
}

// ---- the list, 20 per page ----
$per_page = 20;
$page = max(1, (int) ($_GET['page'] ?? 1));
$cnt = inquiryQuery('SELECT COUNT(*) AS n FROM admissions a' . $where_sql, $types, $params);
$matching = (int) $cnt[0]['n'];
$pages = max(1, (int) ceil($matching / $per_page));
$page = min($page, $pages);
$offset = ($page - 1) * $per_page;
$list = inquiryQuery('SELECT a.*, c.name AS campus_name FROM admissions a LEFT JOIN campuses c ON c.id = a.campus_id' . $where_sql . ' ORDER BY a.created_at DESC LIMIT ' . $per_page . ' OFFSET ' . $offset, $types, $params);

/** Link to this page with the current filters, changed by $extra. */
$link = function (array $extra = []) {
    $keep = array_filter(['q' => $_GET['q'] ?? '', 'campus' => $_GET['campus'] ?? '', 'status' => $_GET['status'] ?? '', 'class' => $_GET['class'] ?? '', 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? ''], fn($v) => $v !== '');
    $merged = array_filter(array_merge($keep, $extra), fn($v) => $v !== '' && $v !== null);
    return 'manage_admissions.php' . ($merged ? '?' . http_build_query($merged) : '');
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>Admission Inquiries - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
    <style>
        .inq-filters { display: grid; grid-template-columns: 2fr repeat(3, 1fr) 1fr 1fr auto; gap: 12px; align-items: end; padding: 18px 24px; }
        .inq-filters .ad-field label { margin-bottom: 4px; }
        .inq-filters input[type=search], .inq-filters input[type=date], .inq-filters select { width: 100%; padding: 10px 12px; border: 1px solid #DCE6F0; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
        .inq-campus td, .inq-campus th { padding: 11px 16px; }
        .inq-pager { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; justify-content: space-between; padding: 16px 24px; border-top: 1px solid #eef0e6; font-size: 13.5px; color: #6b7064; }
        .inq-pager a, .inq-pager span.cur { padding: 6px 12px; border-radius: 8px; border: 1px solid #DCE6F0; background: #fff; color: var(--text); text-decoration: none; font-weight: 600; }
        .inq-pager span.cur { background: var(--primary-color); border-color: var(--primary-color); color: #fff; }
        .inq-new-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: var(--cyan); margin-right: 6px; }
        @media (max-width: 1100px) { .inq-filters { grid-template-columns: 1fr 1fr; } }
    </style>
</head>
<body style="background: var(--bg-light);">
<div class="admin-shell">
<?php $active_page = 'manage_admissions.php'; include 'includes/sidebar.php'; ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="main-content" role="main">
    <div class="container ad-wrap" style="padding: 30px 20px;">

        <div class="ad-head">
            <div class="ad-head-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-expanded="false" aria-controls="adminSidebar"><i class="fas fa-bars"></i></button>
                <div>
                    <h1>Admission Inquiries</h1>
                    <p><?php echo $total; ?> in total · <?php echo $n_month; ?> this month · <?php echo $n_new; ?> waiting for the first contact</p>
                </div>
            </div>
            <div class="ad-form-actions" style="padding:0;">
                <a class="ad-btn ghost" href="<?php echo htmlspecialchars($link(['export' => 'csv'])); ?>"><i class="fas fa-file-csv"></i> Export CSV</a>
                <a class="ad-btn ghost" href="../admission" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square"></i> Public form</a>
            </div>
        </div>

        <div class="ad-stats">
            <a class="ad-stat <?php echo $f_status === '' && $q === '' && $f_campus === '' ? 'is-active' : ''; ?>" href="manage_admissions.php"><i class="fas fa-inbox"></i><div><b><?php echo $total; ?></b><span>All inquiries</span></div></a>
            <a class="ad-stat warn <?php echo $f_status === 'pending' ? 'is-active' : ''; ?>" href="manage_admissions.php?status=pending"><i class="fas fa-bell"></i><div><b><?php echo $n_new; ?></b><span>New: need first contact</span></div></a>
            <a class="ad-stat <?php echo $f_status === 'open' ? 'is-active' : ''; ?>" href="manage_admissions.php?status=open"><i class="fas fa-hourglass-half"></i><div><b><?php echo $n_progress; ?></b><span>In progress</span></div></a>
            <a class="ad-stat good <?php echo $f_status === 'approved' ? 'is-active' : ''; ?>" href="manage_admissions.php?status=approved"><i class="fas fa-circle-check"></i><div><b><?php echo $n_accepted; ?></b><span>Accepted</span></div></a>
        </div>

        <?php if (!empty($campus_rows) || isset($by_campus[0])): ?>
        <div class="ad-panel">
            <div class="ad-panel-head"><h2><i class="fas fa-school"></i> Campus-wise inquiries</h2></div>
            <div class="ad-table-wrap" tabindex="0">
                <table class="ad-table inq-campus">
                    <thead><tr><th>Campus</th><th>Total</th><th>New</th><th>In progress</th><th>Accepted</th><th><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($campus_rows as $cid => $cname): $r = $by_campus[$cid] ?? ['total' => 0, 'n_new' => 0, 'n_prog' => 0, 'n_ok' => 0]; ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($cname); ?></strong></td>
                            <td><?php echo (int) $r['total']; ?></td><td><?php echo (int) $r['n_new']; ?></td><td><?php echo (int) $r['n_prog']; ?></td><td><?php echo (int) $r['n_ok']; ?></td>
                            <td style="text-align:right;"><a class="ad-icon-btn" href="manage_admissions.php?campus=<?php echo (int) $cid; ?>">View</a></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (isset($by_campus[0]) && (int) $by_campus[0]['total'] > 0): $r = $by_campus[0]; ?>
                        <tr>
                            <td><em>No campus chosen</em></td>
                            <td><?php echo (int) $r['total']; ?></td><td><?php echo (int) $r['n_new']; ?></td><td><?php echo (int) $r['n_prog']; ?></td><td><?php echo (int) $r['n_ok']; ?></td>
                            <td style="text-align:right;"><a class="ad-icon-btn" href="manage_admissions.php?campus=none">View</a></td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <div class="ad-panel">
            <form method="GET" class="inq-filters" role="search" aria-label="Filter inquiries">
                <div class="ad-field"><label for="fq">Search</label><input type="search" id="fq" name="q" placeholder="Reference, name, phone or email" value="<?php echo htmlspecialchars($q); ?>"></div>
                <div class="ad-field"><label for="fc">Campus</label>
                    <select id="fc" name="campus"><option value="">All campuses</option>
                        <?php foreach ($campus_rows as $cid => $cname): ?><option value="<?php echo (int) $cid; ?>" <?php echo $f_campus === (string) $cid ? 'selected' : ''; ?>><?php echo htmlspecialchars($cname); ?></option><?php endforeach; ?>
                        <option value="none" <?php echo $f_campus === 'none' ? 'selected' : ''; ?>>No campus chosen</option>
                    </select></div>
                <div class="ad-field"><label for="fs">Status</label>
                    <select id="fs" name="status"><option value="">All statuses</option><option value="open" <?php echo $f_status === 'open' ? 'selected' : ''; ?>>Open (not finished)</option>
                        <?php foreach ($statuses as $key => $info): ?><option value="<?php echo $key; ?>" <?php echo $f_status === $key ? 'selected' : ''; ?>><?php echo htmlspecialchars($info[0]); ?></option><?php endforeach; ?>
                    </select></div>
                <div class="ad-field"><label for="fl">Class</label>
                    <select id="fl" name="class"><option value="">All classes</option>
                        <?php foreach ($classes as $cl): ?><option value="<?php echo htmlspecialchars($cl); ?>" <?php echo $f_class === $cl ? 'selected' : ''; ?>><?php echo htmlspecialchars($cl); ?></option><?php endforeach; ?>
                    </select></div>
                <div class="ad-field"><label for="ff">From</label><input type="date" id="ff" name="from" value="<?php echo htmlspecialchars($f_from); ?>"></div>
                <div class="ad-field"><label for="ft">To</label><input type="date" id="ft" name="to" value="<?php echo htmlspecialchars($f_to); ?>"></div>
                <div class="ad-form-actions" style="padding:0;"><button type="submit" class="ad-btn primary"><i class="fas fa-filter"></i> Filter</button><?php if ($where): ?><a class="ad-btn ghost" href="manage_admissions.php">Reset</a><?php endif; ?></div>
            </form>

            <div class="ad-table-wrap" tabindex="0">
                <table class="ad-table inq-list">
                    <thead><tr><th>Reference</th><th>Student</th><th>Class</th><th>Campus</th><th>Phone</th><th>Received</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php if ($matching === 0): ?>
                        <tr><td colspan="8"><div class="ad-empty"><i class="fas fa-inbox"></i><?php echo $where ? 'No inquiries match these filters.' : 'No inquiries yet. They appear here as soon as a family submits the admission form.'; ?></div></td></tr>
                    <?php else: foreach ($list as $r): ?>
                        <tr>
                            <td><?php if ($r['status'] === 'pending'): ?><span class="inq-new-dot" title="New"></span><?php endif; ?><a href="view_inquiry.php?id=<?php echo (int) $r['id']; ?>"><strong><?php echo htmlspecialchars($r['reference_no']); ?></strong></a></td>
                            <td><strong><?php echo htmlspecialchars($r['student_name']); ?></strong><div class="muted">c/o <?php echo htmlspecialchars($r['father_name']); ?></div></td>
                            <td><?php echo htmlspecialchars($r['class_applying'] ?: admissionProgramName($r['course_id'])); ?></td>
                            <td><?php echo $r['campus_name'] ? htmlspecialchars($r['campus_name']) : '<span class="muted">-</span>'; ?></td>
                            <td><a href="tel:<?php echo htmlspecialchars(preg_replace('/[^0-9+]/', '', $r['phone'])); ?>"><?php echo htmlspecialchars($r['phone']); ?></a></td>
                            <td><?php echo htmlspecialchars(date('d M Y', strtotime($r['created_at']))); ?><div class="muted"><?php echo htmlspecialchars(date('h:i A', strtotime($r['created_at']))); ?></div></td>
                            <td><?php echo admissionStatusPill($r['status']); ?></td>
                            <td><div class="ad-actions"><a class="ad-icon-btn" href="view_inquiry.php?id=<?php echo (int) $r['id']; ?>" title="Open this inquiry" aria-label="Open inquiry <?php echo htmlspecialchars($r['reference_no']); ?>"><i class="fas fa-eye"></i></a><a class="ad-icon-btn" href="view_inquiry.php?id=<?php echo (int) $r['id']; ?>&print=1" target="_blank" rel="noopener" title="Print this inquiry" aria-label="Print inquiry <?php echo htmlspecialchars($r['reference_no']); ?>"><i class="fas fa-print"></i></a></div></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($matching > 0): ?>
            <div class="inq-pager">
                <span>Showing <?php echo $offset + 1; ?>&ndash;<?php echo min($offset + $per_page, $matching); ?> of <?php echo $matching; ?></span>
                <span style="display:flex;gap:6px;flex-wrap:wrap;">
                    <?php if ($page > 1): ?><a href="<?php echo htmlspecialchars($link(['page' => $page - 1])); ?>">&laquo; Previous</a><?php endif; ?>
                    <span class="cur">Page <?php echo $page; ?> of <?php echo $pages; ?></span>
                    <?php if ($page < $pages): ?><a href="<?php echo htmlspecialchars($link(['page' => $page + 1])); ?>">Next &raquo;</a><?php endif; ?>
                </span>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
</div>
<script src="assets/admin.js?v=<?php echo assetVersion('AdminCP/assets/admin.js'); ?>"></script>
</body>
</html>
