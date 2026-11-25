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

$statuses = staffStatuses();
$types = staffTypes();
$scoped = adminIsScoped();
$can_delete = !$scoped;

$campus_rows = [];
$cres = mysqli_query($conn, 'SELECT id, name FROM campuses WHERE 1=1' . adminScopeSql('id') . ' ORDER BY display_order ASC, id ASC');
while ($cres && ($c = mysqli_fetch_assoc($cres))) {
    $campus_rows[(int) $c['id']] = $c['name'];
}

$flash = ['saved' => 'Staff record saved.', 'deleted' => 'Staff record deleted.'];
$message = $flash[$_GET['msg'] ?? ''] ?? '';
$message_ok = true;

function staffLoad($id) {
    global $conn;
    $stmt = mysqli_prepare($conn, 'SELECT s.*, c.name AS campus_name FROM staff s LEFT JOIN campuses c ON c.id = s.campus_id WHERE s.id = ?' . adminScopeSql('s.campus_id'));
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $row = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
    return $row;
}

if (isset($_GET['action'], $_GET['id']) && $_GET['action'] === 'delete') {
    if (!$can_delete) {
        adminDeny('Campus administrators cannot delete staff records. Change the status to Left instead.');
    }
    $id = (int) $_GET['id'];
    $stmt = mysqli_prepare($conn, 'DELETE FROM staff WHERE id = ?');
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    header('Location: manage_staff.php?msg=deleted');
    exit;
}

$edit = null;
$show_form = isset($_GET['new']) || isset($_GET['edit']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['staff_id'] ?? 0);
    $existing = $id ? staffLoad($id) : null;
    $name = trim((string) ($_POST['name'] ?? ''));
    $designation = trim((string) ($_POST['designation'] ?? ''));
    $type = isset($types[$_POST['staff_type'] ?? '']) ? $_POST['staff_type'] : '';
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $joined = trim((string) ($_POST['joined_on'] ?? ''));
    $status = isset($statuses[$_POST['status'] ?? '']) ? $_POST['status'] : 'active';
    $notes = trim((string) ($_POST['notes'] ?? ''));
    $campus_id = $scoped ? adminCampusId() : (int) ($_POST['campus_id'] ?? 0);   // a campus account can only save into its own campus

    $name_pattern = '/^[\p{L}\p{M}][\p{L}\p{M}\s.\'\x{2019}-]{1,99}$/u';
    $error = '';
    if ($id && !$existing) {
        $error = 'That staff record does not exist.';
    } elseif (!preg_match($name_pattern, $name)) {
        $error = 'Please enter the name using letters only.';
    } elseif ($designation === '' || mb_strlen($designation) > 100) {
        $error = 'Please enter the designation.';
    } elseif ($type === '') {
        $error = 'Please choose the staff type.';
    } elseif (!isset($campus_rows[$campus_id])) {
        $error = 'Please choose a campus.';
    } elseif ($joined !== '' && !(($d = DateTime::createFromFormat('Y-m-d', $joined)) && $d->format('Y-m-d') === $joined)) {
        $error = 'Please enter a valid joining date.';
    } elseif ($phone !== '' && !preg_match('/^\+?[0-9]{10,13}$/', preg_replace('/[\s()-]+/', '', $phone))) {
        $error = 'Please enter a valid phone number (for example 03001234567).';
    } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    }
    if ($error === '') {
        $by = $_SESSION['admin_name'] ?? 'Admin';
        $joined_v = $joined !== '' ? $joined : null;
        if ($id) {
            $stmt = mysqli_prepare($conn, 'UPDATE staff SET campus_id=?, name=?, designation=?, staff_type=?, phone=?, email=?, joined_on=?, status=?, notes=? WHERE id=?' . adminScopeSql('campus_id'));
            mysqli_stmt_bind_param($stmt, 'issssssssi', $campus_id, $name, $designation, $type, $phone, $email, $joined_v, $status, $notes, $id);
            mysqli_stmt_execute($stmt);
        } else {
            $stmt = mysqli_prepare($conn, 'INSERT INTO staff (campus_id, name, designation, staff_type, phone, email, joined_on, status, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($stmt, 'isssssssss', $campus_id, $name, $designation, $type, $phone, $email, $joined_v, $status, $notes, $by);
            mysqli_stmt_execute($stmt);
            $new_id = (int) mysqli_insert_id($conn);
            $emp = staffEmployeeNo($new_id);
            $up = mysqli_prepare($conn, 'UPDATE staff SET employee_no = ? WHERE id = ?');
            mysqli_stmt_bind_param($up, 'si', $emp, $new_id);
            mysqli_stmt_execute($up);
        }
        header('Location: manage_staff.php?msg=saved');
        exit;
    }
    $message = $error;
    $message_ok = false;
    $show_form = true;
    $edit = ['id' => $id, 'name' => $name, 'designation' => $designation, 'staff_type' => $type, 'phone' => $phone, 'email' => $email, 'joined_on' => $joined, 'status' => $status, 'notes' => $notes, 'campus_id' => $campus_id];
}
if ($edit === null && !empty($_GET['edit'])) {
    $edit = staffLoad((int) $_GET['edit']);
    if (!$edit) {
        http_response_code(404);
        $message = 'That staff record was not found.';
        $message_ok = false;
        $show_form = false;
    }
}
$val = fn($k, $d = '') => htmlspecialchars((string) ($edit[$k] ?? $d));

$q = trim((string) ($_GET['q'] ?? ''));
$f_campus = $scoped ? (string) adminCampusId() : (string) ($_GET['campus'] ?? '');
$f_type = isset($types[$_GET['type'] ?? '']) ? $_GET['type'] : '';
$f_status = isset($statuses[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$where = ['1=1' . adminScopeSql('s.campus_id')];
$params = [];
$bind = '';
if ($q !== '') {
    $like = '%' . $q . '%';
    $where[] = '(s.name LIKE ? OR s.designation LIKE ? OR s.employee_no LIKE ? OR s.phone LIKE ?)';
    array_push($params, $like, $like, $like, $like);
    $bind .= 'ssss';
}
if (!$scoped && $f_campus !== '' && ctype_digit($f_campus)) {
    $where[] = 's.campus_id = ?';
    $params[] = (int) $f_campus;
    $bind .= 'i';
}
if ($f_type !== '') {
    $where[] = 's.staff_type = ?';
    $params[] = $f_type;
    $bind .= 's';
}
if ($f_status !== '') {
    $where[] = 's.status = ?';
    $params[] = $f_status;
    $bind .= 's';
}
$where_sql = ' WHERE ' . implode(' AND ', $where);
$run = function ($sql) use ($conn, $bind, $params) {
    $stmt = mysqli_prepare($conn, $sql);
    if ($bind !== '') {
        mysqli_stmt_bind_param($stmt, $bind, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $rows = dbFetchAll($stmt);
    mysqli_stmt_close($stmt);
    return $rows;
};

if (($_GET['export'] ?? '') === 'csv') {
    $rows = $run('SELECT s.*, c.name AS campus_name FROM staff s LEFT JOIN campuses c ON c.id = s.campus_id' . $where_sql . ' ORDER BY c.display_order, s.name');
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="staff-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Employee no', 'Name', 'Designation', 'Type', 'Campus', 'Phone', 'Email', 'Joined on', 'Status']);
    $safe = fn($v) => (is_string($v) && preg_match('/^[=+\-@\t\r]/', $v)) ? "'" . $v : $v;
    foreach ($rows as $r) {
        fputcsv($out, array_map($safe, [$r['employee_no'], $r['name'], $r['designation'], $types[$r['staff_type']] ?? $r['staff_type'], $r['campus_name'], $r['phone'], $r['email'], $r['joined_on'], $statuses[$r['status']] ?? $r['status']]));
    }
    fclose($out);
    exit;
}

$scope_all = '1=1' . adminScopeSql('campus_id');
$num = function ($extra) use ($conn, $scope_all) {
    $r = mysqli_query($conn, "SELECT COUNT(*) AS n FROM staff WHERE $scope_all $extra");
    return $r ? (int) mysqli_fetch_assoc($r)['n'] : 0;
};
$n_all = $num('');
$n_teach = $num("AND status = 'active' AND staff_type = 'teaching'");
$n_non = $num("AND status = 'active' AND staff_type = 'non_teaching'");
$n_other = $num("AND status IN ('on_leave','left')");
$by_campus = [];
if (!$scoped) {
    $r = mysqli_query($conn, "SELECT campus_id, SUM(status='active' AND staff_type='teaching') AS teaching, SUM(status='active' AND staff_type='non_teaching') AS non_teaching, COUNT(*) AS total FROM staff GROUP BY campus_id");
    while ($r && ($row = mysqli_fetch_assoc($r))) {
        $by_campus[(int) $row['campus_id']] = $row;
    }
}
$per_page = 25;
$page = max(1, (int) ($_GET['page'] ?? 1));
$matching = (int) $run('SELECT COUNT(*) AS n FROM staff s' . $where_sql)[0]['n'];
$pages = max(1, (int) ceil($matching / $per_page));
$page = min($page, $pages);
$list = $run('SELECT s.*, c.name AS campus_name FROM staff s LEFT JOIN campuses c ON c.id = s.campus_id' . $where_sql . ' ORDER BY s.created_at DESC, s.id DESC LIMIT ' . $per_page . ' OFFSET ' . (($page - 1) * $per_page));
$link = function (array $extra = []) {
    $keep = array_filter(['q' => $_GET['q'] ?? '', 'campus' => $_GET['campus'] ?? '', 'type' => $_GET['type'] ?? '', 'status' => $_GET['status'] ?? ''], fn($v) => $v !== '');
    $m = array_filter(array_merge($keep, $extra), fn($v) => $v !== '' && $v !== null);
    return 'manage_staff.php' . ($m ? '?' . http_build_query($m) : '');
};
$pill = ['active' => '#07823D', 'on_leave' => '#9A5B00', 'left' => '#C5161D'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>Staff - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
    <style>
        .sf-form .ad-field input[type=text], .sf-form .ad-field input[type=date], .sf-form .ad-field input[type=email], .sf-form .ad-field select, .sf-form .ad-field textarea,
        .sf-filters input[type=search], .sf-filters select { width: 100%; padding: 10px 12px; border: 1px solid #DCE6F0; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
        .sf-filters { display: grid; grid-template-columns: 2fr repeat(3, 1fr) auto; gap: 12px; align-items: end; padding: 18px 24px; }
        .sf-pill { display: inline-block; padding: 4px 11px; border-radius: 8px; color: #fff; font-size: 12px; font-weight: 600; white-space: nowrap; }
        .ad-table.sf-list { min-width: 900px; }
        .sf-pager { display: flex; gap: 8px; justify-content: space-between; align-items: center; padding: 16px 24px; border-top: 1px solid #eef0e6; font-size: 13.5px; color: #6b7064; }
        .sf-pager a { padding: 6px 12px; border-radius: 8px; border: 1px solid #DCE6F0; background: #fff; color: var(--text); text-decoration: none; font-weight: 600; }
        @media (max-width: 1000px) { .sf-filters { grid-template-columns: 1fr 1fr; } }
    </style>
</head>
<body style="background: var(--bg-light);">
<div class="admin-shell">
<?php $active_page = 'manage_staff.php'; include 'includes/sidebar.php'; ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="main-content" role="main">
    <div class="container ad-wrap" style="padding: 30px 20px;">

        <div class="ad-head">
            <div class="ad-head-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-expanded="false" aria-controls="adminSidebar"><i class="fas fa-bars"></i></button>
                <div><h1>Staff</h1><p><?php echo $scoped ? 'Staff of your campus.' : 'Staff of every campus.'; ?> These are internal records; the public <a href="manage_faculty.php">Faculty</a> page is managed separately.</p></div>
            </div>
            <div class="ad-form-actions" style="padding:0;">
                <a class="ad-btn primary" href="manage_staff.php?new=1"><i class="fas fa-user-plus"></i> New staff member</a>
                <a class="ad-btn ghost" href="<?php echo htmlspecialchars($link(['export' => 'csv'])); ?>"><i class="fas fa-file-csv"></i> Export CSV</a>
            </div>
        </div>

        <?php if ($message): ?><div class="ad-alert <?php echo $message_ok ? 'ok' : 'bad'; ?>" role="status"><i class="fas fa-<?php echo $message_ok ? 'circle-check' : 'triangle-exclamation'; ?>"></i> <?php echo htmlspecialchars($message); ?></div><?php endif; ?>

        <?php if ($show_form): ?>
        <div class="ad-panel sf-form">
            <div class="ad-panel-head"><h2><i class="fas fa-people-group"></i> <?php echo !empty($edit['id']) ? 'Edit staff member' . (!empty($edit['employee_no']) ? ' ' . htmlspecialchars($edit['employee_no']) : '') : 'New staff member'; ?></h2><a class="ad-btn ghost" href="manage_staff.php">Cancel</a></div>
            <div class="ad-panel-body">
                <form method="POST">
                    <input type="hidden" name="staff_id" value="<?php echo (int) ($edit['id'] ?? 0); ?>">
                    <div class="ad-grid c3">
                        <div class="ad-field"><label for="f_name">Name *</label><input type="text" id="f_name" name="name" required maxlength="100" value="<?php echo $val('name'); ?>"></div>
                        <div class="ad-field"><label for="f_des">Designation *</label><input type="text" id="f_des" name="designation" required maxlength="100" placeholder="e.g., Mathematics teacher" value="<?php echo $val('designation'); ?>"></div>
                        <div class="ad-field"><label for="f_type">Staff type *</label><select id="f_type" name="staff_type" required><option value="">Choose</option><?php foreach ($types as $k => $lab): ?><option value="<?php echo $k; ?>" <?php echo ($edit['staff_type'] ?? '') === $k ? 'selected' : ''; ?>><?php echo $lab; ?></option><?php endforeach; ?></select></div>
                        <div class="ad-field"><label for="f_campus">Campus *</label>
                            <?php if ($scoped): ?><input type="text" id="f_campus" value="<?php echo htmlspecialchars(reset($campus_rows) ?: ''); ?>" disabled><small>You can only add staff to your own campus.</small>
                            <?php else: ?><select id="f_campus" name="campus_id" required><option value="">Choose a campus</option><?php foreach ($campus_rows as $cid => $cname): ?><option value="<?php echo (int) $cid; ?>" <?php echo (int) ($edit['campus_id'] ?? ($_GET['campus'] ?? 0)) === (int) $cid ? 'selected' : ''; ?>><?php echo htmlspecialchars($cname); ?></option><?php endforeach; ?></select><?php endif; ?></div>
                        <div class="ad-field"><label for="f_phone">Phone</label><input type="text" id="f_phone" name="phone" maxlength="20" value="<?php echo $val('phone'); ?>"></div>
                        <div class="ad-field"><label for="f_email">Email</label><input type="email" id="f_email" name="email" maxlength="100" value="<?php echo $val('email'); ?>"></div>
                        <div class="ad-field"><label for="f_join">Joined on</label><input type="date" id="f_join" name="joined_on" value="<?php echo $val('joined_on'); ?>"></div>
                        <div class="ad-field"><label for="f_status">Status</label><select id="f_status" name="status"><?php foreach ($statuses as $k => $lab): ?><option value="<?php echo $k; ?>" <?php echo ($edit['status'] ?? 'active') === $k ? 'selected' : ''; ?>><?php echo $lab; ?></option><?php endforeach; ?></select></div>
                    </div>
                    <div class="ad-field" style="margin-bottom:18px;"><label for="f_notes">Notes</label><textarea id="f_notes" name="notes" rows="3" maxlength="2000"><?php echo $val('notes'); ?></textarea></div>
                    <div class="ad-form-actions"><button type="submit" class="ad-btn primary"><i class="fas fa-save"></i> Save</button><a class="ad-btn ghost" href="manage_staff.php">Cancel</a></div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <div class="ad-stats">
            <a class="ad-stat" href="manage_staff.php"><i class="fas fa-people-group"></i><div><b><?php echo $n_all; ?></b><span>All records</span></div></a>
            <a class="ad-stat good <?php echo $f_type === 'teaching' ? 'is-active' : ''; ?>" href="manage_staff.php?type=teaching&status=active"><i class="fas fa-chalkboard-user"></i><div><b><?php echo $n_teach; ?></b><span>Teaching (active)</span></div></a>
            <a class="ad-stat <?php echo $f_type === 'non_teaching' ? 'is-active' : ''; ?>" href="manage_staff.php?type=non_teaching&status=active"><i class="fas fa-briefcase"></i><div><b><?php echo $n_non; ?></b><span>Non-teaching (active)</span></div></a>
            <a class="ad-stat warn" href="manage_staff.php?status=left"><i class="fas fa-user-clock"></i><div><b><?php echo $n_other; ?></b><span>On leave / left</span></div></a>
        </div>

        <?php if (!$scoped && !empty($campus_rows)): ?>
        <div class="ad-panel">
            <div class="ad-panel-head"><h2><i class="fas fa-school"></i> Campus-wise staff</h2></div>
            <div class="ad-table-wrap" tabindex="0"><table class="ad-table">
                <thead><tr><th>Campus</th><th>Teaching</th><th>Non-teaching</th><th>All records</th><th><span class="sr-only">View</span></th></tr></thead>
                <tbody><?php foreach ($campus_rows as $cid => $cname): $r = $by_campus[$cid] ?? ['teaching' => 0, 'non_teaching' => 0, 'total' => 0]; ?>
                    <tr><td><strong><?php echo htmlspecialchars($cname); ?></strong></td><td><?php echo (int) $r['teaching']; ?></td><td><?php echo (int) $r['non_teaching']; ?></td><td><?php echo (int) $r['total']; ?></td><td style="text-align:right;"><a class="ad-icon-btn" href="manage_staff.php?campus=<?php echo (int) $cid; ?>">View</a></td></tr>
                <?php endforeach; ?></tbody></table></div>
        </div>
        <?php endif; ?>

        <div class="ad-panel">
            <form method="GET" class="sf-filters" role="search" aria-label="Filter staff">
                <div class="ad-field"><label for="fq">Search</label><input type="search" id="fq" name="q" placeholder="Name, designation, employee no or phone" value="<?php echo htmlspecialchars($q); ?>"></div>
                <?php if (!$scoped): ?><div class="ad-field"><label for="fc">Campus</label><select id="fc" name="campus"><option value="">All campuses</option><?php foreach ($campus_rows as $cid => $cname): ?><option value="<?php echo (int) $cid; ?>" <?php echo $f_campus === (string) $cid ? 'selected' : ''; ?>><?php echo htmlspecialchars($cname); ?></option><?php endforeach; ?></select></div><?php else: ?><div class="ad-field"><label for="fcx">Campus</label><input type="text" id="fcx" value="<?php echo htmlspecialchars(reset($campus_rows) ?: ''); ?>" disabled></div><?php endif; ?>
                <div class="ad-field"><label for="ft">Type</label><select id="ft" name="type"><option value="">All</option><?php foreach ($types as $k => $lab): ?><option value="<?php echo $k; ?>" <?php echo $f_type === $k ? 'selected' : ''; ?>><?php echo $lab; ?></option><?php endforeach; ?></select></div>
                <div class="ad-field"><label for="fs">Status</label><select id="fs" name="status"><option value="">All</option><?php foreach ($statuses as $k => $lab): ?><option value="<?php echo $k; ?>" <?php echo $f_status === $k ? 'selected' : ''; ?>><?php echo $lab; ?></option><?php endforeach; ?></select></div>
                <div class="ad-form-actions" style="padding:0;"><button type="submit" class="ad-btn primary"><i class="fas fa-filter"></i> Filter</button><?php if ($q !== '' || $f_type !== '' || $f_status !== '' || (!$scoped && $f_campus !== '')): ?><a class="ad-btn ghost" href="manage_staff.php">Reset</a><?php endif; ?></div>
            </form>
            <div class="ad-table-wrap" tabindex="0">
                <table class="ad-table sf-list">
                    <thead><tr><th>Employee no</th><th>Name</th><th>Campus</th><th>Type</th><th>Phone</th><th>Joined</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php if ($matching === 0): ?>
                        <tr><td colspan="8"><div class="ad-empty"><i class="fas fa-people-group"></i>No staff records yet. Use "New staff member" to add the first one.</div></td></tr>
                    <?php else: foreach ($list as $r): ?>
                        <tr>
                            <td style="white-space:nowrap;"><strong><?php echo htmlspecialchars($r['employee_no']); ?></strong></td>
                            <td><strong><?php echo htmlspecialchars($r['name']); ?></strong><div class="muted"><?php echo htmlspecialchars($r['designation']); ?></div></td>
                            <td><?php echo htmlspecialchars($r['campus_name']); ?></td>
                            <td><?php echo htmlspecialchars($types[$r['staff_type']] ?? $r['staff_type']); ?></td>
                            <td><?php echo htmlspecialchars((string) $r['phone']); ?></td>
                            <td><?php echo $r['joined_on'] ? htmlspecialchars(date('d M Y', strtotime($r['joined_on']))) : '<span class="muted">-</span>'; ?></td>
                            <td><span class="sf-pill" style="background: <?php echo $pill[$r['status']] ?? '#64748B'; ?>;"><?php echo htmlspecialchars($statuses[$r['status']] ?? $r['status']); ?></span></td>
                            <td><div class="ad-actions" style="flex-wrap:nowrap;max-width:none;">
                                <a class="ad-icon-btn" href="manage_staff.php?edit=<?php echo (int) $r['id']; ?>" title="Edit" aria-label="Edit <?php echo htmlspecialchars($r['name']); ?>"><i class="fas fa-pen"></i></a>
                                <?php if ($can_delete): ?><a class="ad-icon-btn del" href="?action=delete&id=<?php echo (int) $r['id']; ?>" title="Delete" aria-label="Delete <?php echo htmlspecialchars($r['name']); ?>" onclick="return confirm('Delete this staff record? This cannot be undone. (To keep it, set the status to Left.)')"><i class="fas fa-trash"></i></a><?php endif; ?>
                            </div></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($matching > $per_page): ?>
            <div class="sf-pager"><span><?php echo $matching; ?> records</span><span style="display:flex;gap:8px;align-items:center;">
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
