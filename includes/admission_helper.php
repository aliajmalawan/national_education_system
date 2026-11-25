<?php
/**
 * Online admission inquiries (admission.php, track-inquiry.php, AdminCP > Admissions).
 *
 * The admissions table started as a simple application list. The columns, statuses and the
 * status-history table below are added automatically the first time they are needed, so a
 * deployment never breaks because a database script was forgotten. database/module-1-3-inquiries.sql
 * holds the same changes for anyone who prefers to run them by hand.
 */

/** column => definition added on top of the original admissions table */
function admissionExtraColumns() {
    return [
        'reference_no'      => 'VARCHAR(24) NULL',
        'dob'               => 'DATE NULL',
        'gender'            => 'VARCHAR(10) NULL',
        'campus_id'         => 'INT NULL',
        'class_applying'    => 'VARCHAR(60) NULL',
        'previous_school'   => 'VARCHAR(200) NULL',
        'ip_hash'           => 'CHAR(64) NULL',
        'public_note'       => 'TEXT NULL',
        'status_updated_at' => 'DATETIME NULL',
    ];
}

/** Every status an inquiry can have: key => [label, colour, what the family sees]. 'pending', 'approved', 'rejected' keep their old keys. */
function admissionStatuses() {
    return [
        'pending'         => ['New', '#00679E', 'We have received your inquiry. Our admissions team will contact you soon.'],
        'contacted'       => ['Contacted', '#1D5FA3', 'Our admissions team has contacted you. Please keep your phone available.'],
        'visit_scheduled' => ['Visit / test scheduled', '#9A5B00', 'A campus visit or assessment has been arranged. Please follow the details we shared with you.'],
        'under_review'    => ['Under review', '#0B2A4A', 'Your inquiry is being reviewed by the campus.'],
        'approved'        => ['Accepted', '#07823D', 'Good news: your child has been accepted. Please contact the campus to complete admission.'],
        'rejected'        => ['Not proceeding', '#C5161D', 'We are unable to proceed with this inquiry. Please contact the campus for details.'],
        'withdrawn'       => ['Withdrawn', '#64748B', 'This inquiry was withdrawn.'],
    ];
}

function admissionStatusLabel($status) {
    return admissionStatuses()[$status][0] ?? ucfirst((string) $status);
}

/** Classes offered in the form (one per line in Settings > admission_classes, otherwise the standard list). */
function admissionClasses() {
    $saved = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) getSetting('admission_classes', '')))));
    if (!empty($saved)) {
        return $saved;
    }
    $list = ['Play Group', 'Nursery', 'Prep'];
    for ($i = 1; $i <= 10; $i++) {
        $list[] = 'Class ' . $i;
    }
    $list[] = 'Nazra & Hifz-e-Quran';
    return $list;
}

/** Adds any missing column, the wider status list and the history table. Safe to call often. */
function ensureAdmissionSchema() {
    global $conn;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (getSetting('admission_schema_v2', '') === '1') {
        return;
    }
    try {
        $have = [];
        $res = mysqli_query($conn, 'SHOW COLUMNS FROM admissions');
        while ($res && ($col = mysqli_fetch_assoc($res))) {
            $have[$col['Field']] = true;
        }
        foreach (admissionExtraColumns() as $name => $definition) {
            if (empty($have[$name])) {
                mysqli_query($conn, "ALTER TABLE admissions ADD COLUMN `$name` $definition");
            }
        }
        $statusKeys = "'" . implode("','", array_keys(admissionStatuses())) . "'";
        mysqli_query($conn, "ALTER TABLE admissions MODIFY `status` ENUM($statusKeys) NOT NULL DEFAULT 'pending'");
        foreach ([['uq_admission_reference', 'UNIQUE KEY', 'reference_no'], ['idx_admission_campus', 'KEY', 'campus_id'], ['idx_admission_status', 'KEY', 'status'], ['idx_admission_iphash', 'KEY', 'ip_hash']] as [$idx, $kind, $column]) {
            $r = mysqli_query($conn, "SHOW INDEX FROM admissions WHERE Key_name = '$idx'");
            if ($r && mysqli_num_rows($r) === 0) {
                mysqli_query($conn, "ALTER TABLE admissions ADD $kind $idx ($column)");
            }
        }
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS admission_status_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            admission_id INT NOT NULL,
            old_status VARCHAR(20) NULL,
            new_status VARCHAR(20) NOT NULL,
            note TEXT NULL,
            changed_by VARCHAR(100) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_log_admission (admission_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // inquiries received before this upgrade get a reference number too
        $rows = mysqli_query($conn, "SELECT id, created_at FROM admissions WHERE reference_no IS NULL OR reference_no = ''");
        while ($rows && ($row = mysqli_fetch_assoc($rows))) {
            $ref = admissionReferenceFor((int) $row['id'], $row['created_at']);
            $stmt = mysqli_prepare($conn, 'UPDATE admissions SET reference_no = ? WHERE id = ?');
            $id = (int) $row['id'];
            mysqli_stmt_bind_param($stmt, 'si', $ref, $id);
            mysqli_stmt_execute($stmt);
        }
        saveSetting('admission_schema_v2', '1');
    } catch (mysqli_sql_exception $e) {
        // table missing on this database: the pages report the problem when they try to save
    }
}

/** NES-2026-00017: unique and readable on the phone. */
function admissionReferenceFor($id, $createdAt = null) {
    $year = $createdAt ? date('Y', strtotime($createdAt)) : date('Y');
    return 'NES-' . $year . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
}

/** Saves a status change together with its history entry. Returns true when it was saved. */
function admissionChangeStatus($id, $newStatus, $note = '', $by = '') {
    global $conn;
    if (!isset(admissionStatuses()[$newStatus])) {
        return false;
    }
    $stmt = mysqli_prepare($conn, 'SELECT status FROM admissions WHERE id = ?');
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $row = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
    if (!$row) {
        return false;
    }
    $old = $row['status'];
    $up = mysqli_prepare($conn, 'UPDATE admissions SET status = ?, status_updated_at = NOW() WHERE id = ?');
    mysqli_stmt_bind_param($up, 'si', $newStatus, $id);
    mysqli_stmt_execute($up);
    $log = mysqli_prepare($conn, 'INSERT INTO admission_status_log (admission_id, old_status, new_status, note, changed_by) VALUES (?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($log, 'issss', $id, $old, $newStatus, $note, $by);
    mysqli_stmt_execute($log);
    return true;
}

/** The family's address is stored hashed: enough to spot one visitor flooding the form, without keeping the address itself. */
function admissionIpHash() {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return hash_hmac('sha256', $ip, 'nes-inquiry-' . (defined('DB_NAME') ? DB_NAME : ''));
}

/** Inquiries from this visitor in the last $seconds. */
function admissionRecentFromVisitor($seconds) {
    global $conn;
    $hash = admissionIpHash();
    $stmt = mysqli_prepare($conn, 'SELECT COUNT(*) FROM admissions WHERE ip_hash = ? AND created_at > (NOW() - INTERVAL ? SECOND)');
    mysqli_stmt_bind_param($stmt, 'si', $hash, $seconds);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $n);
    mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);
    return (int) $n;
}

/** An open inquiry for the same child and phone number in the last 7 days, or null (stops accidental and repeated sends). */
function admissionFindDuplicate($studentName, $phone) {
    global $conn;
    $digits = substr(preg_replace('/\D+/', '', $phone), -10);
    $stmt = mysqli_prepare($conn, "SELECT id, reference_no, phone FROM admissions WHERE LOWER(student_name) = LOWER(?) AND created_at > (NOW() - INTERVAL 7 DAY) AND status IN ('pending','contacted','visit_scheduled','under_review') ORDER BY id DESC LIMIT 20");
    mysqli_stmt_bind_param($stmt, 's', $studentName);
    mysqli_stmt_execute($stmt);
    foreach (dbFetchAll($stmt) as $row) {
        if (substr(preg_replace('/\D+/', '', $row['phone']), -10) === $digits) {
            return $row;
        }
    }
    return null;
}

/** Spammers paste links; a genuine inquiry almost never needs more than one. */
function admissionLooksLikeSpam(array $texts) {
    foreach ($texts as $text) {
        if (preg_match_all('~(?:https?://|www\.)~i', (string) $text) >= 2) {
            return true;
        }
    }
    return false;
}

/** Looks an inquiry up for the public tracking page: needs the reference AND the phone number used. */
function admissionLookupPublic($reference, $phone) {
    global $conn;
    $reference = strtoupper(trim((string) $reference));
    $stmt = mysqli_prepare($conn, 'SELECT a.*, c.name AS campus_name FROM admissions a LEFT JOIN campuses c ON c.id = a.campus_id WHERE a.reference_no = ? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 's', $reference);
    mysqli_stmt_execute($stmt);
    $row = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
    if (!$row) {
        return null;
    }
    $given = substr(preg_replace('/\D+/', '', (string) $phone), -10);
    $stored = substr(preg_replace('/\D+/', '', (string) $row['phone']), -10);
    return ($given !== '' && hash_equals($stored, $given)) ? $row : null;
}

/** Program name for an inquiry: new rows store the id, old rows stored the name itself. */
function admissionProgramName($courseValue) {
    global $conn;
    $courseValue = trim((string) $courseValue);
    if ($courseValue === '' || !ctype_digit($courseValue)) {
        return $courseValue;
    }
    $stmt = mysqli_prepare($conn, 'SELECT name FROM courses WHERE id = ?');
    $id = (int) $courseValue;
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $row = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
    return $row['name'] ?? $courseValue;
}

/** Number of new (not yet handled) inquiries, for the admin menu badge. */
function admissionNewCount() {
    global $conn;
    try {
        $res = mysqli_query($conn, "SELECT COUNT(*) AS n FROM admissions WHERE status = 'pending'");
        return $res ? (int) mysqli_fetch_assoc($res)['n'] : 0;
    } catch (mysqli_sql_exception $e) {
        return 0;
    }
}

/** Colored status pill (admin and public pages). */
function admissionStatusPill($status) {
    $info = admissionStatuses()[$status] ?? [ucfirst((string) $status), '#64748B', ''];
    return '<span class="inq-pill" style="background:' . $info[1] . ';">' . htmlspecialchars($info[0]) . '</span>';
}

/**
 * Emails after a new inquiry: the school (and the chosen campus, when it has an email address) and,
 * when the family gave an address, a confirmation with the reference number.
 * Returns ['school' => bool, 'family' => bool]; a false means PHP could not hand the message to a mail server.
 */
function sendInquiryEmails(array $inq, ?array $campus) {
    require_once __DIR__ . '/email_helper.php';
    $sent = ['school' => false, 'family' => false];

    $rows = [
        'Reference' => $inq['reference_no'],
        'Student' => $inq['student_name'],
        'Father / guardian' => $inq['father_name'],
        'Date of birth' => $inq['dob'] ? date('d M Y', strtotime($inq['dob'])) : '',
        'Gender' => $inq['gender'],
        'Phone' => $inq['phone'],
        'Email' => $inq['email'],
        'Campus' => $campus['name'] ?? 'Not chosen',
        'Class applying for' => $inq['class_applying'],
        'Previous school' => $inq['previous_school'],
        'Address' => $inq['address'],
        'Additional information' => $inq['message'],
        'Received' => date('d M Y, h:i A'),
    ];
    $link = emailSiteUrl() . '/AdminCP/view_inquiry.php?id=' . (int) $inq['id'];
    $body = brandEmail('New admission inquiry', '<p style="margin:0 0 6px;">A new admission inquiry has been submitted on the website.</p>'
        . emailInfoTable($rows)
        . emailNote('<strong>Action required:</strong> contact the family, then update the status. <a href="' . htmlspecialchars($link) . '">Open this inquiry</a> in the admin panel.', 'action'));
    $subject = 'New Admission Inquiry ' . $inq['reference_no'] . ' - ' . getSiteName();
    $recipients = array_unique(array_filter([ADMIN_EMAIL, $campus['email'] ?? '']));
    foreach ($recipients as $to) {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) && @mail($to, $subject, $body, emailHeaders($inq['email']))) {
            $sent['school'] = true;
        }
    }

    if (!empty($inq['email'])) {
        $track = emailSiteUrl() . '/track-inquiry';
        $family = brandEmail('Inquiry received', '<p style="margin:0 0 12px;">Dear ' . htmlspecialchars($inq['father_name']) . ',</p>'
            . '<p style="margin:0 0 12px;">Thank you for your interest in <strong>' . htmlspecialchars(getSiteName()) . '</strong>. We have received the admission inquiry for <strong>' . htmlspecialchars($inq['student_name']) . '</strong>.</p>'
            . emailNote('<strong>Your reference number: ' . htmlspecialchars($inq['reference_no']) . '</strong><br>Please keep it. You can check the progress any time at <a href="' . htmlspecialchars($track) . '">' . htmlspecialchars($track) . '</a> with this number and the phone number you gave us.')
            . emailInfoTable(['Campus' => $campus['name'] ?? 'To be confirmed', 'Class applying for' => $inq['class_applying']])
            . '<p style="margin:16px 0 12px;">Our admissions team will contact you within 2&ndash;3 working days. Questions? Call <strong>' . htmlspecialchars(getSitePhone()) . '</strong> (' . htmlspecialchars(getOfficeHours()) . ').</p>'
            . '<p style="margin:22px 0 0;">Best regards,<br>Admission Office<br><strong>' . htmlspecialchars(getSiteName()) . '</strong></p>');
        $sent['family'] = (bool) @mail($inq['email'], 'Inquiry Received ' . $inq['reference_no'] . ' - ' . getSiteName(), $family, emailHeaders(hasSiteEmail() ? getSiteEmail() : ''));
    }
    return $sent;
}

/** Email to the family when the admission team changes the status (only when the admin ticks the box). */
function sendInquiryStatusEmail(array $inq, $newStatus) {
    require_once __DIR__ . '/email_helper.php';
    if (empty($inq['email'])) {
        return false;
    }
    $info = admissionStatuses()[$newStatus] ?? null;
    if (!$info) {
        return false;
    }
    $track = emailSiteUrl() . '/track-inquiry';
    $body = brandEmail('Inquiry update', '<p style="margin:0 0 12px;">Dear ' . htmlspecialchars($inq['father_name']) . ',</p>'
        . '<p style="margin:0 0 12px;">There is an update on the admission inquiry for <strong>' . htmlspecialchars($inq['student_name']) . '</strong> (reference <strong>' . htmlspecialchars($inq['reference_no']) . '</strong>).</p>'
        . emailNote('<strong>Status: ' . htmlspecialchars($info[0]) . '</strong><br>' . htmlspecialchars($info[2]) . (trim((string) ($inq['public_note'] ?? '')) !== '' ? '<br><br>' . nl2br(htmlspecialchars($inq['public_note'])) : ''))
        . '<p style="margin:16px 0 0;">You can always check the progress at <a href="' . htmlspecialchars($track) . '">' . htmlspecialchars($track) . '</a>.</p>');
    return (bool) @mail($inq['email'], 'Inquiry Update ' . $inq['reference_no'] . ' - ' . getSiteName(), $body, emailHeaders(hasSiteEmail() ? getSiteEmail() : ''));
}
