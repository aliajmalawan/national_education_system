<?php
/**
 * Notices & circulars (notices.php, notice.php, home page, AdminCP > Notices & Circulars).
 *
 * The tables are created automatically the first time they are needed, so a deployment never breaks
 * because a database script was forgotten. database/module-1-4-notices.sql holds the same tables.
 *
 * Every "is this notice live right now?" decision is made by the database (NOW()), never by PHP,
 * because the web server and the database server may be set to different time zones.
 */

/** key => [label, colour (contrast-checked on white), icon] */
function noticeCategories() {
    return [
        'general'       => ['General Notices',            '#0B2A4A', 'fa-bullhorn'],
        'circular'      => ['Circulars',                  '#00679E', 'fa-file-lines'],
        'holiday'       => ['Holiday Announcements',      '#07823D', 'fa-umbrella-beach'],
        'exam'          => ['Examination Notices',        '#C5161D', 'fa-pen-to-square'],
        'datesheet'     => ['Date Sheets',                '#9A5B00', 'fa-calendar-days'],
        'exam_schedule' => ['Examination Schedules',      '#7A3E00', 'fa-clock'],
        'admission'     => ['Admission Announcements',    '#1D5FA3', 'fa-user-plus'],
        'academic'      => ['Important Academic Updates', '#64748B', 'fa-graduation-cap'],
    ];
}

function noticeCategoryLabel($key) {
    return noticeCategories()[$key][0] ?? 'Notice';
}

function noticeCategoryPill($key) {
    $info = noticeCategories()[$key] ?? ['Notice', '#64748B', 'fa-bullhorn'];
    return '<span class="notice-pill" style="background:' . $info[1] . ';"><i class="fas ' . $info[2] . '" aria-hidden="true"></i> ' . htmlspecialchars($info[0]) . '</span>';
}

/** Creates the three notice tables when they do not exist yet. Safe to call often. */
function ensureNoticeSchema() {
    global $conn;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (getSetting('notice_schema_v1', '') === '1') {
        return;
    }
    try {
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS notices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(200) NOT NULL,
            category VARCHAR(20) NOT NULL DEFAULT 'general',
            summary VARCHAR(300) NULL,
            body TEXT NULL,
            publish_at DATETIME NOT NULL,
            expires_at DATETIME NULL,
            is_pinned TINYINT(1) NOT NULL DEFAULT 0,
            show_in_ticker TINYINT(1) NOT NULL DEFAULT 0,
            status ENUM('draft','published','archived') NOT NULL DEFAULT 'published',
            created_by VARCHAR(100) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_notice_status (status, publish_at),
            KEY idx_notice_category (category)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS notice_campuses (
            notice_id INT NOT NULL,
            campus_id INT NOT NULL,
            PRIMARY KEY (notice_id, campus_id),
            KEY idx_nc_campus (campus_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS notice_attachments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            notice_id INT NOT NULL,
            file_path VARCHAR(255) NOT NULL,
            display_name VARCHAR(200) NOT NULL,
            file_size INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_na_notice (notice_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        saveSetting('notice_schema_v1', '1');
    } catch (mysqli_sql_exception $e) {
        // no permission to create tables: the notice pages then simply show nothing
    }
}

/** SQL: where a notice is live right now (published, publish time reached, not expired). $a is the table alias. */
function noticeLiveSql($a = 'n') {
    return "($a.status = 'published' AND $a.publish_at <= NOW() AND ($a.expires_at IS NULL OR $a.expires_at > NOW()))";
}

/** SQL: where a notice belongs to the archive (archived by hand, or published and already expired). */
function noticeArchiveSql($a = 'n') {
    return "($a.status = 'archived' OR ($a.status = 'published' AND $a.publish_at <= NOW() AND $a.expires_at IS NOT NULL AND $a.expires_at <= NOW()))";
}

/** SQL: state of a row as one word - draft, scheduled, live, expired or archived. */
function noticeStateSql($a = 'n') {
    return "CASE WHEN $a.status = 'draft' THEN 'draft' WHEN $a.status = 'archived' THEN 'archived' WHEN $a.publish_at > NOW() THEN 'scheduled' WHEN $a.expires_at IS NOT NULL AND $a.expires_at <= NOW() THEN 'expired' ELSE 'live' END";
}

function noticeStateLabel($state) {
    return ['draft' => 'Draft', 'scheduled' => 'Scheduled', 'live' => 'Live', 'expired' => 'Expired (archived)', 'archived' => 'Archived'][$state] ?? ucfirst((string) $state);
}

/**
 * Public list of notices.
 * $o: view ('current' | 'archive'), category, campus (id), q, page, per_page, limit.
 * Returns ['rows' => [...], 'total' => n]. Each row also carries 'campus_names' (empty = all campuses) and 'files'.
 */
function noticeFetch(array $o = []) {
    global $conn;
    ensureNoticeSchema();
    $view = ($o['view'] ?? 'current') === 'archive' ? 'archive' : 'current';
    $where = [$view === 'archive' ? noticeArchiveSql('n') . " AND n.status <> 'draft'" : noticeLiveSql('n')];
    $params = [];
    $types = '';
    if (!empty($o['category']) && isset(noticeCategories()[$o['category']])) {
        $where[] = 'n.category = ?';
        $params[] = $o['category'];
        $types .= 's';
    }
    if (!empty($o['campus'])) {
        // a notice for all campuses has no campus rows; otherwise the chosen campus must be listed
        $where[] = '(NOT EXISTS (SELECT 1 FROM notice_campuses x WHERE x.notice_id = n.id) OR EXISTS (SELECT 1 FROM notice_campuses y WHERE y.notice_id = n.id AND y.campus_id = ?))';
        $params[] = (int) $o['campus'];
        $types .= 'i';
    }
    if (!empty($o['q'])) {
        $like = '%' . $o['q'] . '%';
        $where[] = '(n.title LIKE ? OR n.summary LIKE ? OR n.body LIKE ?)';
        array_push($params, $like, $like, $like);
        $types .= 'sss';
    }
    $where_sql = ' WHERE ' . implode(' AND ', $where);
    $rows = [];
    $total = 0;
    try {
        $stmt = mysqli_prepare($conn, 'SELECT COUNT(*) FROM notices n' . $where_sql);
        if ($types !== '') {
            mysqli_stmt_bind_param($stmt, $types, ...$params);
        }
        mysqli_stmt_execute($stmt);
        mysqli_stmt_bind_result($stmt, $total);
        mysqli_stmt_fetch($stmt);
        mysqli_stmt_close($stmt);

        $per_page = max(1, (int) ($o['per_page'] ?? 10));
        $limit = isset($o['limit']) ? max(1, (int) $o['limit']) : $per_page;
        $offset = isset($o['limit']) ? 0 : (max(1, (int) ($o['page'] ?? 1)) - 1) * $per_page;
        $order = $view === 'archive' ? 'n.publish_at DESC, n.id DESC' : 'n.is_pinned DESC, n.publish_at DESC, n.id DESC';
        $stmt = mysqli_prepare($conn, 'SELECT n.* FROM notices n' . $where_sql . " ORDER BY $order LIMIT $limit OFFSET $offset");
        if ($types !== '') {
            mysqli_stmt_bind_param($stmt, $types, ...$params);
        }
        mysqli_stmt_execute($stmt);
        foreach (dbFetchAll($stmt) as $row) {
            $rows[] = $row;
        }
        mysqli_stmt_close($stmt);
    } catch (mysqli_sql_exception $e) {
        return ['rows' => [], 'total' => 0];
    }
    noticeAttachDetails($rows);
    return ['rows' => $rows, 'total' => (int) $total];
}

/** Adds campus_names and files to a list of notice rows (two small queries for the whole list). */
function noticeAttachDetails(array &$rows) {
    global $conn;
    if (empty($rows)) {
        return;
    }
    $ids = implode(',', array_map(fn($r) => (int) $r['id'], $rows));
    $camp = [];
    $res = mysqli_query($conn, "SELECT nc.notice_id, c.name FROM notice_campuses nc JOIN campuses c ON c.id = nc.campus_id WHERE nc.notice_id IN ($ids) ORDER BY c.display_order, c.id");
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $camp[(int) $r['notice_id']][] = $r['name'];
    }
    $files = [];
    $res = mysqli_query($conn, "SELECT * FROM notice_attachments WHERE notice_id IN ($ids) ORDER BY id");
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $files[(int) $r['notice_id']][] = $r;
    }
    foreach ($rows as &$row) {
        $row['campus_names'] = $camp[(int) $row['id']] ?? [];
        $row['files'] = $files[(int) $row['id']] ?? [];
    }
}

/** One notice by id. Visible when live or archived; drafts and future ones only when $preview (an admin is logged in). */
function noticeGet($id, $preview = false) {
    global $conn;
    ensureNoticeSchema();
    try {
        $stmt = mysqli_prepare($conn, 'SELECT n.*, ' . noticeStateSql('n') . ' AS state FROM notices n WHERE n.id = ?');
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $row = dbFetchOne($stmt);
        mysqli_stmt_close($stmt);
    } catch (mysqli_sql_exception $e) {
        return null;
    }
    if (!$row || (!$preview && in_array($row['state'], ['draft', 'scheduled'], true))) {
        return null;
    }
    $rows = [$row];
    noticeAttachDetails($rows);
    return $rows[0];
}

function noticeUrl($n) {
    return 'notice?id=' . (int) $n['id'];
}

/** "All campuses" or the campus names. */
function noticeAudience($n) {
    return empty($n['campus_names']) ? 'All campuses' : implode(', ', $n['campus_names']);
}

function noticeFileSize($bytes) {
    $bytes = (int) $bytes;
    return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
}

function noticeDate($datetime) {
    return $datetime ? date('d M Y', strtotime($datetime)) : '';
}

/**
 * Saves one uploaded PDF into uploads/notices/. Only genuine PDFs are accepted (checked by content, not by name).
 * Returns ['path' => ..., 'name' => ..., 'size' => ...] or ['error' => 'text'].
 */
function noticeSavePdf(array $file, $destDir) {
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return ['error' => 'A file could not be uploaded. Please try a smaller PDF.'];
    }
    if ($file['size'] > 10 * 1048576) {
        return ['error' => '"' . $file['name'] . '" is larger than 10 MB.'];
    }
    $head = (string) @file_get_contents($file['tmp_name'], false, null, 0, 5);
    if ($head !== '%PDF-') {
        return ['error' => '"' . $file['name'] . '" is not a PDF file.'];
    }
    if (!is_dir($destDir)) {
        mkdir($destDir, 0755, true);
    }
    $name = 'notice_' . time() . '_' . bin2hex(random_bytes(5)) . '.pdf';
    if (!move_uploaded_file($file['tmp_name'], rtrim($destDir, '/') . '/' . $name)) {
        return ['error' => '"' . $file['name'] . '" could not be saved.'];
    }
    $display = preg_replace('/[^\p{L}\p{N} ._()-]+/u', '', pathinfo($file['name'], PATHINFO_FILENAME));
    $display = trim($display) !== '' ? mb_substr(trim($display), 0, 150) : 'Notice';
    return ['path' => 'uploads/notices/' . $name, 'name' => $display . '.pdf', 'size' => (int) $file['size']];
}

/** One notice card for lists (notice board and home page). $compact: smaller version for the home page. */
function renderNoticeCard(array $n, $compact = false) {
    $url = noticeUrl($n);
    $has_files = !empty($n['files']);
    echo '<article class="notice-card' . ($compact ? ' is-compact' : '') . (!empty($n['is_pinned']) ? ' is-pinned' : '') . ' reveal">';
    echo '<div class="notice-date" aria-hidden="true"><strong>' . date('d', strtotime($n['publish_at'])) . '</strong><span>' . date('M Y', strtotime($n['publish_at'])) . '</span></div>';
    echo '<div class="notice-main">';
    echo '<div class="notice-meta">' . noticeCategoryPill($n['category']);
    if (!empty($n['is_pinned'])) {
        echo '<span class="notice-flag"><i class="fas fa-thumbtack" aria-hidden="true"></i> Pinned</span>';
    }
    echo '<span class="notice-audience"><i class="fas fa-school" aria-hidden="true"></i> ' . htmlspecialchars(noticeAudience($n)) . '</span></div>';
    echo '<h3><a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($n['title']) . '</a></h3>';
    if (!$compact && trim((string) $n['summary']) !== '') {
        echo '<p>' . htmlspecialchars($n['summary']) . '</p>';
    }
    echo '<div class="notice-actions">';
    echo '<a class="notice-link" href="' . htmlspecialchars($url) . '">Read notice <i class="fas fa-arrow-right" aria-hidden="true"></i></a>';
    if ($has_files) {
        $f = $n['files'][0];
        echo '<a class="notice-file" href="' . htmlspecialchars($f['file_path']) . '" download target="_blank" rel="noopener"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF' . (count($n['files']) > 1 ? ' (' . count($n['files']) . ')' : '') . '</a>';
    }
    echo '</div></div></article>';
}
