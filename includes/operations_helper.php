<?php
/**
 * Campus operations: campus administrators, student records and staff records.
 *
 * The extra columns and tables are created automatically the first time they are needed, so a deployment
 * never breaks because a database script was forgotten. database/module-3-2-campus-management.sql holds the
 * same changes for anyone who prefers to run them by hand.
 *
 * Isolation rule used everywhere: every operational record carries a campus_id, and a Campus Administrator
 * only ever reads or writes records with their own campus_id (see AdminCP/includes/admin_guard.php).
 */

/** Adds campus_id and the new role to admin_users, and creates the students and staff tables. Safe to call often. */
function ensureOperationsSchema() {
    global $conn;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (getSetting('operations_schema_v1', '') === '1') {
        return;
    }
    try {
        $have = [];
        $res = mysqli_query($conn, 'SHOW COLUMNS FROM admin_users');
        while ($res && ($col = mysqli_fetch_assoc($res))) {
            $have[$col['Field']] = true;
        }
        if (empty($have['campus_id'])) {
            mysqli_query($conn, 'ALTER TABLE admin_users ADD COLUMN `campus_id` INT NULL');
            mysqli_query($conn, 'ALTER TABLE admin_users ADD KEY idx_admin_campus (campus_id)');
        }
        mysqli_query($conn, "ALTER TABLE admin_users MODIFY `role` ENUM('super_admin','admin','campus_admin','moderator') NOT NULL DEFAULT 'admin'");

        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS students (
            id INT AUTO_INCREMENT PRIMARY KEY,
            admission_no VARCHAR(24) NULL,
            campus_id INT NOT NULL,
            inquiry_id INT NULL,
            name VARCHAR(100) NOT NULL,
            father_name VARCHAR(100) NOT NULL,
            dob DATE NULL,
            gender VARCHAR(10) NULL,
            class_name VARCHAR(60) NOT NULL,
            section VARCHAR(20) NULL,
            phone VARCHAR(20) NULL,
            email VARCHAR(100) NULL,
            address TEXT NULL,
            enrolled_on DATE NOT NULL,
            status ENUM('active','transferred','left','graduated') NOT NULL DEFAULT 'active',
            notes TEXT NULL,
            created_by VARCHAR(100) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_student_admission (admission_no),
            UNIQUE KEY uq_student_inquiry (inquiry_id),
            KEY idx_student_campus (campus_id, status),
            KEY idx_student_class (class_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS staff (
            id INT AUTO_INCREMENT PRIMARY KEY,
            employee_no VARCHAR(24) NULL,
            campus_id INT NOT NULL,
            name VARCHAR(100) NOT NULL,
            designation VARCHAR(100) NOT NULL,
            staff_type ENUM('teaching','non_teaching') NOT NULL DEFAULT 'teaching',
            phone VARCHAR(20) NULL,
            email VARCHAR(100) NULL,
            joined_on DATE NULL,
            status ENUM('active','on_leave','left') NOT NULL DEFAULT 'active',
            notes TEXT NULL,
            created_by VARCHAR(100) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_staff_employee (employee_no),
            KEY idx_staff_campus (campus_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        saveSetting('operations_schema_v1', '1');
    } catch (mysqli_sql_exception $e) {
        // no permission to change the schema: the screens report the problem when they try to save
    }
}

/** key => label of the roles an admin account can have. */
function adminRoleLabels() {
    return ['super_admin' => 'Super Admin', 'admin' => 'Admin (all campuses)', 'campus_admin' => 'Campus Admin (one campus)', 'moderator' => 'Moderator'];
}

function studentStatuses() {
    return ['active' => 'Active', 'transferred' => 'Transferred', 'left' => 'Left', 'graduated' => 'Graduated'];
}

function staffStatuses() {
    return ['active' => 'Active', 'on_leave' => 'On leave', 'left' => 'Left'];
}

function staffTypes() {
    return ['teaching' => 'Teaching staff', 'non_teaching' => 'Non-teaching staff'];
}

/** S2026-00012: readable and unique. */
function studentAdmissionNo($id, $enrolledOn = null) {
    return 'S' . ($enrolledOn ? date('Y', strtotime($enrolledOn)) : date('Y')) . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
}

/** E-00012 */
function staffEmployeeNo($id) {
    return 'E-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
}

/** Password rule for admin accounts: at least 10 characters with a letter and a digit. Returns '' when fine, else the problem. */
function adminPasswordProblem($password) {
    if (mb_strlen($password) < 10) {
        return 'The password must be at least 10 characters long.';
    }
    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
        return 'The password must contain at least one letter and one number.';
    }
    return '';
}

/** Does this campus still have records that depend on it? Returns a list like ['3 students', '1 staff member'] (empty = none). */
function campusDependencies($campusId) {
    global $conn;
    $campusId = (int) $campusId;
    $checks = ['students' => ['students', 'student'], 'staff' => ['staff members', 'staff member'], 'admin_users' => ['admin accounts', 'admin account'], 'parents' => ['parents', 'parent'], 'admissions' => ['admission inquiries', 'admission inquiry'], 'contacts' => ['contact messages', 'contact message'], 'notice_campuses' => ['notices', 'notice']];
    $found = [];
    foreach ($checks as $table => [$plural, $singular]) {
        try {
            $r = mysqli_query($conn, "SELECT COUNT(*) AS n FROM `$table` WHERE campus_id = $campusId");
            $n = $r ? (int) mysqli_fetch_assoc($r)['n'] : 0;
        } catch (mysqli_sql_exception $e) {
            $n = 0;
        }
        if ($n > 0) {
            $found[] = $n . ' ' . ($n === 1 ? $singular : $plural);
        }
    }
    return $found;
}
