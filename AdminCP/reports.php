<?php
require_once '../includes/config.php';
require_once __DIR__ . '/includes/admin_guard.php';   // login check, idle timeout, CSRF protection, role and campus rules

if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}
requireAdminRole(['super_admin', 'admin', 'campus_admin']);
ensureOperationsSchema();
ensureCampusSchema();
ensureAdmissionSchema();
ensureContactSchema();
ensureNoticeSchema();

$scoped = adminIsScoped();
$classes_order = admissionClasses();

// the campuses this account may see
$campuses = [];
$res = mysqli_query($conn, 'SELECT id, name, status FROM campuses WHERE 1=1' . adminScopeSql('id') . ' ORDER BY display_order ASC, id ASC');
while ($res && ($c = mysqli_fetch_assoc($res))) {
    $campuses[(int) $c['id']] = $c;
}

/** campus_id => row, for one grouped query (every query is limited to the account's own campus when it has one). */
$grouped = function ($sql) use ($conn) {
    $out = [];
    try {
        $r = mysqli_query($conn, $sql);
        while ($r && ($row = mysqli_fetch_assoc($r))) {
            $out[(int) $row['campus_id']] = $row;
        }
    } catch (mysqli_sql_exception $e) {
    }
    return $out;
};

$students = $grouped("SELECT campus_id, SUM(status = 'active') AS active, SUM(status = 'active' AND gender = 'Male') AS male, SUM(status = 'active' AND gender = 'Female') AS female, COUNT(*) AS total FROM students WHERE 1=1" . adminScopeSql('campus_id') . ' GROUP BY campus_id');
$staff = $grouped("SELECT campus_id, SUM(status = 'active' AND staff_type = 'teaching') AS teaching, SUM(status = 'active' AND staff_type = 'non_teaching') AS non_teaching FROM staff WHERE 1=1" . adminScopeSql('campus_id') . ' GROUP BY campus_id');
$inq = $grouped("SELECT IFNULL(campus_id, 0) AS campus_id, COUNT(*) AS total, SUM(status = 'pending') AS n_new, SUM(status = 'approved') AS accepted FROM admissions WHERE 1=1" . adminScopeSql('campus_id') . ' GROUP BY IFNULL(campus_id, 0)');
$msgs = $grouped("SELECT IFNULL(campus_id, 0) AS campus_id, COUNT(*) AS total, SUM(status = 'unread') AS unread FROM contacts WHERE 1=1" . adminScopeSql('campus_id') . ' GROUP BY IFNULL(campus_id, 0)');
$notice_targeted = $grouped('SELECT nc.campus_id, COUNT(DISTINCT n.id) AS live FROM notices n JOIN notice_campuses nc ON nc.notice_id = n.id WHERE ' . noticeLiveSql('n') . adminScopeSql('nc.campus_id') . ' GROUP BY nc.campus_id');
$all_campus_live = 0;
try {
    $r = mysqli_query($conn, 'SELECT COUNT(*) AS n FROM notices n WHERE ' . noticeLiveSql('n') . ' AND NOT EXISTS (SELECT 1 FROM notice_campuses x WHERE x.notice_id = n.id)');
    $all_campus_live = $r ? (int) mysqli_fetch_assoc($r)['n'] : 0;
} catch (mysqli_sql_exception $e) {
}

// students by class and campus
$class_rows = [];
$res = mysqli_query($conn, "SELECT campus_id, class_name, COUNT(*) AS n FROM students WHERE status = 'active'" . adminScopeSql('campus_id') . ' GROUP BY campus_id, class_name');
while ($res && ($r = mysqli_fetch_assoc($res))) {
    $class_rows[$r['class_name']][(int) $r['campus_id']] = (int) $r['n'];
}
$class_names = array_values(array_unique(array_merge(array_intersect($classes_order, array_keys($class_rows)), array_diff(array_keys($class_rows), $classes_order))));

// inquiries by status and campus
$status_rows = [];
$res = mysqli_query($conn, 'SELECT IFNULL(campus_id, 0) AS campus_id, status, COUNT(*) AS n FROM admissions WHERE 1=1' . adminScopeSql('campus_id') . ' GROUP BY IFNULL(campus_id, 0), status');
while ($res && ($r = mysqli_fetch_assoc($res))) {
    $status_rows[$r['status']][(int) $r['campus_id']] = (int) $r['n'];
}

$g = fn($arr, $cid, $key) => (int) ($arr[$cid][$key] ?? 0);
$summary = [];
foreach ($campuses as $cid => $c) {
    $summary[] = [
        'name' => $c['name'] . ($c['status'] !== 'active' ? ' (inactive)' : ''), 'id' => $cid,
        'students' => $g($students, $cid, 'active'), 'male' => $g($students, $cid, 'male'), 'female' => $g($students, $cid, 'female'),
        'teaching' => $g($staff, $cid, 'teaching'), 'non_teaching' => $g($staff, $cid, 'non_teaching'),
        'inq_total' => $g($inq, $cid, 'total'), 'inq_new' => $g($inq, $cid, 'n_new'), 'inq_ok' => $g($inq, $cid, 'accepted'),
        'unread' => $g($msgs, $cid, 'unread'), 'notices' => $all_campus_live + $g($notice_targeted, $cid, 'live'),
    ];
}
$unassigned = null;
if (!$scoped && (isset($inq[0]) || isset($msgs[0]))) {
    $unassigned = ['name' => 'No campus chosen (head office / general)', 'id' => 0, 'students' => 0, 'male' => 0, 'female' => 0, 'teaching' => 0, 'non_teaching' => 0,
        'inq_total' => $g($inq, 0, 'total'), 'inq_new' => $g($inq, 0, 'n_new'), 'inq_ok' => $g($inq, 0, 'accepted'), 'unread' => $g($msgs, 0, 'unread'), 'notices' => null];
}
$all_rows = $summary;
if ($unassigned) {
    $all_rows[] = $unassigned;
}
$totals = array_fill_keys(['students', 'male', 'female', 'teaching', 'non_teaching', 'inq_total', 'inq_new', 'inq_ok', 'unread'], 0);
foreach ($all_rows as $r) {
    foreach ($totals as $k => $v) {
        $totals[$k] += $r[$k];
    }
}
$max_students = max(1, ...array_map(fn($r) => $r['students'], $all_rows ?: [['students' => 1]]));

// ---- CSV downloads ----
$export = (string) ($_GET['export'] ?? '');
if ($export === 'summary' || $export === 'classes') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="report-' . $export . '-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    if ($export === 'summary') {
        fputcsv($out, ['Campus', 'Active students', 'Male', 'Female', 'Teaching staff', 'Non-teaching staff', 'Inquiries', 'New inquiries', 'Accepted', 'Unread messages', 'Live notices']);
        foreach ($all_rows as $r) {
            fputcsv($out, [$r['name'], $r['students'], $r['male'], $r['female'], $r['teaching'], $r['non_teaching'], $r['inq_total'], $r['inq_new'], $r['inq_ok'], $r['unread'], $r['notices'] ?? '']);
        }
        if (!$scoped) {
            fputcsv($out, ['TOTAL', $totals['students'], $totals['male'], $totals['female'], $totals['teaching'], $totals['non_teaching'], $totals['inq_total'], $totals['inq_new'], $totals['inq_ok'], $totals['unread'], '']);
        }
    } else {
        fputcsv($out, array_merge(['Class'], array_map(fn($c) => $c['name'], $campuses), ['Total']));
        foreach ($class_names as $cl) {
            $row = [$cl];
            $sum = 0;
            foreach ($campuses as $cid => $c) {
                $n = $class_rows[$cl][$cid] ?? 0;
                $row[] = $n;
                $sum += $n;
            }
            fputcsv($out, array_merge($row, [$sum]));
        }
    }
    fclose($out);
    exit;
}
$statuses = admissionStatuses();
$col_totals = [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>Reports - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
    <style>
        .rp-table td, .rp-table th { text-align: right; white-space: nowrap; }
        .rp-table td:first-child, .rp-table th:first-child { text-align: left; white-space: normal; min-width: 200px; }
        .rp-table tfoot td { font-weight: 700; background: #f6f7ee; border-top: 2px solid #001C3E; }
        .rp-bar { display: inline-block; height: 8px; border-radius: 4px; background: var(--cyan); vertical-align: middle; margin-left: 8px; min-width: 2px; }
        .ad-table.rp-table { min-width: 880px; }
        .rp-note { color: #6b7064; font-size: 13px; margin: 0 0 18px; }
        @media print { .admin-shell .sidebar, .sidebar-backdrop, .ad-form-actions, .sidebar-toggle { display: none !important; } .main-content { margin: 0 !important; } }
    </style>
</head>
<body style="background: var(--bg-light);">
<div class="admin-shell">
<?php $active_page = 'reports.php'; include 'includes/sidebar.php'; ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="main-content" role="main">
    <div class="container ad-wrap" style="padding: 30px 20px;">

        <div class="ad-head">
            <div class="ad-head-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-expanded="false" aria-controls="adminSidebar"><i class="fas fa-bars"></i></button>
                <div>
                    <h1><?php echo $scoped ? htmlspecialchars(reset($campuses)['name'] ?? 'Campus') . ' report' : 'Consolidated report'; ?></h1>
                    <p><?php echo $scoped ? 'Records of your campus only.' : 'All campuses side by side.'; ?> Figures are live, as of <?php echo date('d M Y, h:i A'); ?>.</p>
                </div>
            </div>
            <div class="ad-form-actions" style="padding:0;">
                <button type="button" class="ad-btn primary" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
                <a class="ad-btn ghost" href="reports.php?export=summary"><i class="fas fa-file-csv"></i> Summary CSV</a>
                <a class="ad-btn ghost" href="reports.php?export=classes"><i class="fas fa-file-csv"></i> Classes CSV</a>
            </div>
        </div>

        <div class="ad-stats">
            <a class="ad-stat" href="manage_students.php?status=active"><i class="fas fa-children"></i><div><b><?php echo $totals['students']; ?></b><span>Active students</span></div></a>
            <a class="ad-stat" href="manage_staff.php?status=active"><i class="fas fa-people-group"></i><div><b><?php echo $totals['teaching'] + $totals['non_teaching']; ?></b><span>Active staff</span></div></a>
            <a class="ad-stat warn" href="manage_admissions.php?status=pending"><i class="fas fa-bell"></i><div><b><?php echo $totals['inq_new']; ?></b><span>New inquiries</span></div></a>
            <a class="ad-stat good" href="manage_admissions.php?status=approved"><i class="fas fa-circle-check"></i><div><b><?php echo $totals['inq_ok']; ?></b><span>Accepted inquiries</span></div></a>
        </div>

        <div class="ad-panel">
            <div class="ad-panel-head"><h2><i class="fas fa-table"></i> <?php echo $scoped ? 'Campus summary' : 'Campus-wise summary'; ?></h2></div>
            <div class="ad-table-wrap" tabindex="0">
                <table class="ad-table rp-table">
                    <thead><tr><th>Campus</th><th>Students</th><th>Male</th><th>Female</th><th>Teaching</th><th>Non-teaching</th><th>Inquiries</th><th>New</th><th>Accepted</th><th>Unread messages</th><th>Live notices</th></tr></thead>
                    <tbody>
                    <?php if (empty($all_rows)): ?><tr><td colspan="11"><div class="ad-empty"><i class="fas fa-school"></i>No campuses yet.</div></td></tr><?php endif; ?>
                    <?php foreach ($all_rows as $r): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($r['name']); ?></strong></td>
                            <td><?php echo $r['students']; ?><span class="rp-bar" style="width: <?php echo (int) round($r['students'] / $max_students * 70); ?>px;"></span></td>
                            <td><?php echo $r['male']; ?></td><td><?php echo $r['female']; ?></td>
                            <td><?php echo $r['teaching']; ?></td><td><?php echo $r['non_teaching']; ?></td>
                            <td><?php echo $r['inq_total']; ?></td><td><?php echo $r['inq_new']; ?></td><td><?php echo $r['inq_ok']; ?></td>
                            <td><?php echo $r['unread']; ?></td><td><?php echo $r['notices'] === null ? '<span class="muted">-</span>' : (int) $r['notices']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <?php if (!$scoped && !empty($all_rows)): ?>
                    <tfoot><tr><td>Total, all campuses</td><td><?php echo $totals['students']; ?></td><td><?php echo $totals['male']; ?></td><td><?php echo $totals['female']; ?></td><td><?php echo $totals['teaching']; ?></td><td><?php echo $totals['non_teaching']; ?></td><td><?php echo $totals['inq_total']; ?></td><td><?php echo $totals['inq_new']; ?></td><td><?php echo $totals['inq_ok']; ?></td><td><?php echo $totals['unread']; ?></td><td></td></tr></tfoot>
                    <?php endif; ?>
                </table>
            </div>
        </div>

        <div class="ad-panel">
            <div class="ad-panel-head"><h2><i class="fas fa-children"></i> Active students by class</h2></div>
            <div class="ad-table-wrap" tabindex="0">
                <table class="ad-table rp-table">
                    <thead><tr><th>Class</th><?php foreach ($campuses as $c): ?><th><?php echo htmlspecialchars($c['name']); ?></th><?php endforeach; ?><?php if (count($campuses) > 1): ?><th>Total</th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php if (empty($class_names)): ?><tr><td colspan="<?php echo count($campuses) + 2; ?>"><div class="ad-empty"><i class="fas fa-children"></i>No active students yet.</div></td></tr><?php endif; ?>
                    <?php foreach ($class_names as $cl): $sum = 0; ?>
                        <tr><td><strong><?php echo htmlspecialchars($cl); ?></strong></td>
                        <?php foreach ($campuses as $cid => $c): $n = $class_rows[$cl][$cid] ?? 0; $sum += $n; $col_totals[$cid] = ($col_totals[$cid] ?? 0) + $n; ?><td><?php echo $n ?: '<span class="muted">-</span>'; ?></td><?php endforeach; ?>
                        <?php if (count($campuses) > 1): ?><td><strong><?php echo $sum; ?></strong></td><?php endif; ?></tr>
                    <?php endforeach; ?>
                    </tbody>
                    <?php if (!empty($class_names)): ?><tfoot><tr><td>Total</td><?php foreach ($campuses as $cid => $c): ?><td><?php echo (int) ($col_totals[$cid] ?? 0); ?></td><?php endforeach; ?><?php if (count($campuses) > 1): ?><td><?php echo array_sum($col_totals); ?></td><?php endif; ?></tr></tfoot><?php endif; ?>
                </table>
            </div>
        </div>

        <div class="ad-panel">
            <div class="ad-panel-head"><h2><i class="fas fa-inbox"></i> Admission inquiries by status</h2></div>
            <div class="ad-table-wrap" tabindex="0">
                <table class="ad-table rp-table">
                    <thead><tr><th>Status</th><?php foreach ($campuses as $c): ?><th><?php echo htmlspecialchars($c['name']); ?></th><?php endforeach; ?><?php if (!$scoped): ?><th>No campus</th><th>Total</th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($statuses as $key => $info): $sum = 0; ?>
                        <tr><td><?php echo admissionStatusPill($key); ?></td>
                        <?php foreach ($campuses as $cid => $c): $n = $status_rows[$key][$cid] ?? 0; $sum += $n; ?><td><?php echo $n ?: '<span class="muted">-</span>'; ?></td><?php endforeach; ?>
                        <?php if (!$scoped): $n0 = $status_rows[$key][0] ?? 0; $sum += $n0; ?><td><?php echo $n0 ?: '<span class="muted">-</span>'; ?></td><td><strong><?php echo $sum; ?></strong></td><?php endif; ?></tr>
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
