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

$statuses = studentStatuses();
$classes = admissionClasses();
$scoped = adminIsScoped();
$can_delete = !$scoped;   // campus accounts mark a student as "left" instead of deleting the record

$campus_rows = [];
$cres = mysqli_query($conn, 'SELECT id, name FROM campuses WHERE 1=1' . adminScopeSql('id') . ' ORDER BY display_order ASC, id ASC');
while ($cres && ($c = mysqli_fetch_assoc($cres))) {
    $campus_rows[(int) $c['id']] = $c['name'];
}

$flash = ['saved' => 'Student record saved.', 'deleted' => 'Student record deleted.', 'enrolled' => 'The student was enrolled from the inquiry. Check the details below and set the section.'];
$message = $flash[$_GET['msg'] ?? ''] ?? '';
$message_ok = true;

/** Loads one student, only when the logged-in admin may see that campus. */
function studentLoad($id) {
    global $conn;
    $stmt = mysqli_prepare($conn, 'SELECT s.*, c.name AS campus_name FROM students s LEFT JOIN campuses c ON c.id = s.campus_id WHERE s.id = ?' . adminScopeSql('s.campus_id'));
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $row = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
    return $row;
}

// ---- delete ----
if (isset($_GET['action'], $_GET['id']) && $_GET['action'] === 'delete') {
    if (!$can_delete) {
        adminDeny('Campus administrators cannot delete student records. Change the status to Left or Transferred instead.');
    }
    $id = (int) $_GET['id'];
    $stmt = mysqli_prepare($conn, 'DELETE FROM students WHERE id = ?');
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    header('Location: manage_students.php?msg=deleted');
    exit;
}

// ---- save ----
$edit = null;
$show_form = isset($_GET['new']) || isset($_GET['edit']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['student_id'] ?? 0);
    $existing = $id ? studentLoad($id) : null;
    $name = trim((string) ($_POST['name'] ?? ''));
    $father = trim((string) ($_POST['father_name'] ?? ''));
    $dob = trim((string) ($_POST['dob'] ?? ''));
    $gender = (string) ($_POST['gender'] ?? '');
    $class = trim((string) ($_POST['class_name'] ?? ''));
    $section = mb_substr(trim((string) ($_POST['section'] ?? '')), 0, 20);
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $address = trim((string) ($_POST['address'] ?? ''));
    $enrolled = trim((string) ($_POST['enrolled_on'] ?? ''));
    $status = isset($statuses[$_POST['status'] ?? '']) ? $_POST['status'] : 'active';
    $notes = trim((string) ($_POST['notes'] ?? ''));
    // a Campus Administrator can only ever save into their own campus, whatever the form says
    $campus_id = $scoped ? adminCampusId() : (int) ($_POST['campus_id'] ?? 0);

    $name_pattern = '/^[\p{L}\p{M}][\p{L}\p{M}\s.\'\x{2019}-]{1,99}$/u';
    $error = '';
    if ($id && !$existing) {
        $error = 'That student record does not exist.';
    } elseif (!preg_match($name_pattern, $name) || !preg_match($name_pattern, $father)) {
        $error = 'Please enter the student and father names using letters only.';
    } elseif (!isset($campus_rows[$campus_id])) {
        $error = 'Please choose a campus.';
    } elseif (!in_array($class, $classes, true) && !($existing && $existing['class_name'] === $class)) {
        $error = 'Please choose the class from the list.';
    } elseif (!in_array($gender, ['', 'Male', 'Female'], true)) {
        $error = 'Please choose the gender from the list.';
    } elseif ($dob !== '' && !(($d = DateTime::createFromFormat('Y-m-d', $dob)) && $d->format('Y-m-d') === $dob && $d <= new DateTime('today'))) {
        $error = 'Please enter a valid date of birth.';
    } elseif ($enrolled === '' || !(($d2 = DateTime::createFromFormat('Y-m-d', $enrolled)) && $d2->format('Y-m-d') === $enrolled)) {
        $error = 'Please enter the date of enrolment.';
    } elseif ($phone !== '' && !preg_match('/^\+?[0-9]{10,13}$/', preg_replace('/[\s()-]+/', '', $phone))) {
        $error = 'Please enter a valid phone number (for example 03001234567).';
    } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    }

    if ($error === '') {
        $by = $_SESSION['admin_name'] ?? 'Admin';
        $dob_v = $dob !== '' ? $dob : null;
        $gender_v = $gender !== '' ? $gender : null;
        if ($id) {
            $stmt = mysqli_prepare($conn, 'UPDATE students SET campus_id=?, name=?, father_name=?, dob=?, gender=?, class_name=?, section=?, phone=?, email=?, address=?, enrolled_on=?, status=?, notes=? WHERE id=?' . adminScopeSql('campus_id'));
            mysqli_stmt_bind_param($stmt, 'issssssssssssi', $campus_id, $name, $father, $dob_v, $gender_v, $class, $section, $phone, $email, $address, $enrolled, $status, $notes, $id);
            mysqli_stmt_execute($stmt);
        } else {
            $stmt = mysqli_prepare($conn, 'INSERT INTO students (campus_id, name, father_name, dob, gender, class_name, section, phone, email, address, enrolled_on, status, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($stmt, 'isssssssssssss', $campus_id, $name, $father, $dob_v, $gender_v, $class, $section, $phone, $email, $address, $enrolled, $status, $notes, $by);
            mysqli_stmt_execute($stmt);
            $new_id = (int) mysqli_insert_id($conn);
            $adm = studentAdmissionNo($new_id, $enrolled);
            $up = mysqli_prepare($conn, 'UPDATE students SET admission_no = ? WHERE id = ?');
            mysqli_stmt_bind_param($up, 'si', $adm, $new_id);
            mysqli_stmt_execute($up);
        }
        header('Location: manage_students.php?msg=saved');
        exit;
    }
    $message = $error;
    $message_ok = false;
    $show_form = true;
    $edit = ['id' => $id, 'name' => $name, 'father_name' => $father, 'dob' => $dob, 'gender' => $gender, 'class_name' => $class, 'section' => $section, 'phone' => $phone, 'email' => $email, 'address' => $address, 'enrolled_on' => $enrolled, 'status' => $status, 'notes' => $notes, 'campus_id' => $campus_id];
}
if ($edit === null && !empty($_GET['edit'])) {
    $edit = studentLoad((int) $_GET['edit']);
    if (!$edit) {
        http_response_code(404);
        $message = 'That student record was not found.';
        $message_ok = false;
        $show_form = false;
    }
}
$val = fn($k, $d = '') => htmlspecialchars((string) ($edit[$k] ?? $d));

// ---- filters (the campus filter is fixed for a Campus Administrator) ----
$q = trim((string) ($_GET['q'] ?? ''));
$f_campus = $scoped ? (string) adminCampusId() : (string) ($_GET['campus'] ?? '');
$f_class = (string) ($_GET['class'] ?? '');
$f_status = isset($statuses[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$where = ['1=1' . adminScopeSql('s.campus_id')];
$params = [];
$types = '';
if ($q !== '') {
    $like = '%' . $q . '%';
    $where[] = '(s.name LIKE ? OR s.father_name LIKE ? OR s.admission_no LIKE ? OR s.phone LIKE ?)';
    array_push($params, $like, $like, $like, $like);
    $types .= 'ssss';
}
if (!$scoped && $f_campus !== '' && ctype_digit($f_campus)) {
    $where[] = 's.campus_id = ?';
    $params[] = (int) $f_campus;
    $types .= 'i';
}
if ($f_class !== '') {
    $where[] = 's.class_name = ?';
    $params[] = $f_class;
    $types .= 's';
}
if ($f_status !== '') {
    $where[] = 's.status = ?';
    $params[] = $f_status;
    $types .= 's';
}
$where_sql = ' WHERE ' . implode(' AND ', $where);
$run = function ($sql) use ($conn, $types, $params) {
    $stmt = mysqli_prepare($conn, $sql);
    if ($types !== '') {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $rows = dbFetchAll($stmt);
    mysqli_stmt_close($stmt);
    return $rows;
};

if (($_GET['export'] ?? '') === 'csv') {
    $rows = $run('SELECT s.*, c.name AS campus_name FROM students s LEFT JOIN campuses c ON c.id = s.campus_id' . $where_sql . ' ORDER BY c.display_order, s.class_name, s.name');
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="students-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Admission no', 'Name', 'Father', 'Campus', 'Class', 'Section', 'Gender', 'Date of birth', 'Phone', 'Email', 'Address', 'Enrolled on', 'Status']);
    $safe = fn($v) => (is_string($v) && preg_match('/^[=+\-@\t\r]/', $v)) ? "'" . $v : $v;
    foreach ($rows as $r) {
        fputcsv($out, array_map($safe, [$r['admission_no'], $r['name'], $r['father_name'], $r['campus_name'], $r['class_name'], $r['section'], $r['gender'], $r['dob'], $r['phone'], $r['email'], $r['address'], $r['enrolled_on'], studentStatuses()[$r['status']] ?? $r['status']]));
    }
    fclose($out);
    exit;
}

// numbers for the cards (always for everything the account may see, not only the filtered list)
$scope_all = '1=1' . adminScopeSql('campus_id');
$num = function ($extra) use ($conn, $scope_all) {
    $r = mysqli_query($conn, "SELECT COUNT(*) AS n FROM students WHERE $scope_all $extra");
    return $r ? (int) mysqli_fetch_assoc($r)['n'] : 0;
};
$n_all = $num('');
$n_active = $num("AND status = 'active'");
$n_gone = $num("AND status IN ('transferred','left')");
$n_grad = $num("AND status = 'graduated'");
$by_campus = [];
if (!$scoped) {
    $r = mysqli_query($conn, "SELECT campus_id, COUNT(*) AS total, SUM(status = 'active') AS active FROM students GROUP BY campus_id");
    while ($r && ($row = mysqli_fetch_assoc($r))) {
        $by_campus[(int) $row['campus_id']] = $row;
    }
}

$per_page = 25;
$page = max(1, (int) ($_GET['page'] ?? 1));
$matching = (int) $run('SELECT COUNT(*) AS n FROM students s' . $where_sql)[0]['n'];
$pages = max(1, (int) ceil($matching / $per_page));
$page = min($page, $pages);
$list = $run('SELECT s.*, c.name AS campus_name FROM students s LEFT JOIN campuses c ON c.id = s.campus_id' . $where_sql . ' ORDER BY s.created_at DESC, s.id DESC LIMIT ' . $per_page . ' OFFSET ' . (($page - 1) * $per_page));
$link = function (array $extra = []) {
    $keep = array_filter(['q' => $_GET['q'] ?? '', 'campus' => $_GET['campus'] ?? '', 'class' => $_GET['class'] ?? '', 'status' => $_GET['status'] ?? ''], fn($v) => $v !== '');
    $m = array_filter(array_merge($keep, $extra), fn($v) => $v !== '' && $v !== null);
    return 'manage_students.php' . ($m ? '?' . http_build_query($m) : '');
};
$pill = ['active' => '#07823D', 'transferred' => '#9A5B00', 'left' => '#C5161D', 'graduated' => '#00679E'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>Students - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
    <style>
        .st-form .ad-field input[type=text], .st-form .ad-field input[type=date], .st-form .ad-field input[type=email], .st-form .ad-field select, .st-form .ad-field textarea,
        .st-filters input[type=search], .st-filters select { width: 100%; padding: 10px 12px; border: 1px solid #DCE6F0; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
        .st-filters { display: grid; grid-template-columns: 2fr repeat(3, 1fr) auto; gap: 12px; align-items: end; padding: 18px 24px; }
        .st-pill { display: inline-block; padding: 4px 11px; border-radius: 8px; color: #fff; font-size: 12px; font-weight: 600; white-space: nowrap; }
        .ad-table.st-list { min-width: 940px; }
        .st-pager { display: flex; gap: 8px; justify-content: space-between; align-items: center; padding: 16px 24px; border-top: 1px solid #eef0e6; font-size: 13.5px; color: #6b7064; }
        .st-pager a { padding: 6px 12px; border-radius: 8px; border: 1px solid #DCE6F0; background: #fff; color: var(--text); text-decoration: none; font-weight: 600; }
        @media (max-width: 1000px) { .st-filters { grid-template-columns: 1fr 1fr; } }
    </style>
</head>
<body style="background: var(--bg-light);">
<div class="admin-shell">
<?php $active_page = 'manage_students.php'; include 'includes/sidebar.php'; ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="main-content" role="main">
    <div class="container ad-wrap" style="padding: 30px 20px;">

        <div class="ad-head">
            <div class="ad-head-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-expanded="false" aria-controls="adminSidebar"><i class="fas fa-bars"></i></button>
                <div><h1>Students</h1><p><?php echo $scoped ? 'Student records of your campus.' : 'Student records of every campus.'; ?> Accepted admission inquiries can be enrolled with one click.</p></div>
            </div>
            <div class="ad-form-actions" style="padding:0;">
                <a class="ad-btn primary" href="manage_students.php?new=1"><i class="fas fa-user-plus"></i> New student</a>
                <a class="ad-btn ghost" href="<?php echo htmlspecialchars($link(['export' => 'csv'])); ?>"><i class="fas fa-file-csv"></i> Export CSV</a>
            </div>
        </div>

        <?php if ($message): ?><div class="ad-alert <?php echo $message_ok ? 'ok' : 'bad'; ?>" role="status"><i class="fas fa-<?php echo $message_ok ? 'circle-check' : 'triangle-exclamation'; ?>"></i> <?php echo htmlspecialchars($message); ?></div><?php endif; ?>

        <?php if ($show_form): ?>
        <div class="ad-panel st-form">
            <div class="ad-panel-head"><h2><i class="fas fa-children"></i> <?php echo !empty($edit['id']) ? 'Edit student' . (!empty($edit['admission_no']) ? ' ' . htmlspecialchars($edit['admission_no']) : '') : 'New student'; ?></h2><a class="ad-btn ghost" href="manage_students.php">Cancel</a></div>
            <div class="ad-panel-body">
                <form method="POST">
                    <input type="hidden" name="student_id" value="<?php echo (int) ($edit['id'] ?? 0); ?>">
                    <div class="ad-grid c3">
                        <div class="ad-field"><label for="s_name">Student name *</label><input type="text" id="s_name" name="name" required maxlength="100" value="<?php echo $val('name'); ?>"></div>
                        <div class="ad-field"><label for="s_father">Father / guardian *</label><input type="text" id="s_father" name="father_name" required maxlength="100" value="<?php echo $val('father_name'); ?>"></div>
                        <div class="ad-field"><label for="s_campus">Campus *</label>
                            <?php if ($scoped): ?><input type="text" id="s_campus" value="<?php echo htmlspecialchars(reset($campus_rows) ?: ''); ?>" disabled><small>You can only add students to your own campus.</small>
                            <?php else: ?><select id="s_campus" name="campus_id" required><option value="">Choose a campus</option><?php foreach ($campus_rows as $cid => $cname): ?><option value="<?php echo (int) $cid; ?>" <?php echo (int) ($edit['campus_id'] ?? ($_GET['campus'] ?? 0)) === (int) $cid ? 'selected' : ''; ?>><?php echo htmlspecialchars($cname); ?></option><?php endforeach; ?></select><?php endif; ?></div>
                        <div class="ad-field"><label for="s_class">Class *</label><select id="s_class" name="class_name" required><option value="">Choose a class</option>
                            <?php $cur = $edit['class_name'] ?? ''; $list_classes = $classes; if ($cur !== '' && !in_array($cur, $list_classes, true)) { $list_classes[] = $cur; } foreach ($list_classes as $cl): ?><option value="<?php echo htmlspecialchars($cl); ?>" <?php echo $cur === $cl ? 'selected' : ''; ?>><?php echo htmlspecialchars($cl); ?></option><?php endforeach; ?></select></div>
                        <div class="ad-field"><label for="s_section">Section</label><input type="text" id="s_section" name="section" maxlength="20" placeholder="e.g., A" value="<?php echo $val('section'); ?>"></div>
                        <div class="ad-field"><label for="s_status">Status</label><select id="s_status" name="status"><?php foreach ($statuses as $k => $lab): ?><option value="<?php echo $k; ?>" <?php echo ($edit['status'] ?? 'active') === $k ? 'selected' : ''; ?>><?php echo $lab; ?></option><?php endforeach; ?></select></div>
                        <div class="ad-field"><label for="s_dob">Date of birth</label><input type="date" id="s_dob" name="dob" value="<?php echo $val('dob'); ?>"></div>
                        <div class="ad-field"><label for="s_gender">Gender</label><select id="s_gender" name="gender"><option value="">-</option><?php foreach (['Male', 'Female'] as $g): ?><option value="<?php echo $g; ?>" <?php echo ($edit['gender'] ?? '') === $g ? 'selected' : ''; ?>><?php echo $g; ?></option><?php endforeach; ?></select></div>
                        <div class="ad-field"><label for="s_enrolled">Enrolled on *</label><input type="date" id="s_enrolled" name="enrolled_on" required value="<?php echo $val('enrolled_on', date('Y-m-d')); ?>"></div>
                        <div class="ad-field"><label for="s_phone">Phone</label><input type="text" id="s_phone" name="phone" maxlength="20" value="<?php echo $val('phone'); ?>"></div>
                        <div class="ad-field"><label for="s_email">Email</label><input type="email" id="s_email" name="email" maxlength="100" value="<?php echo $val('email'); ?>"></div>
                        <div class="ad-field"><label for="s_addr">Address</label><input type="text" id="s_addr" name="address" maxlength="500" value="<?php echo $val('address'); ?>"></div>
                    </div>
                    <div class="ad-field" style="margin-bottom:18px;"><label for="s_notes">Notes</label><textarea id="s_notes" name="notes" rows="3" maxlength="2000"><?php echo $val('notes'); ?></textarea></div>
                    <div class="ad-form-actions"><button type="submit" class="ad-btn primary"><i class="fas fa-save"></i> Save student</button><a class="ad-btn ghost" href="manage_students.php">Cancel</a></div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <div class="ad-stats">
            <a class="ad-stat <?php echo $f_status === '' && !$q && $f_class === '' ? 'is-active' : ''; ?>" href="manage_students.php"><i class="fas fa-children"></i><div><b><?php echo $n_all; ?></b><span>All students</span></div></a>
            <a class="ad-stat good <?php echo $f_status === 'active' ? 'is-active' : ''; ?>" href="manage_students.php?status=active"><i class="fas fa-user-check"></i><div><b><?php echo $n_active; ?></b><span>Active</span></div></a>
            <a class="ad-stat warn" href="manage_students.php?status=left"><i class="fas fa-person-walking-arrow-right"></i><div><b><?php echo $n_gone; ?></b><span>Left / transferred</span></div></a>
            <a class="ad-stat <?php echo $f_status === 'graduated' ? 'is-active' : ''; ?>" href="manage_students.php?status=graduated"><i class="fas fa-graduation-cap"></i><div><b><?php echo $n_grad; ?></b><span>Graduated</span></div></a>
        </div>

        <?php if (!$scoped && !empty($campus_rows)): ?>
        <div class="ad-panel">
            <div class="ad-panel-head"><h2><i class="fas fa-school"></i> Campus-wise students</h2></div>
            <div class="ad-table-wrap" tabindex="0"><table class="ad-table">
                <thead><tr><th>Campus</th><th>Active</th><th>All records</th><th><span class="sr-only">View</span></th></tr></thead>
                <tbody><?php foreach ($campus_rows as $cid => $cname): $r = $by_campus[$cid] ?? ['total' => 0, 'active' => 0]; ?>
                    <tr><td><strong><?php echo htmlspecialchars($cname); ?></strong></td><td><?php echo (int) $r['active']; ?></td><td><?php echo (int) $r['total']; ?></td><td style="text-align:right;"><a class="ad-icon-btn" href="manage_students.php?campus=<?php echo (int) $cid; ?>">View</a></td></tr>
                <?php endforeach; ?></tbody></table></div>
        </div>
        <?php endif; ?>

        <div class="ad-panel">
            <form method="GET" class="st-filters" role="search" aria-label="Filter students">
                <div class="ad-field"><label for="fq">Search</label><input type="search" id="fq" name="q" placeholder="Name, admission no, father or phone" value="<?php echo htmlspecialchars($q); ?>"></div>
                <?php if (!$scoped): ?><div class="ad-field"><label for="fc">Campus</label><select id="fc" name="campus"><option value="">All campuses</option><?php foreach ($campus_rows as $cid => $cname): ?><option value="<?php echo (int) $cid; ?>" <?php echo $f_campus === (string) $cid ? 'selected' : ''; ?>><?php echo htmlspecialchars($cname); ?></option><?php endforeach; ?></select></div><?php else: ?><div class="ad-field"><label for="fcx">Campus</label><input type="text" id="fcx" value="<?php echo htmlspecialchars(reset($campus_rows) ?: ''); ?>" disabled></div><?php endif; ?>
                <div class="ad-field"><label for="fl">Class</label><select id="fl" name="class"><option value="">All classes</option><?php foreach ($classes as $cl): ?><option value="<?php echo htmlspecialchars($cl); ?>" <?php echo $f_class === $cl ? 'selected' : ''; ?>><?php echo htmlspecialchars($cl); ?></option><?php endforeach; ?></select></div>
                <div class="ad-field"><label for="fs">Status</label><select id="fs" name="status"><option value="">All</option><?php foreach ($statuses as $k => $lab): ?><option value="<?php echo $k; ?>" <?php echo $f_status === $k ? 'selected' : ''; ?>><?php echo $lab; ?></option><?php endforeach; ?></select></div>
                <div class="ad-form-actions" style="padding:0;"><button type="submit" class="ad-btn primary"><i class="fas fa-filter"></i> Filter</button><?php if ($q !== '' || $f_class !== '' || $f_status !== '' || (!$scoped && $f_campus !== '')): ?><a class="ad-btn ghost" href="manage_students.php">Reset</a><?php endif; ?></div>
            </form>
            <div class="ad-table-wrap" tabindex="0">
                <table class="ad-table st-list">
                    <thead><tr><th>Admission no</th><th>Student</th><th>Campus</th><th>Class</th><th>Phone</th><th>Enrolled</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php if ($matching === 0): ?>
                        <tr><td colspan="8"><div class="ad-empty"><i class="fas fa-children"></i>No students yet. Add one, or enroll an accepted inquiry from Admission Inquiries.</div></td></tr>
                    <?php else: foreach ($list as $r): ?>
                        <tr>
                            <td style="white-space:nowrap;"><strong><?php echo htmlspecialchars($r['admission_no']); ?></strong></td>
                            <td><strong><?php echo htmlspecialchars($r['name']); ?></strong><div class="muted">c/o <?php echo htmlspecialchars($r['father_name']); ?></div></td>
                            <td><?php echo htmlspecialchars($r['campus_name']); ?></td>
                            <td><?php echo htmlspecialchars($r['class_name'] . ($r['section'] ? ' - ' . $r['section'] : '')); ?></td>
                            <td><?php echo htmlspecialchars((string) $r['phone']); ?></td>
                            <td><?php echo htmlspecialchars(date('d M Y', strtotime($r['enrolled_on']))); ?></td>
                            <td><span class="st-pill" style="background: <?php echo $pill[$r['status']] ?? '#64748B'; ?>;"><?php echo htmlspecialchars($statuses[$r['status']] ?? $r['status']); ?></span></td>
                            <td><div class="ad-actions" style="flex-wrap:nowrap;max-width:none;">
                                <a class="ad-icon-btn" href="manage_students.php?edit=<?php echo (int) $r['id']; ?>" title="Edit" aria-label="Edit <?php echo htmlspecialchars($r['name']); ?>"><i class="fas fa-pen"></i></a>
                                <?php if ($can_delete): ?><a class="ad-icon-btn del" href="?action=delete&id=<?php echo (int) $r['id']; ?>" title="Delete" aria-label="Delete <?php echo htmlspecialchars($r['name']); ?>" onclick="return confirm('Delete this student record? This cannot be undone. (To keep the record, set the status to Left instead.)')"><i class="fas fa-trash"></i></a><?php endif; ?>
                            </div></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($matching > $per_page): ?>
            <div class="st-pager"><span><?php echo $matching; ?> students</span><span style="display:flex;gap:8px;align-items:center;">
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
