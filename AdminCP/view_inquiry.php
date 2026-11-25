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

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$statuses = admissionStatuses();
$message = '';
$message_ok = true;

$load = function () use ($conn, $id) {
    $stmt = mysqli_prepare($conn, 'SELECT a.*, c.name AS campus_name, c.phone AS campus_phone FROM admissions a LEFT JOIN campuses c ON c.id = a.campus_id WHERE a.id = ?' . adminScopeSql('a.campus_id'));
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $row = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
    return $row ?: null;
};
$inq = $load();
if (!$inq) {
    http_response_code(404);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Inquiry not found</title></head><body style="font-family:Segoe UI,Arial,sans-serif;padding:40px;"><h1>Inquiry not found</h1><p><a href="manage_admissions.php">Back to the inquiry list</a></p></body></html>';
    exit;
}

// ---- enrol an accepted inquiry as a student ----
$student_stmt = mysqli_prepare($conn, 'SELECT id, admission_no FROM students WHERE inquiry_id = ?');
mysqli_stmt_bind_param($student_stmt, 'i', $id);
mysqli_stmt_execute($student_stmt);
$enrolled_student = dbFetchOne($student_stmt);
mysqli_stmt_close($student_stmt);
$can_enrol = in_array(adminRole(), ['super_admin', 'admin', 'campus_admin'], true);
$campus_choices = [];
$cc = mysqli_query($conn, 'SELECT id, name FROM campuses WHERE 1=1' . adminScopeSql('id') . ' ORDER BY display_order, id');
while ($cc && ($c = mysqli_fetch_assoc($cc))) {
    $campus_choices[(int) $c['id']] = $c['name'];
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['enroll'])) {
    if (!$can_enrol) {
        adminDeny('Your account cannot enrol students.');
    }
    $enrol_campus = adminIsScoped() ? adminCampusId() : (int) ($inq['campus_id'] ?: ($_POST['enroll_campus_id'] ?? 0));
    if ($enrolled_student) {
        $message = 'This inquiry is already enrolled as ' . $enrolled_student['admission_no'] . '.';
        $message_ok = false;
    } elseif ($inq['status'] !== 'approved') {
        $message = 'Only an Accepted inquiry can be enrolled. Change the status to Accepted first.';
        $message_ok = false;
    } elseif (!isset($campus_choices[$enrol_campus])) {
        $message = 'Please choose the campus the student joins.';
        $message_ok = false;
    } else {
        $by = $_SESSION['admin_name'] ?? 'Admin';
        $today = date('Y-m-d');
        $ins = mysqli_prepare($conn, "INSERT INTO students (campus_id, inquiry_id, name, father_name, dob, gender, class_name, phone, email, address, enrolled_on, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?)");
        $class_v = $inq['class_applying'] ?: 'Not set';
        $dob_v = $inq['dob'] ?: null;
        $gender_v = $inq['gender'] ?: null;
        $email_v = (string) $inq['email'];
        mysqli_stmt_bind_param($ins, 'iissssssssss', $enrol_campus, $id, $inq['student_name'], $inq['father_name'], $dob_v, $gender_v, $class_v, $inq['phone'], $email_v, $inq['address'], $today, $by);
        mysqli_stmt_execute($ins);
        $new_student = (int) mysqli_insert_id($conn);
        if ($new_student > 0) {
            $adm_no = studentAdmissionNo($new_student, $today);
            $up = mysqli_prepare($conn, 'UPDATE students SET admission_no = ? WHERE id = ?');
            mysqli_stmt_bind_param($up, 'si', $adm_no, $new_student);
            mysqli_stmt_execute($up);
            header('Location: manage_students.php?edit=' . $new_student . '&msg=enrolled');
            exit;
        }
        $message = 'The student could not be created.';
        $message_ok = false;
    }
}

// Save status, family message and internal notes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['enroll'])) {
    $new_status = (string) ($_POST['status'] ?? '');
    $note = trim((string) ($_POST['history_note'] ?? ''));
    $public_note = trim((string) ($_POST['public_note'] ?? ''));
    $admin_notes = trim((string) ($_POST['admin_notes'] ?? ''));
    if (!isset($statuses[$new_status])) {
        $message = 'Please choose a valid status.';
        $message_ok = false;
    } else {
        $stmt = mysqli_prepare($conn, 'UPDATE admissions SET public_note = ?, admin_notes = ? WHERE id = ?');
        mysqli_stmt_bind_param($stmt, 'ssi', $public_note, $admin_notes, $id);
        mysqli_stmt_execute($stmt);
        $changed = $new_status !== $inq['status'];
        if ($changed) {
            admissionChangeStatus($id, $new_status, $note, $_SESSION['admin_name'] ?? 'Admin');
        } elseif ($note !== '') {
            // a note without a status change still goes into the history
            $log = mysqli_prepare($conn, 'INSERT INTO admission_status_log (admission_id, old_status, new_status, note, changed_by) VALUES (?, ?, ?, ?, ?)');
            $by = $_SESSION['admin_name'] ?? 'Admin';
            mysqli_stmt_bind_param($log, 'issss', $id, $new_status, $new_status, $note, $by);
            mysqli_stmt_execute($log);
        }
        $inq = $load();
        $message = 'Saved.';
        if (!empty($_POST['notify_family'])) {
            $message .= admissionNotifyResult($inq, $new_status);
        }
    }
}

/** Sends the optional status email and returns the sentence to show. */
function admissionNotifyResult($inq, $status) {
    if (empty($inq['email'])) {
        return ' The family gave no email address, so nothing was emailed.';
    }
    return sendInquiryStatusEmail($inq, $status) ? ' The family was emailed.' : ' The email could not be sent from this server, so the family was not notified.';
}

$log_rows = [];
$stmt = mysqli_prepare($conn, 'SELECT * FROM admission_status_log WHERE admission_id = ? ORDER BY id DESC');
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
foreach (dbFetchAll($stmt) as $r) {
    $log_rows[] = $r;
}
$program = admissionProgramName($inq['course_id']);
$auto_print = !empty($_GET['print']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>Inquiry <?php echo htmlspecialchars($inq['reference_no']); ?> - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
    <style>
        .inq-layout { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr); gap: 24px; align-items: start; }
        .inq-layout .ad-panel { margin-bottom: 0; }
        .inq-stack { display: grid; gap: 24px; }
        .print-only { display: none; }
        .inq-log { list-style: none; margin: 0; padding: 0; }
        .inq-log li { padding: 12px 0; border-bottom: 1px solid #eef0e6; font-size: 13.5px; }
        .inq-log li:last-child { border-bottom: 0; }
        .inq-log time { display: block; color: #6b7064; font-size: 12.5px; }
        .inq-log em { color: var(--text); font-style: normal; }
        .inq-doc { display: inline-flex; gap: 8px; align-items: center; padding: 8px 14px; border-radius: 8px; background: var(--light-blue); color: var(--navy); font-weight: 600; text-decoration: none; }
        @media (max-width: 1000px) { .inq-layout { grid-template-columns: 1fr; } }
        @media print {
            .admin-shell .sidebar, .sidebar-backdrop, .ad-head, .inq-side, .ad-alert { display: none !important; }
            .print-only { display: block !important; }
            .main-content { margin: 0 !important; padding: 0 !important; }
            .inq-layout { display: block; }
            .print-sheet { font-size: 13px; }
            .print-sheet .ad-panel-head { background: none; border-bottom: 2px solid #001C3E; padding-left: 0; }
        }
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
                    <h1><?php echo htmlspecialchars($inq['reference_no']); ?> &middot; <?php echo htmlspecialchars($inq['student_name']); ?></h1>
                    <p>Received <?php echo htmlspecialchars(date('d M Y, h:i A', strtotime($inq['created_at']))); ?> <?php echo admissionStatusPill($inq['status']); ?></p>
                </div>
            </div>
            <div class="ad-form-actions" style="padding:0;">
                <button type="button" class="ad-btn primary" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
                <a class="ad-btn ghost" href="manage_admissions.php"><i class="fas fa-arrow-left"></i> All inquiries</a>
            </div>
        </div>

        <?php if ($message): ?><div class="ad-alert <?php echo $message_ok ? 'ok' : 'bad'; ?>" role="status"><i class="fas fa-<?php echo $message_ok ? 'circle-check' : 'triangle-exclamation'; ?>"></i> <?php echo htmlspecialchars($message); ?></div><?php endif; ?>

        <div class="inq-layout">
            <div class="ad-panel print-sheet">
                <div class="print-only" style="padding: 0 0 16px; border-bottom: 3px solid #E1A10B; margin-bottom: 16px;">
                    <div style="display:flex;align-items:center;gap:14px;">
                        <img src="<?php echo htmlspecialchars(logoUrl(getLogoSmallPath(), '../')); ?>" alt="" width="60" height="60" style="object-fit:contain;">
                        <div><strong style="font-size:20px;color:#001C3E;"><?php echo htmlspecialchars(getSiteName()); ?></strong><br><span style="color:#64748B;">Admission Inquiry &middot; <?php echo htmlspecialchars($inq['reference_no']); ?> &middot; Printed <?php echo date('d M Y'); ?></span></div>
                    </div>
                </div>
                <div class="ad-panel-head"><h2><i class="fas fa-user-graduate"></i> Inquiry details</h2><?php echo admissionStatusPill($inq['status']); ?></div>
                <div class="ad-panel-body">
                    <dl class="inquiry-details">
                        <div><dt>Reference</dt><dd><?php echo htmlspecialchars($inq['reference_no']); ?></dd></div>
                        <div><dt>Received</dt><dd><?php echo htmlspecialchars(date('d M Y, h:i A', strtotime($inq['created_at']))); ?></dd></div>
                        <div><dt>Student</dt><dd><?php echo htmlspecialchars($inq['student_name']); ?></dd></div>
                        <div><dt>Father / guardian</dt><dd><?php echo htmlspecialchars($inq['father_name']); ?></dd></div>
                        <div><dt>Date of birth</dt><dd><?php echo $inq['dob'] ? htmlspecialchars(date('d M Y', strtotime($inq['dob']))) : '-'; ?></dd></div>
                        <div><dt>Gender</dt><dd><?php echo htmlspecialchars($inq['gender'] ?: '-'); ?></dd></div>
                        <div><dt>Campus</dt><dd><?php echo htmlspecialchars($inq['campus_name'] ?: 'Not chosen'); ?></dd></div>
                        <div><dt>Class applying for</dt><dd><?php echo htmlspecialchars($inq['class_applying'] ?: '-'); ?></dd></div>
                        <div><dt>Contact number</dt><dd><a href="tel:<?php echo htmlspecialchars(preg_replace('/[^0-9+]/', '', $inq['phone'])); ?>"><?php echo htmlspecialchars($inq['phone']); ?></a></dd></div>
                        <div><dt>Email</dt><dd><?php echo $inq['email'] ? '<a href="mailto:' . htmlspecialchars($inq['email']) . '">' . htmlspecialchars($inq['email']) . '</a>' : '-'; ?></dd></div>
                        <div><dt>Previous school</dt><dd><?php echo htmlspecialchars($inq['previous_school'] ?: ($inq['previous_education'] ?: '-')); ?></dd></div>
                        <div><dt>CNIC / B-Form</dt><dd><?php echo htmlspecialchars($inq['cnic_bform'] ?: '-'); ?></dd></div>
                        <?php if ($program !== ''): ?><div><dt>Program of interest</dt><dd><?php echo htmlspecialchars($program); ?></dd></div><?php endif; ?>
                    </dl>
                    <h3 class="inquiry-h3">Address</h3>
                    <p style="margin:0 0 18px;"><?php echo nl2br(htmlspecialchars($inq['address'])); ?></p>
                    <?php if (trim((string) $inq['message']) !== ''): ?>
                        <h3 class="inquiry-h3">Additional information</h3>
                        <p style="margin:0 0 18px;"><?php echo nl2br(htmlspecialchars($inq['message'])); ?></p>
                    <?php endif; ?>
                    <?php if (!empty($inq['documents'])): ?>
                        <p class="no-print"><a class="inq-doc" href="../<?php echo htmlspecialchars($inq['documents']); ?>" target="_blank" rel="noopener"><i class="fas fa-paperclip"></i> Open the uploaded document</a></p>
                        <p class="print-only">Document: uploaded (open it in the admin panel).</p>
                    <?php endif; ?>
                    <?php if (trim((string) $inq['admin_notes']) !== ''): ?>
                        <h3 class="inquiry-h3">Internal notes</h3>
                        <p style="margin:0;"><?php echo nl2br(htmlspecialchars($inq['admin_notes'])); ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="inq-stack inq-side">
                <div class="ad-panel">
                    <div class="ad-panel-head"><h2><i class="fas fa-list-check"></i> Update status</h2></div>
                    <div class="ad-panel-body">
                        <form method="POST">
                            <input type="hidden" name="id" value="<?php echo (int) $inq['id']; ?>">
                            <div class="ad-field" style="margin-bottom:14px;"><label for="st">Status</label>
                                <select id="st" name="status"><?php foreach ($statuses as $key => $info): ?><option value="<?php echo $key; ?>" <?php echo $inq['status'] === $key ? 'selected' : ''; ?>><?php echo htmlspecialchars($info[0]); ?></option><?php endforeach; ?></select></div>
                            <div class="ad-field" style="margin-bottom:14px;"><label for="hn">Note for the history (internal, optional)</label><input type="text" id="hn" name="history_note" maxlength="200" placeholder="e.g., Called father, visit on Saturday"></div>
                            <div class="ad-field" style="margin-bottom:14px;"><label for="pn">Message to the family (shown on the tracking page)</label><textarea id="pn" name="public_note" rows="3" maxlength="1000" placeholder="Optional"><?php echo htmlspecialchars((string) $inq['public_note']); ?></textarea></div>
                            <div class="ad-field" style="margin-bottom:14px;"><label for="an">Internal notes (never shown to the family)</label><textarea id="an" name="admin_notes" rows="3" maxlength="2000"><?php echo htmlspecialchars((string) $inq['admin_notes']); ?></textarea></div>
                            <div class="ad-field" style="margin-bottom:16px;"><label class="ad-check"><input type="checkbox" name="notify_family" value="1"> Email the family about this update<?php echo $inq['email'] ? '' : ' (no email given)'; ?></label></div>
                            <button type="submit" class="ad-btn primary"><i class="fas fa-save"></i> Save</button>
                        </form>
                    </div>
                </div>

                <div class="ad-panel">
                    <div class="ad-panel-head"><h2><i class="fas fa-children"></i> Student record</h2></div>
                    <div class="ad-panel-body">
                        <?php if ($enrolled_student): ?>
                            <p style="margin:0;"><i class="fas fa-circle-check" style="color:#07823D;"></i> Enrolled as <strong><?php echo htmlspecialchars($enrolled_student['admission_no']); ?></strong>. <a href="manage_students.php?edit=<?php echo (int) $enrolled_student['id']; ?>">Open the student record</a></p>
                        <?php elseif ($inq['status'] === 'approved' && $can_enrol): ?>
                            <form method="POST">
                                <input type="hidden" name="id" value="<?php echo (int) $inq['id']; ?>">
                                <input type="hidden" name="enroll" value="1">
                                <?php if (!$inq['campus_id'] && !adminIsScoped()): ?>
                                <div class="ad-field" style="margin-bottom:12px;"><label for="enc">Campus the student joins</label><select id="enc" name="enroll_campus_id" required><option value="">Choose a campus</option><?php foreach ($campus_choices as $cid => $cname): ?><option value="<?php echo (int) $cid; ?>"><?php echo htmlspecialchars($cname); ?></option><?php endforeach; ?></select></div>
                                <?php endif; ?>
                                <p style="margin:0 0 12px;font-size:14px;">This inquiry was accepted. Create the student record from it with one click.</p>
                                <button type="submit" class="ad-btn primary"><i class="fas fa-user-plus"></i> Enroll as student</button>
                            </form>
                        <?php else: ?>
                            <p class="muted" style="margin:0;">Set the status to <strong>Accepted</strong> to enroll this child as a student.</p>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="ad-panel">
                    <div class="ad-panel-head"><h2><i class="fas fa-clock-rotate-left"></i> Status history</h2></div>
                    <div class="ad-panel-body">
                        <ul class="inq-log">
                            <?php foreach ($log_rows as $row): ?>
                            <li>
                                <?php echo admissionStatusPill($row['new_status']); ?>
                                <?php if ($row['old_status'] && $row['old_status'] !== $row['new_status']): ?> <span class="muted">from <?php echo htmlspecialchars(admissionStatusLabel($row['old_status'])); ?></span><?php endif; ?>
                                <?php if (trim((string) $row['note']) !== ''): ?><div><em><?php echo htmlspecialchars($row['note']); ?></em></div><?php endif; ?>
                                <time><?php echo htmlspecialchars(date('d M Y, h:i A', strtotime($row['created_at']))); ?><?php echo $row['changed_by'] ? ' &middot; ' . htmlspecialchars($row['changed_by']) : ''; ?></time>
                            </li>
                            <?php endforeach; ?>
                            <?php if (empty($log_rows)): ?><li class="muted">No history yet.</li><?php endif; ?>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
</div>
<script src="assets/admin.js?v=<?php echo assetVersion('AdminCP/assets/admin.js'); ?>"></script>
<?php if ($auto_print): ?><script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 400); });</script><?php endif; ?>
</body>
</html>
