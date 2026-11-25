<?php
/**
 * Bulk data import and export (students, parents, teachers, staff) for AdminCP > Import / Export.
 *
 * Rules every import follows:
 *  - the whole file is checked first; nothing is saved until the person confirms,
 *  - a row with a problem is skipped and listed in the error report, good rows are still imported,
 *  - possible duplicates (inside the file or already in the database) are skipped, or updated when asked,
 *  - a Campus Administrator can only ever import into, or export from, their own campus.
 *
 * database/module-4-import-export.sql holds the same tables for anyone who prefers to create them by hand.
 */

const IMPORT_MAX_ROWS = 5000;
const IMPORT_MAX_BYTES = 5 * 1048576;
const IMPORT_REPORT_MAX_ROWS = 1000;

/** Creates the parents tables and the import history. Safe to call often. */
function ensureImportSchema() {
    global $conn;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (getSetting('import_schema_v1', '') === '1') {
        return;
    }
    try {
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS parents (
            id INT AUTO_INCREMENT PRIMARY KEY,
            campus_id INT NOT NULL,
            name VARCHAR(100) NOT NULL,
            relation ENUM('father','mother','guardian','other') NOT NULL DEFAULT 'father',
            cnic VARCHAR(15) NULL,
            phone VARCHAR(20) NOT NULL,
            email VARCHAR(100) NULL,
            occupation VARCHAR(100) NULL,
            address TEXT NULL,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            created_by VARCHAR(100) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_parent_cnic (cnic),
            KEY idx_parent_campus (campus_id, status),
            KEY idx_parent_phone (phone)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS parent_students (
            parent_id INT NOT NULL,
            student_id INT NOT NULL,
            PRIMARY KEY (parent_id, student_id),
            KEY idx_ps_student (student_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS import_history (
            id INT AUTO_INCREMENT PRIMARY KEY,
            action ENUM('import','export','rejected') NOT NULL,
            entity VARCHAR(20) NOT NULL,
            format VARCHAR(8) NOT NULL,
            file_name VARCHAR(200) NULL,
            campus_id INT NULL,
            campus_label VARCHAR(150) NULL,
            admin_id INT NULL,
            admin_username VARCHAR(100) NULL,
            admin_role VARCHAR(20) NULL,
            duplicate_mode VARCHAR(10) NULL,
            total_rows INT NOT NULL DEFAULT 0,
            imported INT NOT NULL DEFAULT 0,
            updated INT NOT NULL DEFAULT 0,
            duplicates INT NOT NULL DEFAULT 0,
            errors INT NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL,
            notes VARCHAR(255) NULL,
            report_json MEDIUMTEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_hist_campus (campus_id, created_at),
            KEY idx_hist_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        saveSetting('import_schema_v1', '1');
    } catch (mysqli_sql_exception $e) {
        // no permission to create tables: the page reports the problem when it is used
    }
}

// ---------------------------------------------------------------- what can be imported

function importEntities() {
    $c = fn($key, $req, $help, $example, $aliases = []) => ['key' => $key, 'required' => $req, 'help' => $help, 'example' => $example, 'aliases' => $aliases];
    $campus = $c('campus', false, 'Campus name or page address. Needed only when you import for all campuses at once; ignored when you pick one campus.', 'Azeem Campus', ['campusname', 'branch']);
    $phone = fn($req) => $c('phone', $req, 'Mobile or landline, e.g. 03001234567 (+92 and spaces are fine).', '03001234567', ['mobile', 'phonenumber', 'contact', 'mobileno', 'contactno']);
    $email = $c('email', false, 'A valid email address.', 'name@example.com', ['emailaddress']);
    $status = fn($help) => $c('status', false, $help, 'active');

    return [
        'students' => [
            'label' => 'Students', 'singular' => 'student', 'icon' => 'fa-children',
            'columns' => [
                $campus,
                $c('admission_no', false, 'Leave empty to number new students automatically. If it already exists, the row is treated as a duplicate.', '', ['admissionnumber', 'admno', 'regno', 'registrationno']),
                $c('name', true, 'Student name, letters only.', 'Ayesha Khan', ['studentname', 'fullname']),
                $c('father_name', true, 'Father or guardian name, letters only.', 'Imran Khan', ['fathername', 'father', 'guardianname']),
                $c('dob', false, 'Date of birth: 2015-04-23 or 23/04/2015.', '2015-04-23', ['dateofbirth', 'birthdate']),
                $c('gender', false, 'Male or Female.', 'Female'),
                $c('class_name', true, 'Must match a class from the admission form, e.g. Class 3.', 'Class 3', ['class', 'grade', 'classname']),
                $c('section', false, 'Section, e.g. A.', 'A'),
                $phone(false),
                $email,
                $c('address', false, 'Home address.', 'Street 4, Rawalpindi', ['homeaddress']),
                $c('enrolled_on', false, 'Date of enrolment. Today is used when empty.', date('Y-m-d'), ['enrolmentdate', 'admissiondate', 'dateofadmission', 'enrolleddate']),
                $status('active, transferred, left or graduated. Empty means active.'),
                $c('notes', false, 'Any note.', ''),
            ],
        ],
        'parents' => [
            'label' => 'Parents / guardians', 'singular' => 'parent', 'icon' => 'fa-people-roof',
            'columns' => [
                $campus,
                $c('name', true, 'Parent or guardian name, letters only.', 'Imran Khan', ['parentname', 'fullname', 'guardianname']),
                $c('relation', true, 'father, mother, guardian or other.', 'father', ['relationship']),
                $c('cnic', false, 'National ID number, 13 digits (dashes are fine). A CNIC already on file is a duplicate.', '37405-1234567-1', ['nic', 'idcardno', 'cnicno']),
                $phone(true),
                $email,
                $c('occupation', false, 'Occupation.', 'Shopkeeper', ['profession', 'job']),
                $c('address', false, 'Home address.', 'Street 4, Rawalpindi'),
                $c('student_admission_no', false, 'Admission number(s) of this parent\'s child or children already in the system, separated by commas.', 'S2026-00004', ['studentadmissionno', 'studentadmissionnumber', 'childadmissionno', 'children', 'admissionno']),
                $status('active or inactive. Empty means active.'),
            ],
        ],
        'teachers' => [
            'label' => 'Teachers', 'singular' => 'teacher', 'icon' => 'fa-chalkboard-user', 'forced_type' => 'teaching',
            'columns' => [
                $campus,
                $c('employee_no', false, 'Leave empty to number new teachers automatically. If it already exists, the row is treated as a duplicate.', '', ['employeenumber', 'empno', 'staffno', 'employeeid']),
                $c('name', true, 'Teacher name, letters only.', 'Sana Malik', ['teachername', 'fullname', 'staffname']),
                $c('designation', true, 'Position, e.g. Mathematics teacher.', 'Mathematics teacher', ['position', 'subject', 'role', 'title']),
                $phone(false),
                $email,
                $c('joined_on', false, 'Joining date: 2024-08-01 or 01/08/2024.', '2024-08-01', ['joiningdate', 'dateofjoining', 'joineddate']),
                $status('active, on_leave or left. Empty means active.'),
                $c('notes', false, 'Any note.', ''),
            ],
        ],
        'staff' => [
            'label' => 'Other staff', 'singular' => 'staff member', 'icon' => 'fa-people-group',
            'columns' => [
                $campus,
                $c('employee_no', false, 'Leave empty to number new staff automatically. If it already exists, the row is treated as a duplicate.', '', ['employeenumber', 'empno', 'staffno', 'employeeid']),
                $c('name', true, 'Name, letters only.', 'Bilal Ahmed', ['staffname', 'fullname']),
                $c('designation', true, 'Position, e.g. Accountant.', 'Accountant', ['position', 'role', 'title']),
                $c('staff_type', false, 'teaching or non_teaching. Empty means non-teaching.', 'non_teaching', ['stafftype', 'type']),
                $phone(false),
                $email,
                $c('joined_on', false, 'Joining date: 2024-08-01 or 01/08/2024.', '2024-08-01', ['joiningdate', 'dateofjoining', 'joineddate']),
                $status('active, on_leave or left. Empty means active.'),
                $c('notes', false, 'Any note.', ''),
            ],
        ],
    ];
}

function importHeaderKey($h) {
    return preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $h)));
}

function importColumnKeys($entity) {
    return array_column(importEntities()[$entity]['columns'], 'key');
}

// ---------------------------------------------------------------- files: templates, parsing

/** Rows of a template: heading row plus one example row (marked so it is never imported by accident). */
function importTemplateRows($entity) {
    $spec = importEntities()[$entity];
    $head = array_column($spec['columns'], 'key');
    $example = [];
    foreach ($spec['columns'] as $col) {
        $example[] = $col['key'] === 'name' ? $col['example'] . ' (delete this row)' : $col['example'];
    }
    return [$head, $example];
}

function importInstructionRows($entity) {
    $rows = [['Column', 'Required', 'What to enter', 'Example']];
    foreach (importEntities()[$entity]['columns'] as $col) {
        $rows[] = [$col['key'], $col['required'] ? 'Yes' : 'No', $col['help'], $col['example']];
    }
    $rows[] = ['', '', '', ''];
    $rows[] = ['Notes', '', 'Keep the heading row. Delete the example row. One record per row. Up to ' . IMPORT_MAX_ROWS . ' rows per file.', ''];
    return $rows;
}

/**
 * Turns the rows of a spreadsheet into records keyed by column.
 * Returns ['error' => ...] or ['records' => [['line' => n, 'data' => [key => value], 'raw' => [heading => value]]], 'ignored' => [unknown headings]].
 */
function importParseRows($entity, array $rows) {
    $spec = importEntities()[$entity];
    // the first row with something in it is the heading row
    $headIndex = null;
    foreach ($rows as $i => $r) {
        if (count(array_filter($r, fn($v) => $v !== '')) > 0) {
            $headIndex = $i;
            break;
        }
    }
    if ($headIndex === null) {
        return ['error' => 'The file is empty.'];
    }
    $map = [];
    foreach ($spec['columns'] as $col) {
        $map[importHeaderKey($col['key'])] = $col['key'];
        foreach ($col['aliases'] as $a) {
            $map[importHeaderKey($a)] = $col['key'];
        }
    }
    $colFor = [];
    $headings = [];
    $ignored = [];
    foreach ($rows[$headIndex] as $ci => $h) {
        $headings[$ci] = trim((string) $h);
        $k = $map[importHeaderKey($h)] ?? null;
        if ($k !== null && !in_array($k, $colFor, true)) {
            $colFor[$ci] = $k;
        } elseif ($h !== '') {
            $ignored[] = $h;
        }
    }
    $missing = [];
    foreach ($spec['columns'] as $col) {
        if ($col['required'] && !in_array($col['key'], $colFor, true)) {
            $missing[] = $col['key'];
        }
    }
    if ($missing) {
        return ['error' => 'The heading row is missing the required column(s): ' . implode(', ', $missing) . '. Download the template to see the expected headings.'];
    }
    $records = [];
    foreach (array_slice($rows, $headIndex + 1, null, true) as $i => $r) {
        $data = array_fill_keys(array_column($spec['columns'], 'key'), '');
        $raw = [];
        $any = false;
        $isExample = false;
        foreach ($r as $ci => $v) {
            $v = trim((string) $v);
            if ($v !== '') {
                $any = true;
                if (stripos($v, '(delete this row)') !== false) {
                    $isExample = true;
                }
            }
            if (isset($colFor[$ci])) {
                $data[$colFor[$ci]] = $v;
            }
            if (isset($headings[$ci]) && $headings[$ci] !== '') {
                $raw[$headings[$ci]] = mb_substr($v, 0, 200);
            }
        }
        if (!$any || $isExample) {
            continue;   // blank lines and the template's example row
        }
        $records[] = ['line' => $i + 1, 'data' => $data, 'raw' => $raw];
    }
    if (!$records) {
        return ['error' => 'The file has a heading row but no data rows.'];
    }
    if (count($records) > IMPORT_MAX_ROWS) {
        return ['error' => 'The file has ' . count($records) . ' rows. Please import at most ' . IMPORT_MAX_ROWS . ' rows at a time.'];
    }
    return ['records' => $records, 'ignored' => $ignored];
}

/** Reads an uploaded file (.xlsx or .csv) into rows. Returns ['rows' => ...] or ['error' => ...]. */
function importReadUpload(array $file) {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['error' => 'Please choose a file to import.'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return ['error' => 'The file could not be uploaded. Please try again with a smaller file.'];
    }
    if ($file['size'] > IMPORT_MAX_BYTES) {
        return ['error' => 'The file is larger than ' . (IMPORT_MAX_BYTES / 1048576) . ' MB. Please split it into smaller files.'];
    }
    $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    if ($ext === 'xls') {
        return ['error' => 'Old Excel files (.xls) are not supported. In Excel choose File > Save As > "Excel Workbook (.xlsx)" or "CSV UTF-8".'];
    }
    if ($ext === 'xlsx') {
        return xlsxRead($file['tmp_name']) + ['format' => 'xlsx'];
    }
    if ($ext === 'csv' || $ext === 'txt') {
        return csvReadFile($file['tmp_name']) + ['format' => 'csv'];
    }
    return ['error' => 'Please upload an Excel (.xlsx) or CSV (.csv) file.'];
}

// ---------------------------------------------------------------- value cleaning

function importDate($v) {
    $v = trim((string) $v);
    if ($v === '') {
        return '';
    }
    $d = null;
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $v, $m)) {
        $d = [$m[1], $m[2], $m[3]];
    } elseif (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})$/', $v, $m)) {
        $d = [$m[3], $m[2], $m[1]];          // day first, as written in Pakistan
    } elseif (preg_match('/^\d{4,5}$/', $v) && (int) $v > 1000 && (int) $v < 80000) {
        $dt = (new DateTime('1899-12-30'))->modify('+' . (int) $v . ' days');   // Excel's date number
        return $dt->format('Y-m-d');
    }
    if ($d && checkdate((int) $d[1], (int) $d[2], (int) $d[0])) {
        return sprintf('%04d-%02d-%02d', $d[0], $d[1], $d[2]);
    }
    return null;
}

/** Normal local form (03001234567), or null when it is not a phone number. */
function importPhone($v) {
    $v = preg_replace('/[\s()-]+/', '', trim((string) $v));
    if ($v === '') {
        return '';
    }
    if (preg_match('/^\+?92(3\d{9})$/', $v, $m) || preg_match('/^(3\d{9})$/', $v, $m)) {
        return '0' . $m[1];       // Excel drops the leading zero; +92 is the same number
    }
    return preg_match('/^\+?[0-9]{10,13}$/', $v) ? $v : null;
}

function importCnic($v) {
    $d = preg_replace('/\D/', '', (string) $v);
    if ($d === '') {
        return '';
    }
    return strlen($d) === 13 ? substr($d, 0, 5) . '-' . substr($d, 5, 7) . '-' . substr($d, 12) : null;
}

function importPick($v, array $map) {
    $k = strtolower(trim(str_replace(['-', ' '], '_', (string) $v)));
    return $map[$k] ?? null;
}

// ---------------------------------------------------------------- context and validation

/**
 * Everything a row needs to be checked against.
 * $forcedCampusId: the campus every row goes to (0 = take it from each row's campus column).
 * $scopeCampusId: the campus of a Campus Administrator (0 = may use any campus).
 */
function importContext($entity, $forcedCampusId, $scopeCampusId, $duplicateMode) {
    global $conn;
    $campuses = [];
    $res = mysqli_query($conn, 'SELECT id, name, slug FROM campuses' . ($scopeCampusId ? ' WHERE id = ' . (int) $scopeCampusId : '') . ' ORDER BY display_order, id');
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $campuses[(int) $r['id']] = $r;
    }
    $classes = [];
    foreach (admissionClasses() as $cl) {
        $classes[strtolower($cl)] = $cl;
    }
    return ['entity' => $entity, 'campuses' => $campuses, 'forced' => (int) $forcedCampusId, 'scope' => (int) $scopeCampusId, 'mode' => $duplicateMode === 'update' ? 'update' : 'skip', 'classes' => $classes];
}

function importResolveCampus(array $ctx, $value) {
    $value = trim((string) $value);
    if ($ctx['forced']) {
        // A Campus Administrator's file must not carry rows of another campus: they are refused, never moved into this campus.
        if ($ctx['scope'] && $value !== '') {
            $own = $ctx['campuses'][$ctx['scope']] ?? null;
            if (!$own || (strcasecmp($own['name'], $value) !== 0 && strcasecmp((string) $own['slug'], $value) !== 0)) {
                return [0, 'This row is for a campus you cannot import into.'];
            }
        }
        return [$ctx['forced'], ''];
    }
    if ($value === '') {
        return [0, $ctx['scope'] ? '' : 'The campus is missing. Fill the campus column or choose one campus above.'];
    }
    foreach ($ctx['campuses'] as $id => $c) {
        if (strcasecmp($c['name'], $value) === 0 || strcasecmp((string) $c['slug'], $value) === 0) {
            return [$id, ''];
        }
    }
    return [0, $ctx['scope'] ? 'This row is for a campus you cannot import into.' : 'Campus "' . mb_substr($value, 0, 60) . '" was not found.'];
}

/** Checks one record. Returns [clean values, list of problems]. */
function importValidate(array $ctx, array $d) {
    $entity = $ctx['entity'];
    $e = [];
    $out = [];
    $namePattern = '/^[\p{L}\p{M}][\p{L}\p{M}\s.\'\x{2019}-]{1,99}$/u';

    [$campusId, $campusErr] = importResolveCampus($ctx, $d['campus']);
    if ($campusId === 0 && $campusErr === '') {
        $campusId = $ctx['scope'];
    }
    if ($campusErr !== '') {
        $e[] = $campusErr;
    }
    if ($ctx['scope'] && $campusId && $campusId !== $ctx['scope']) {
        $e[] = 'This row is for a campus you cannot import into.';
    }
    $out['campus_id'] = $campusId;

    $out['name'] = trim($d['name']);
    if (!preg_match($namePattern, $out['name'])) {
        $e[] = 'Name must use letters only (2 to 100 characters).';
    }

    $phone = importPhone($d['phone'] ?? '');
    if ($phone === null) {
        $e[] = 'The phone number is not valid (example: 03001234567).';
    }
    $out['phone'] = (string) $phone;
    $email = trim((string) ($d['email'] ?? ''));
    if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 100)) {
        $e[] = 'The email address is not valid.';
    }
    $out['email'] = $email;

    if ($entity === 'students') {
        $out['father_name'] = trim($d['father_name']);
        if (!preg_match($namePattern, $out['father_name'])) {
            $e[] = 'Father name must use letters only.';
        }
        $cl = trim($d['class_name']);
        if (preg_match('/^\d{1,2}$/', $cl)) {
            $cl = 'Class ' . (int) $cl;
        }
        $out['class_name'] = $ctx['classes'][strtolower($cl)] ?? '';
        if ($out['class_name'] === '') {
            $e[] = 'Class "' . mb_substr($d['class_name'], 0, 40) . '" is not one of the school classes.';
        }
        $dob = importDate($d['dob']);
        if ($dob === null || ($dob !== '' && $dob > date('Y-m-d'))) {
            $e[] = 'The date of birth is not valid (example: 2015-04-23).';
            $dob = '';
        }
        $out['dob'] = $dob;
        $g = $d['gender'] === '' ? '' : importPick($d['gender'], ['male' => 'Male', 'm' => 'Male', 'boy' => 'Male', 'female' => 'Female', 'f' => 'Female', 'girl' => 'Female']);
        if ($g === null) {
            $e[] = 'Gender must be Male or Female.';
            $g = '';
        }
        $out['gender'] = $g;
        $enrolled = importDate($d['enrolled_on']);
        if ($enrolled === null) {
            $e[] = 'The enrolment date is not valid (example: 2026-04-01).';
            $enrolled = date('Y-m-d');
        }
        $out['enrolled_on'] = $enrolled === '' ? date('Y-m-d') : $enrolled;
        $st = $d['status'] === '' ? 'active' : importPick($d['status'], ['active' => 'active', 'transferred' => 'transferred', 'left' => 'left', 'graduated' => 'graduated']);
        if ($st === null) {
            $e[] = 'Status must be active, transferred, left or graduated.';
            $st = 'active';
        }
        $out['status'] = $st;
        $out['section'] = mb_substr(trim($d['section']), 0, 20);
        $out['address'] = trim($d['address']);
        $out['notes'] = trim($d['notes']);
        $adm = trim($d['admission_no']);
        if ($adm !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9\/-]{0,23}$/', $adm)) {
            $e[] = 'The admission number may use letters, digits, - and / only (up to 24 characters).';
            $adm = '';
        }
        $out['admission_no'] = $adm;
    } elseif ($entity === 'parents') {
        $rel = importPick($d['relation'], ['father' => 'father', 'mother' => 'mother', 'guardian' => 'guardian', 'other' => 'other']);
        if ($rel === null) {
            $e[] = 'Relation must be father, mother, guardian or other.';
            $rel = 'father';
        }
        $out['relation'] = $rel;
        if ($out['phone'] === '') {
            $e[] = 'The phone number is required.';
        }
        $cnic = importCnic($d['cnic']);
        if ($cnic === null) {
            $e[] = 'The CNIC must have 13 digits (example: 37405-1234567-1).';
            $cnic = '';
        }
        $out['cnic'] = $cnic;
        $out['occupation'] = mb_substr(trim($d['occupation']), 0, 100);
        $out['address'] = trim($d['address']);
        $st = $d['status'] === '' ? 'active' : importPick($d['status'], ['active' => 'active', 'inactive' => 'inactive']);
        if ($st === null) {
            $e[] = 'Status must be active or inactive.';
            $st = 'active';
        }
        $out['status'] = $st;
        $out['students'] = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) $d['student_admission_no'])))));
    } else {   // teachers and other staff
        $out['designation'] = trim($d['designation']);
        if ($out['designation'] === '' || mb_strlen($out['designation']) > 100) {
            $e[] = 'The designation is required.';
        }
        if (!empty(importEntities()[$entity]['forced_type'])) {
            $out['staff_type'] = importEntities()[$entity]['forced_type'];
        } else {
            $t = ($d['staff_type'] ?? '') === '' ? 'non_teaching' : importPick($d['staff_type'], ['teaching' => 'teaching', 'teacher' => 'teaching', 'non_teaching' => 'non_teaching', 'nonteaching' => 'non_teaching']);
            if ($t === null) {
                $e[] = 'Staff type must be teaching or non_teaching.';
                $t = 'non_teaching';
            }
            $out['staff_type'] = $t;
        }
        $joined = importDate($d['joined_on']);
        if ($joined === null) {
            $e[] = 'The joining date is not valid (example: 2024-08-01).';
            $joined = '';
        }
        $out['joined_on'] = $joined;
        $st = $d['status'] === '' ? 'active' : importPick($d['status'], ['active' => 'active', 'on_leave' => 'on_leave', 'onleave' => 'on_leave', 'left' => 'left']);
        if ($st === null) {
            $e[] = 'Status must be active, on_leave or left.';
            $st = 'active';
        }
        $out['status'] = $st;
        $out['notes'] = trim($d['notes']);
        $emp = trim($d['employee_no']);
        if ($emp !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9\/-]{0,23}$/', $emp)) {
            $e[] = 'The employee number may use letters, digits, - and / only (up to 24 characters).';
            $emp = '';
        }
        $out['employee_no'] = $emp;
    }
    return [$out, $e];
}

// ---------------------------------------------------------------- duplicates and saving

function importOne($sql, $types, array $params) {
    global $conn;
    $stmt = mysqli_prepare($conn, $sql);
    if ($params) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $row = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
    return $row;
}

function importExec($sql, $types, array $params) {
    global $conn;
    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $n = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    return $n;
}

/** Keys that identify a record inside one file (so the same person twice in one file is caught). */
function importFileKeys($entity, array $v) {
    $n = mb_strtolower($v['name']);
    if ($entity === 'students') {
        $keys = [];
        if ($v['admission_no'] !== '') {
            $keys[] = 'adm|' . strtolower($v['admission_no']);
        }
        $keys[] = 'p|' . $n . '|' . mb_strtolower($v['father_name']) . '|' . ($v['dob'] !== '' ? $v['dob'] : 'c:' . $v['class_name']);
        return $keys;
    }
    if ($entity === 'parents') {
        $keys = ['p|' . $n . '|' . $v['phone']];
        if ($v['cnic'] !== '') {
            $keys[] = 'cnic|' . $v['cnic'];
        }
        return $keys;
    }
    $keys = [];
    if ($v['employee_no'] !== '') {
        $keys[] = 'emp|' . strtolower($v['employee_no']);
    }
    $keys[] = 'p|' . $n . '|' . ($v['phone'] !== '' ? $v['phone'] : 'd:' . mb_strtolower($v['designation']));
    return $keys;
}

/**
 * Looks for a record that is already in the database.
 * Returns null (no duplicate) or ['id' => n, 'campus_id' => n, 'by_key' => bool, 'label' => text].
 * A Campus Administrator only ever matches against their own campus.
 */
function importFindExisting(array $ctx, array $v) {
    $entity = $ctx['entity'];
    $scope = $ctx['scope'] ? ' AND campus_id = ' . (int) $ctx['scope'] : '';
    if ($entity === 'students') {
        if ($v['admission_no'] !== '') {
            $r = importOne('SELECT id, campus_id, admission_no FROM students WHERE admission_no = ?', 's', [$v['admission_no']]);
            if ($r) {
                return ['id' => (int) $r['id'], 'campus_id' => (int) $r['campus_id'], 'by_key' => true, 'label' => 'admission number ' . $r['admission_no'], 'visible' => !$ctx['scope'] || (int) $r['campus_id'] === $ctx['scope']];
            }
        }
        $r = importOne('SELECT id, campus_id, admission_no FROM students WHERE LOWER(name) = ? AND LOWER(father_name) = ? AND ((dob IS NOT NULL AND dob = ?) OR ((dob IS NULL OR ? = \'\') AND class_name = ?))' . $scope . ' LIMIT 1',
            'sssss', [mb_strtolower($v['name']), mb_strtolower($v['father_name']), $v['dob'], $v['dob'], $v['class_name']]);
        return $r ? ['id' => (int) $r['id'], 'campus_id' => (int) $r['campus_id'], 'by_key' => false, 'label' => 'the same student (' . ($r['admission_no'] ?: 'no number') . ')', 'visible' => true] : null;
    }
    if ($entity === 'parents') {
        if ($v['cnic'] !== '') {
            $r = importOne('SELECT id, campus_id FROM parents WHERE cnic = ?', 's', [$v['cnic']]);
            if ($r) {
                return ['id' => (int) $r['id'], 'campus_id' => (int) $r['campus_id'], 'by_key' => true, 'label' => 'CNIC ' . $v['cnic'], 'visible' => !$ctx['scope'] || (int) $r['campus_id'] === $ctx['scope']];
            }
        }
        $r = importOne('SELECT id, campus_id FROM parents WHERE LOWER(name) = ? AND phone = ?' . $scope . ' LIMIT 1', 'ss', [mb_strtolower($v['name']), $v['phone']]);
        return $r ? ['id' => (int) $r['id'], 'campus_id' => (int) $r['campus_id'], 'by_key' => false, 'label' => 'the same name and phone number', 'visible' => true] : null;
    }
    // staff / teachers
    if ($v['employee_no'] !== '') {
        $r = importOne('SELECT id, campus_id, employee_no FROM staff WHERE employee_no = ?', 's', [$v['employee_no']]);
        if ($r) {
            return ['id' => (int) $r['id'], 'campus_id' => (int) $r['campus_id'], 'by_key' => true, 'label' => 'employee number ' . $r['employee_no'], 'visible' => !$ctx['scope'] || (int) $r['campus_id'] === $ctx['scope']];
        }
    }
    $r = importOne('SELECT id, campus_id, employee_no FROM staff WHERE LOWER(name) = ? AND ((? <> \'\' AND phone = ?) OR (? <> \'\' AND email = ?) OR (campus_id = ? AND LOWER(designation) = ?))' . $scope . ' LIMIT 1',
        'sssssis', [mb_strtolower($v['name']), $v['phone'], $v['phone'], $v['email'], $v['email'], $v['campus_id'], mb_strtolower($v['designation'])]);
    return $r ? ['id' => (int) $r['id'], 'campus_id' => (int) $r['campus_id'], 'by_key' => false, 'label' => 'the same person (' . ($r['employee_no'] ?: 'no number') . ')', 'visible' => true] : null;
}

/** Admission numbers -> student ids, only within the campus the parent belongs to. Returns [ids, missing numbers]. */
function importFindStudents($campusId, array $numbers) {
    $ids = [];
    $missing = [];
    foreach ($numbers as $no) {
        $r = importOne('SELECT id FROM students WHERE admission_no = ? AND campus_id = ?', 'si', [$no, $campusId]);
        if ($r) {
            $ids[] = (int) $r['id'];
        } else {
            $missing[] = $no;
        }
    }
    return [$ids, $missing];
}

function importLinkStudents($parentId, array $studentIds) {
    foreach ($studentIds as $sid) {
        importExec('INSERT IGNORE INTO parent_students (parent_id, student_id) VALUES (?, ?)', 'ii', [$parentId, $sid]);
    }
}

/** Saves one checked record. Returns 'inserted' or 'updated'. $existingId > 0 means update that record. */
function importSave(array $ctx, array $v, $existingId, $by) {
    global $conn;
    $entity = $ctx['entity'];
    $nul = fn($x) => $x === '' ? null : $x;
    if ($entity === 'students') {
        if ($existingId) {
            importExec('UPDATE students SET campus_id=?, name=?, father_name=?, dob=?, gender=?, class_name=?, section=?, phone=?, email=?, address=?, enrolled_on=?, status=?, notes=? WHERE id=?' . ($ctx['scope'] ? ' AND campus_id = ' . (int) $ctx['scope'] : ''),
                'issssssssssssi', [$v['campus_id'], $v['name'], $v['father_name'], $nul($v['dob']), $nul($v['gender']), $v['class_name'], $v['section'], $v['phone'], $v['email'], $v['address'], $v['enrolled_on'], $v['status'], $v['notes'], $existingId]);
            return 'updated';
        }
        importExec('INSERT INTO students (admission_no, campus_id, name, father_name, dob, gender, class_name, section, phone, email, address, enrolled_on, status, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            'sisssssssssssss', [$nul($v['admission_no']), $v['campus_id'], $v['name'], $v['father_name'], $nul($v['dob']), $nul($v['gender']), $v['class_name'], $v['section'], $v['phone'], $v['email'], $v['address'], $v['enrolled_on'], $v['status'], $v['notes'], $by]);
        if ($v['admission_no'] === '') {
            $id = (int) mysqli_insert_id($conn);
            importExec('UPDATE students SET admission_no = ? WHERE id = ?', 'si', [studentAdmissionNo($id, $v['enrolled_on']), $id]);
        }
        return 'inserted';
    }
    if ($entity === 'parents') {
        if ($existingId) {
            importExec('UPDATE parents SET campus_id=?, name=?, relation=?, cnic=?, phone=?, email=?, occupation=?, address=?, status=? WHERE id=?' . ($ctx['scope'] ? ' AND campus_id = ' . (int) $ctx['scope'] : ''),
                'issssssssi', [$v['campus_id'], $v['name'], $v['relation'], $nul($v['cnic']), $v['phone'], $v['email'], $v['occupation'], $v['address'], $v['status'], $existingId]);
            $pid = $existingId;
            $res = 'updated';
        } else {
            importExec('INSERT INTO parents (campus_id, name, relation, cnic, phone, email, occupation, address, status, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)',
                'isssssssss', [$v['campus_id'], $v['name'], $v['relation'], $nul($v['cnic']), $v['phone'], $v['email'], $v['occupation'], $v['address'], $v['status'], $by]);
            $pid = (int) mysqli_insert_id($conn);
            $res = 'inserted';
        }
        if (!empty($v['students'])) {
            importLinkStudents($pid, importFindStudents($v['campus_id'], $v['students'])[0]);
        }
        return $res;
    }
    if ($existingId) {
        importExec('UPDATE staff SET campus_id=?, name=?, designation=?, staff_type=?, phone=?, email=?, joined_on=?, status=?, notes=? WHERE id=?' . ($ctx['scope'] ? ' AND campus_id = ' . (int) $ctx['scope'] : ''),
            'issssssssi', [$v['campus_id'], $v['name'], $v['designation'], $v['staff_type'], $v['phone'], $v['email'], $nul($v['joined_on']), $v['status'], $v['notes'], $existingId]);
        return 'updated';
    }
    importExec('INSERT INTO staff (employee_no, campus_id, name, designation, staff_type, phone, email, joined_on, status, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
        'sisssssssss', [$nul($v['employee_no']), $v['campus_id'], $v['name'], $v['designation'], $v['staff_type'], $v['phone'], $v['email'], $nul($v['joined_on']), $v['status'], $v['notes'], $by]);
    if ($v['employee_no'] === '') {
        $id = (int) mysqli_insert_id($conn);
        importExec('UPDATE staff SET employee_no = ? WHERE id = ?', 'si', [staffEmployeeNo($id), $id]);
    }
    return 'inserted';
}

/**
 * Checks every record and, when $commit is true, saves the good ones (in one transaction).
 * Returns ['total','ready','inserted','updated','duplicates','errors','problems' => [['line','status','message','raw']]].
 */
function importProcess(array $ctx, array $records, $commit, $by = 'Admin') {
    global $conn;
    $rep = ['total' => count($records), 'ready' => 0, 'inserted' => 0, 'updated' => 0, 'duplicates' => 0, 'errors' => 0, 'problems' => []];
    $seen = [];
    $problem = function ($rec, $status, $msg) use (&$rep) {
        $rep[$status === 'error' ? 'errors' : 'duplicates']++;
        if (count($rep['problems']) < IMPORT_REPORT_MAX_ROWS) {
            $rep['problems'][] = ['line' => $rec['line'], 'status' => $status, 'message' => $msg, 'raw' => $rec['raw']];
        }
    };
    if ($commit) {
        mysqli_begin_transaction($conn);
    }
    try {
        foreach ($records as $rec) {
            [$v, $errs] = importValidate($ctx, $rec['data']);
            if ($ctx['entity'] === 'parents' && !$errs && !empty($v['students'])) {
                [, $missing] = importFindStudents($v['campus_id'], $v['students']);
                if ($missing) {
                    $errs[] = 'Student admission number(s) not found in this campus: ' . implode(', ', array_slice($missing, 0, 5)) . '.';
                }
            }
            if ($errs) {
                $problem($rec, 'error', implode(' ', $errs));
                continue;
            }
            // duplicates inside the file
            $dupLine = null;
            foreach (importFileKeys($ctx['entity'], $v) as $k) {
                if (isset($seen[$k])) {
                    $dupLine = $seen[$k];
                    break;
                }
            }
            if ($dupLine !== null) {
                $problem($rec, 'duplicate', 'Same record as row ' . $dupLine . ' of this file.');
                continue;
            }
            foreach (importFileKeys($ctx['entity'], $v) as $k) {
                $seen[$k] = $rec['line'];
            }
            // duplicates already in the database
            $existing = importFindExisting($ctx, $v);
            $updateId = 0;
            if ($existing) {
                if ($ctx['mode'] === 'update' && $existing['by_key'] && $existing['visible']) {
                    $updateId = $existing['id'];
                } else {
                    $msg = $existing['visible'] ? 'Already exists: ' . $existing['label'] . '.' . ($ctx['mode'] === 'update' && !$existing['by_key'] ? ' Only records with a matching number or CNIC can be updated.' : '') : 'This number is already used by another record.';
                    $problem($rec, 'duplicate', $msg);
                    continue;
                }
            }
            if (!$commit) {
                $rep['ready']++;
                if ($updateId) {
                    $rep['updated']++;
                }
                continue;
            }
            try {
                $res = importSave($ctx, $v, $updateId, $by);
                $rep[$res]++;
                $rep['ready']++;
            } catch (mysqli_sql_exception $ex) {
                $problem($rec, 'error', 'This row could not be saved (' . (mysqli_errno($conn) === 1062 ? 'a number or CNIC is already used' : 'please check the values') . ').');
            }
        }
        if ($commit) {
            mysqli_commit($conn);
        }
    } catch (Throwable $t) {
        if ($commit) {
            mysqli_rollback($conn);
        }
        throw $t;
    }
    return $rep;
}

// ---------------------------------------------------------------- history

function importLog(array $f) {
    global $conn;
    $f += ['action' => 'import', 'entity' => '', 'format' => '', 'file_name' => null, 'campus_id' => null, 'campus_label' => null, 'duplicate_mode' => null, 'total_rows' => 0, 'imported' => 0, 'updated' => 0, 'duplicates' => 0, 'errors' => 0, 'status' => 'completed', 'notes' => null, 'report_json' => null];
    $adminId = (int) ($_SESSION['admin_id'] ?? 0);
    $user = (string) ($_SESSION['admin_username'] ?? '');
    $role = (string) ($_SESSION['admin_role'] ?? '');
    $file = $f['file_name'] !== null ? mb_substr(preg_replace('/[^\p{L}\p{N}._ -]/u', '_', basename((string) $f['file_name'])), 0, 200) : null;
    $stmt = mysqli_prepare($conn, 'INSERT INTO import_history (action, entity, format, file_name, campus_id, campus_label, admin_id, admin_username, admin_role, duplicate_mode, total_rows, imported, updated, duplicates, errors, status, notes, report_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    mysqli_stmt_bind_param($stmt, 'ssssisisssiiiiisss', $f['action'], $f['entity'], $f['format'], $file, $f['campus_id'], $f['campus_label'], $adminId, $user, $role, $f['duplicate_mode'], $f['total_rows'], $f['imported'], $f['updated'], $f['duplicates'], $f['errors'], $f['status'], $f['notes'], $f['report_json']);
    mysqli_stmt_execute($stmt);
    $id = (int) mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
    return $id;
}

/** Rows of the error report (CSV / Excel): line, result, reason, then the original values. */
function importReportRows(array $problems) {
    $cols = [];
    foreach ($problems as $p) {
        foreach (array_keys($p['raw']) as $k) {
            if (!in_array($k, $cols, true)) {
                $cols[] = $k;
            }
        }
    }
    $rows = [array_merge(['row_in_file', 'result', 'reason'], $cols)];
    foreach ($problems as $p) {
        $row = [$p['line'], $p['status'] === 'error' ? 'Error' : 'Duplicate', $p['message']];
        foreach ($cols as $k) {
            $row[] = $p['raw'][$k] ?? '';
        }
        $rows[] = $row;
    }
    return $rows;
}

// ---------------------------------------------------------------- export

/** Heading row plus one row per record. $scopeCampusId (0 = every campus) is always applied. */
function importExportRows($entity, $campusId, $statusFilter, $scopeCampusId) {
    global $conn;
    $campusId = $scopeCampusId ? (int) $scopeCampusId : (int) $campusId;
    $spec = importEntities()[$entity];
    $heads = array_column($spec['columns'], 'key');
    $rows = [$heads];
    $table = $entity === 'students' ? 'students' : ($entity === 'parents' ? 'parents' : 'staff');
    $where = '1=1';
    $params = [];
    $types = '';
    if ($campusId) {
        $where .= ' AND t.campus_id = ?';
        $params[] = $campusId;
        $types .= 'i';
    }
    if ($entity === 'teachers') {
        $where .= " AND t.staff_type = 'teaching'";
    }
    if ($statusFilter !== '') {
        $where .= ' AND t.status = ?';
        $params[] = $statusFilter;
        $types .= 's';
    }
    $sql = "SELECT t.*, c.name AS campus_name FROM `$table` t LEFT JOIN campuses c ON c.id = t.campus_id WHERE $where ORDER BY c.display_order, t.campus_id, t.id";
    $stmt = mysqli_prepare($conn, $sql);
    if ($params) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $data = dbFetchAll($stmt);
    mysqli_stmt_close($stmt);
    $links = [];
    if ($entity === 'parents' && $data) {
        $res = mysqli_query($conn, 'SELECT ps.parent_id, s.admission_no FROM parent_students ps JOIN students s ON s.id = ps.student_id ORDER BY s.admission_no');
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $links[(int) $r['parent_id']][] = $r['admission_no'];
        }
    }
    foreach ($data as $r) {
        $line = [];
        foreach ($heads as $h) {
            if ($h === 'campus') {
                $line[] = (string) $r['campus_name'];
            } elseif ($h === 'class_name') {
                $line[] = (string) $r['class_name'];
            } elseif ($h === 'student_admission_no') {
                $line[] = implode(', ', $links[(int) $r['id']] ?? []);
            } else {
                $line[] = (string) ($r[$h] ?? '');
            }
        }
        $rows[] = $line;
    }
    return $rows;
}

function importStatusOptions($entity) {
    if ($entity === 'students') {
        return studentStatuses();
    }
    if ($entity === 'parents') {
        return ['active' => 'Active', 'inactive' => 'Inactive'];
    }
    return staffStatuses();
}
