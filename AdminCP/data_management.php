<?php
require_once '../includes/config.php';
require_once __DIR__ . '/includes/admin_guard.php';   // login check, idle timeout, CSRF protection, role and campus rules

if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}
// Student, parent and staff records are sensitive: only these roles may import or export them (a Moderator may not)
requireAdminRole(['super_admin', 'admin', 'campus_admin']);
ensureOperationsSchema();
ensureCampusSchema();
ensureImportSchema();

$scoped = adminIsScoped();
$scope_id = $scoped ? adminCampusId() : 0;
$entities = importEntities();
$by = $_SESSION['admin_name'] ?? 'Admin';

// the campuses this account may import into / export from
$campus_rows = [];
$cres = mysqli_query($conn, 'SELECT id, name FROM campuses WHERE 1=1' . adminScopeSql('id') . ' ORDER BY display_order ASC, id ASC');
while ($cres && ($c = mysqli_fetch_assoc($cres))) {
    $campus_rows[(int) $c['id']] = $c['name'];
}

/** Sends a file to the browser (bypassing the page buffer that adds form tokens to HTML) and stops. */
function dmDownload($filename, $mime, $body) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
    header('Content-Length: ' . strlen($body));
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    echo $body;
    exit;
}

function dmSendRows($rows, $format, $baseName, array $extraSheets = [], array $widths = []) {
    if ($format === 'xlsx') {
        dmDownload($baseName . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', xlsxWrite(['Data' => $rows] + $extraSheets, $widths));
    }
    dmDownload($baseName . '.csv', 'text/csv; charset=UTF-8', csvBuild($rows));
}

function dmTempPath($token) {
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nes_import_' . $token . '.json';
}

function dmLoadPending($token) {
    $token = (string) $token;
    if (!preg_match('/^[a-f0-9]{32}$/', $token) || empty($_SESSION['import_tokens'][$token]) || (int) $_SESSION['import_tokens'][$token] !== (int) ($_SESSION['admin_id'] ?? -1)) {
        return null;
    }
    $p = dmTempPath($token);
    $j = is_file($p) ? json_decode((string) file_get_contents($p), true) : null;
    return is_array($j) ? $j : null;
}

function dmDropPending($token) {
    @unlink(dmTempPath($token));
    unset($_SESSION['import_tokens'][$token]);
}

// forget half-finished imports older than an hour
foreach (glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nes_import_*.json') ?: [] as $old) {
    if (filemtime($old) < time() - 3600) {
        @unlink($old);
    }
}

$formats = ['csv' => 'CSV', 'xlsx' => 'Excel (.xlsx)'];

// ---- downloads that read no records: the blank templates ----
if (isset($_GET['template'])) {
    $e = (string) $_GET['template'];
    $f = isset($formats[$_GET['format'] ?? '']) ? $_GET['format'] : 'csv';
    if (!isset($entities[$e])) {
        http_response_code(404);
        exit('Unknown template.');
    }
    $rows = importTemplateRows($e);
    $widths = [];
    foreach ($rows[0] as $i => $h) {
        $widths[$i] = max(14, strlen($h) + 4);
    }
    dmSendRows($rows, $f, 'template-' . $e, ['Instructions' => importInstructionRows($e)], ['Data' => $widths, 'Instructions' => [0 => 22, 1 => 10, 2 => 90, 3 => 26]]);
}

// ---- downloads of an error report of an earlier import (only for the campus the account may see) ----
if (isset($_GET['report'])) {
    $id = (int) $_GET['report'];
    $f = isset($formats[$_GET['format'] ?? '']) ? $_GET['format'] : 'csv';
    $stmt = mysqli_prepare($conn, 'SELECT entity, report_json, created_at FROM import_history WHERE id = ?' . adminScopeSql('campus_id'));
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $h = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
    $problems = $h ? json_decode((string) $h['report_json'], true) : null;
    if (!$h || !$problems) {
        http_response_code(404);
        exit('That report is not available.');
    }
    dmSendRows(importReportRows($problems), $f, 'import-errors-' . (int) $id);
}
if (isset($_GET['preview_report'])) {
    $pending = dmLoadPending($_GET['preview_report']);
    if (!$pending) {
        http_response_code(404);
        exit('That check has expired. Please upload the file again.');
    }
    dmSendRows(importReportRows($pending['report']['problems']), isset($formats[$_GET['format'] ?? '']) ? $_GET['format'] : 'csv', 'import-check-errors');
}

$message = '';
$message_ok = true;
$preview = null;
$entity = isset($entities[$_POST['entity'] ?? '']) ? $_POST['entity'] : 'students';
$dup_mode = ($_POST['dup_mode'] ?? 'skip') === 'update' ? 'update' : 'skip';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    // ---- 1. check the file (nothing is saved yet) ----
    if ($action === 'analyze') {
        $forced = $scoped ? $scope_id : (int) ($_POST['campus_id'] ?? 0);
        $campus_label = $forced ? ($campus_rows[$forced] ?? '') : 'Each row\'s own campus';
        $file = $_FILES['import_file'] ?? ['error' => UPLOAD_ERR_NO_FILE];
        if ($forced && !isset($campus_rows[$forced])) {
            $message = 'Please choose a campus from the list.';
            $message_ok = false;
        } else {
            $read = importReadUpload($file);
            $parsed = isset($read['rows']) ? importParseRows($entity, $read['rows']) : $read;
            if (isset($parsed['error'])) {
                $message = $parsed['error'];
                $message_ok = false;
                if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    importLog(['action' => 'rejected', 'entity' => $entity, 'format' => $read['format'] ?? strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)), 'file_name' => $file['name'] ?? null, 'campus_id' => $forced ?: null, 'campus_label' => $campus_label, 'status' => 'rejected', 'notes' => mb_substr($parsed['error'], 0, 250)]);
                }
            } else {
                $ctx = importContext($entity, $forced, $scope_id, $dup_mode);
                $report = importProcess($ctx, $parsed['records'], false);
                $token = bin2hex(random_bytes(16));
                $payload = ['entity' => $entity, 'forced' => $forced, 'mode' => $dup_mode, 'file_name' => (string) $file['name'], 'format' => $read['format'], 'campus_label' => $campus_label, 'records' => $parsed['records'], 'report' => $report, 'ignored' => $parsed['ignored']];
                file_put_contents(dmTempPath($token), json_encode($payload, JSON_UNESCAPED_UNICODE), LOCK_EX);
                $_SESSION['import_tokens'][$token] = (int) $_SESSION['admin_id'];
                $preview = $payload + ['token' => $token];
            }
        }
    }

    // ---- 2. the person confirmed: save the good rows ----
    if ($action === 'confirm') {
        $token = (string) ($_POST['token'] ?? '');
        $pending = dmLoadPending($token);
        if (!$pending || !isset($entities[$pending['entity']])) {
            $message = 'That check has expired. Please upload the file again.';
            $message_ok = false;
        } else {
            $forced = $scoped ? $scope_id : (int) $pending['forced'];
            $ctx = importContext($pending['entity'], $forced, $scope_id, $pending['mode']);
            try {
                $r = importProcess($ctx, $pending['records'], true, $by);
                $status = $r['errors'] || $r['duplicates'] ? 'completed_with_issues' : 'completed';
                $histId = importLog(['action' => 'import', 'entity' => $pending['entity'], 'format' => $pending['format'], 'file_name' => $pending['file_name'], 'campus_id' => $forced ?: null, 'campus_label' => $pending['campus_label'], 'duplicate_mode' => $pending['mode'], 'total_rows' => $r['total'], 'imported' => $r['inserted'], 'updated' => $r['updated'], 'duplicates' => $r['duplicates'], 'errors' => $r['errors'], 'status' => $status, 'report_json' => $r['problems'] ? json_encode($r['problems'], JSON_UNESCAPED_UNICODE) : null]);
                dmDropPending($token);
                header('Location: data_management.php?done=' . $histId);
                exit;
            } catch (Throwable $t) {
                importLog(['action' => 'import', 'entity' => $pending['entity'], 'format' => $pending['format'], 'file_name' => $pending['file_name'], 'campus_id' => $forced ?: null, 'campus_label' => $pending['campus_label'], 'duplicate_mode' => $pending['mode'], 'total_rows' => count($pending['records']), 'status' => 'failed', 'notes' => 'Nothing was saved: the import was stopped unexpectedly.']);
                dmDropPending($token);
                $message = 'The import was stopped and nothing was saved. Please try again; if it keeps happening, contact the developer.';
                $message_ok = false;
            }
        }
    }

    if ($action === 'cancel') {
        dmDropPending((string) ($_POST['token'] ?? ''));
        $message = 'The import was cancelled. Nothing was saved.';
    }

    // ---- export ----
    if ($action === 'export') {
        $f = isset($formats[$_POST['format'] ?? '']) ? $_POST['format'] : 'csv';
        $campus_id = $scoped ? $scope_id : (int) ($_POST['campus_id'] ?? 0);
        $statuses = importStatusOptions($entity);
        $status_f = isset($statuses[$_POST['status'] ?? '']) ? $_POST['status'] : '';
        if ($campus_id && !isset($campus_rows[$campus_id])) {
            $message = 'Please choose a campus from the list.';
            $message_ok = false;
        } else {
            $rows = importExportRows($entity, $campus_id, $status_f, $scope_id);
            importLog(['action' => 'export', 'entity' => $entity, 'format' => $f, 'campus_id' => $campus_id ?: null, 'campus_label' => $campus_id ? $campus_rows[$campus_id] : 'All campuses', 'total_rows' => count($rows) - 1, 'status' => 'exported', 'notes' => $status_f !== '' ? 'Status: ' . $status_f : null]);
            dmSendRows($rows, $f, $entity . '-' . ($campus_id ? 'campus-' . $campus_id : 'all-campuses') . '-' . date('Y-m-d'));
        }
    }
}

// ---- the result screen after an import ----
$done = null;
if (isset($_GET['done'])) {
    $stmt = mysqli_prepare($conn, 'SELECT * FROM import_history WHERE id = ?' . adminScopeSql('campus_id'));
    $did = (int) $_GET['done'];
    mysqli_stmt_bind_param($stmt, 'i', $did);
    mysqli_stmt_execute($stmt);
    $done = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
}

// ---- history (a Campus Administrator sees only their own campus) ----
$hist = [];
$hres = mysqli_query($conn, 'SELECT id, action, entity, format, file_name, campus_label, admin_username, total_rows, imported, updated, duplicates, errors, status, notes, (report_json IS NOT NULL) AS has_report, created_at FROM import_history WHERE 1=1' . adminScopeSql('campus_id') . ' ORDER BY id DESC LIMIT 40');
while ($hres && ($r = mysqli_fetch_assoc($hres))) {
    $hist[] = $r;
}

// record counts, for the overview
$counts = [];
foreach (['students' => 'students', 'parents' => 'parents', 'teachers' => 'staff', 'staff' => 'staff'] as $e => $t) {
    $w = '1=1' . adminScopeSql('campus_id') . ($e === 'teachers' ? " AND staff_type = 'teaching'" : ($e === 'staff' ? " AND staff_type = 'non_teaching'" : ''));
    try {
        $rr = mysqli_query($conn, "SELECT COUNT(*) AS n FROM `$t` WHERE $w");
        $counts[$e] = $rr ? (int) mysqli_fetch_assoc($rr)['n'] : 0;
    } catch (mysqli_sql_exception $ex) {
        $counts[$e] = 0;
    }
}

$status_label = ['completed' => ['Completed', '#07823D'], 'completed_with_issues' => ['Completed, some rows skipped', '#9A5B00'], 'failed' => ['Failed, nothing saved', '#C5161D'], 'rejected' => ['File rejected', '#C5161D'], 'exported' => ['Exported', '#00679E']];
$action_label = ['import' => 'Import', 'export' => 'Export', 'rejected' => 'Import'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>Import / Export - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
    <style>
        .dm-form select, .dm-form input[type=file] { width: 100%; padding: 10px 12px; border: 1px solid #DCE6F0; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
        .dm-radios { display: flex; flex-wrap: wrap; gap: 14px 24px; padding-top: 6px; }
        .dm-radios label { display: flex; gap: 8px; align-items: flex-start; font-size: 14px; max-width: 360px; }
        .dm-radios label { font-weight: 500; }
        .dm-radios input { margin-top: 3px; flex: 0 0 auto; width: auto; }
        .dm-radios small { display: block; color: #64748B; font-size: 12.5px; font-weight: 400; }
        .dm-tpl { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 14px; }
        .dm-tpl > div { border: 1px solid #DCE6F0; border-radius: 10px; padding: 14px 16px; background: #fff; }
        .dm-tpl strong { display: block; margin-bottom: 8px; color: #001C3E; }
        .dm-tpl a { font-size: 13.5px; font-weight: 600; margin-right: 14px; color: #00679E; }
        .dm-note { font-size: 13px; color: #64748B; margin-top: 6px; }
        .dm-pill { display: inline-block; padding: 4px 11px; border-radius: 8px; color: #fff; font-size: 12px; font-weight: 600; white-space: nowrap; }
        .dm-problems td:nth-child(3) { max-width: 420px; }
        .ad-table.dm-hist { min-width: 980px; }
    </style>
</head>
<body style="background: var(--bg-light);">
<div class="admin-shell">
<?php $active_page = 'data_management.php'; include 'includes/sidebar.php'; ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="main-content" role="main">
    <div class="container ad-wrap" style="padding: 30px 20px;">

        <div class="ad-head">
            <div class="ad-head-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-expanded="false" aria-controls="adminSidebar"><i class="fas fa-bars"></i></button>
                <div><h1>Import / Export</h1><p><?php echo $scoped ? 'Add or download the records of your campus in bulk, from Excel or CSV files.' : 'Add or download student, parent, teacher and staff records in bulk, from Excel or CSV files.'; ?></p></div>
            </div>
        </div>

        <?php if ($message): ?><div class="ad-alert <?php echo $message_ok ? 'ok' : 'bad'; ?>" role="status"><i class="fas fa-<?php echo $message_ok ? 'circle-check' : 'triangle-exclamation'; ?>"></i> <?php echo htmlspecialchars($message); ?></div><?php endif; ?>

        <?php if ($done && $done['action'] === 'import'): $st = $status_label[$done['status']] ?? [$done['status'], '#64748B']; ?>
        <div class="ad-panel">
            <div class="ad-panel-head"><h2><i class="fas fa-circle-check"></i> Import finished: <?php echo htmlspecialchars($entities[$done['entity']]['label'] ?? $done['entity']); ?></h2><span class="dm-pill" style="background:<?php echo $st[1]; ?>"><?php echo htmlspecialchars($st[0]); ?></span></div>
            <div class="ad-panel-body">
                <div class="ad-stats">
                    <div class="ad-stat"><strong><?php echo (int) $done['total_rows']; ?></strong><span>Rows in the file</span></div>
                    <div class="ad-stat"><strong><?php echo (int) $done['imported']; ?></strong><span>New records added</span></div>
                    <div class="ad-stat"><strong><?php echo (int) $done['updated']; ?></strong><span>Records updated</span></div>
                    <div class="ad-stat"><strong><?php echo (int) $done['duplicates']; ?></strong><span>Duplicates skipped</span></div>
                    <div class="ad-stat"><strong><?php echo (int) $done['errors']; ?></strong><span>Rows with errors</span></div>
                </div>
                <?php if ($done['has_report'] ?? $done['report_json']): ?>
                <p class="dm-note" style="margin-top:14px;">The skipped rows and the reason for each are in the error report:
                    <a class="ad-btn ghost" href="data_management.php?report=<?php echo (int) $done['id']; ?>&amp;format=csv"><i class="fas fa-file-csv"></i> CSV</a>
                    <a class="ad-btn ghost" href="data_management.php?report=<?php echo (int) $done['id']; ?>&amp;format=xlsx"><i class="fas fa-file-excel"></i> Excel</a>
                    Fix those rows in the file and import it again; rows already imported will be treated as duplicates.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($preview): $rep = $preview['report']; $label = $entities[$preview['entity']]['label']; ?>
        <div class="ad-panel">
            <div class="ad-panel-head"><h2><i class="fas fa-clipboard-check"></i> Check result: <?php echo htmlspecialchars($label); ?> from <?php echo htmlspecialchars($preview['file_name']); ?></h2></div>
            <div class="ad-panel-body">
                <p class="dm-note" style="margin:0 0 14px;"><strong>Nothing has been saved yet.</strong> Campus: <?php echo htmlspecialchars($preview['campus_label']); ?>. Duplicates: <?php echo $preview['mode'] === 'update' ? 'update records with a matching number' : 'skip them'; ?>.</p>
                <div class="ad-stats">
                    <div class="ad-stat"><strong><?php echo (int) $rep['total']; ?></strong><span>Rows in the file</span></div>
                    <div class="ad-stat"><strong><?php echo (int) $rep['ready']; ?></strong><span>Ready to import<?php echo $rep['updated'] ? ' (' . (int) $rep['updated'] . ' updates)' : ''; ?></span></div>
                    <div class="ad-stat"><strong><?php echo (int) $rep['duplicates']; ?></strong><span>Duplicates</span></div>
                    <div class="ad-stat"><strong><?php echo (int) $rep['errors']; ?></strong><span>Rows with errors</span></div>
                </div>
                <?php if (!empty($preview['ignored'])): ?><p class="dm-note">Columns that are not used and were ignored: <?php echo htmlspecialchars(implode(', ', array_slice($preview['ignored'], 0, 12))); ?>.</p><?php endif; ?>

                <?php if ($rep['problems']): ?>
                <h3 style="margin:22px 0 8px;font-size:16px;">Rows that will be skipped</h3>
                <div class="ad-table-wrap" tabindex="0"><table class="ad-table dm-problems">
                    <thead><tr><th>Row</th><th>Result</th><th>Reason</th><th>Name</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($rep['problems'], 0, 100) as $p): ?>
                        <tr><td><?php echo (int) $p['line']; ?></td><td><span class="dm-pill" style="background:<?php echo $p['status'] === 'error' ? '#C5161D' : '#9A5B00'; ?>"><?php echo $p['status'] === 'error' ? 'Error' : 'Duplicate'; ?></span></td><td><?php echo htmlspecialchars($p['message']); ?></td><td><?php echo htmlspecialchars((string) ($p['raw']['name'] ?? $p['raw']['student_name'] ?? reset($p['raw']) ?? '')); ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php if (count($rep['problems']) > 100): ?><p class="dm-note">Showing the first 100. Download the list to see all.</p><?php endif; ?>
                <p style="margin-top:12px;">
                    <a class="ad-btn ghost" href="data_management.php?preview_report=<?php echo htmlspecialchars($preview['token']); ?>&amp;format=csv"><i class="fas fa-file-csv"></i> Download this list (CSV)</a>
                    <a class="ad-btn ghost" href="data_management.php?preview_report=<?php echo htmlspecialchars($preview['token']); ?>&amp;format=xlsx"><i class="fas fa-file-excel"></i> Excel</a>
                </p>
                <?php endif; ?>

                <form method="POST" class="ad-form-actions" style="padding:18px 0 0;">
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($preview['token']); ?>">
                    <?php if ($rep['ready'] > 0): ?>
                    <button type="submit" name="action" value="confirm" class="ad-btn primary"><i class="fas fa-file-import"></i> Import <?php echo (int) $rep['ready']; ?> row<?php echo $rep['ready'] === 1 ? '' : 's'; ?></button>
                    <?php else: ?>
                    <span class="dm-note" style="margin:0;">There is nothing to import. Fix the rows above and upload the file again.</span>
                    <?php endif; ?>
                    <button type="submit" name="action" value="cancel" class="ad-btn ghost">Cancel</button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <div class="ad-stats" aria-label="Records in the system">
            <?php foreach ($entities as $key => $spec): ?>
            <div class="ad-stat"><strong><?php echo (int) ($counts[$key] ?? 0); ?></strong><span><?php echo htmlspecialchars($spec['label']); ?><?php echo $scoped ? ' in your campus' : ''; ?></span></div>
            <?php endforeach; ?>
        </div>

        <div class="ad-panel">
            <div class="ad-panel-head"><h2><i class="fas fa-file-import"></i> Import records</h2></div>
            <div class="ad-panel-body dm-form">
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="analyze">
                    <div class="ad-grid c3">
                        <div class="ad-field"><label for="i_entity">What are you importing? *</label>
                            <select id="i_entity" name="entity"><?php foreach ($entities as $k => $spec): ?><option value="<?php echo $k; ?>" <?php echo $entity === $k ? 'selected' : ''; ?>><?php echo htmlspecialchars($spec['label']); ?></option><?php endforeach; ?></select></div>
                        <div class="ad-field"><label for="i_campus">Campus *</label>
                            <?php if ($scoped): ?><input type="text" id="i_campus" value="<?php echo htmlspecialchars(reset($campus_rows) ?: ''); ?>" disabled><small>Records are always added to your own campus.</small>
                            <?php else: ?><select id="i_campus" name="campus_id"><option value="0">Use the campus column in my file</option><?php foreach ($campus_rows as $cid => $cname): ?><option value="<?php echo (int) $cid; ?>">All rows go to: <?php echo htmlspecialchars($cname); ?></option><?php endforeach; ?></select><small>Choose one campus for a campus-wise import.</small><?php endif; ?></div>
                        <div class="ad-field"><label for="i_file">File (.xlsx or .csv, up to <?php echo IMPORT_MAX_BYTES / 1048576; ?> MB, <?php echo IMPORT_MAX_ROWS; ?> rows) *</label>
                            <input type="file" id="i_file" name="import_file" accept=".xlsx,.csv" required></div>
                    </div>
                    <div class="ad-field" style="margin-top:14px;">
                        <span style="font-weight:600;font-size:14px;">If a record already exists</span>
                        <div class="dm-radios">
                            <label><input type="radio" name="dup_mode" value="skip" checked><span>Skip it <small>Recommended. Existing records are never changed.</small></span></label>
                            <label><input type="radio" name="dup_mode" value="update"><span>Update it <small>Only when the admission number, employee number or CNIC matches. Other possible duplicates are still skipped.</small></span></label>
                        </div>
                    </div>
                    <div class="ad-form-actions" style="padding:18px 0 0;"><button type="submit" class="ad-btn primary"><i class="fas fa-magnifying-glass-chart"></i> Check file</button><span class="dm-note" style="margin:0;">The file is only checked. You confirm on the next screen before anything is saved.</span></div>
                </form>

                <h3 style="margin:28px 0 10px;font-size:16px;">Blank templates</h3>
                <div class="dm-tpl">
                    <?php foreach ($entities as $k => $spec): ?>
                    <div><strong><i class="fas <?php echo $spec['icon']; ?>"></i> <?php echo htmlspecialchars($spec['label']); ?></strong>
                        <a href="data_management.php?template=<?php echo $k; ?>&amp;format=xlsx"><i class="fas fa-file-excel"></i> Excel</a>
                        <a href="data_management.php?template=<?php echo $k; ?>&amp;format=csv"><i class="fas fa-file-csv"></i> CSV</a></div>
                    <?php endforeach; ?>
                </div>
                <p class="dm-note">Each template has the exact column headings and one example row (delete it before importing). The Excel version has an <em>Instructions</em> sheet describing every column. Dates can be written 2026-04-01 or 01/04/2026; phone numbers may lose their leading 0 in Excel, that is fine.</p>
            </div>
        </div>

        <div class="ad-panel">
            <div class="ad-panel-head"><h2><i class="fas fa-file-export"></i> Export records</h2></div>
            <div class="ad-panel-body dm-form">
                <form method="POST">
                    <input type="hidden" name="action" value="export">
                    <div class="ad-grid c3">
                        <div class="ad-field"><label for="e_entity">Records</label>
                            <select id="e_entity" name="entity"><?php foreach ($entities as $k => $spec): ?><option value="<?php echo $k; ?>"><?php echo htmlspecialchars($spec['label']); ?></option><?php endforeach; ?></select></div>
                        <div class="ad-field"><label for="e_campus">Campus</label>
                            <?php if ($scoped): ?><input type="text" id="e_campus" value="<?php echo htmlspecialchars(reset($campus_rows) ?: ''); ?>" disabled>
                            <?php else: ?><select id="e_campus" name="campus_id"><option value="0">All campuses</option><?php foreach ($campus_rows as $cid => $cname): ?><option value="<?php echo (int) $cid; ?>"><?php echo htmlspecialchars($cname); ?></option><?php endforeach; ?></select><?php endif; ?></div>
                        <div class="ad-field"><label for="e_status">Status</label>
                            <select id="e_status" name="status"><option value="">Every status</option><?php foreach (array_unique(array_merge(array_keys(studentStatuses()), array_keys(staffStatuses()), ['inactive'])) as $s): ?><option value="<?php echo $s; ?>"><?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $s))); ?></option><?php endforeach; ?></select></div>
                        <div class="ad-field"><label for="e_format">File type</label>
                            <select id="e_format" name="format"><?php foreach ($formats as $k => $lab): ?><option value="<?php echo $k; ?>"><?php echo $lab; ?></option><?php endforeach; ?></select></div>
                    </div>
                    <div class="ad-form-actions" style="padding:18px 0 0;"><button type="submit" class="ad-btn primary"><i class="fas fa-download"></i> Download</button><span class="dm-note" style="margin:0;">These files contain personal details. Keep them safe; every export is written to the history below. The columns match the import templates.</span></div>
                </form>
            </div>
        </div>

        <div class="ad-panel">
            <div class="ad-panel-head"><h2><i class="fas fa-clock-rotate-left"></i> History</h2><span class="dm-note" style="margin:0;"><?php echo $scoped ? 'Your campus only.' : 'Every campus.'; ?> Last <?php echo count($hist); ?> entries.</span></div>
            <div class="ad-panel-body" style="padding:0;">
                <?php if (!$hist): ?>
                    <p class="dm-note" style="padding:24px;">No imports or exports yet.</p>
                <?php else: ?>
                <div class="ad-table-wrap" tabindex="0"><table class="ad-table dm-hist">
                    <thead><tr><th>When</th><th>Action</th><th>Records</th><th>File</th><th>Campus</th><th>By</th><th>Rows</th><th>Added</th><th>Updated</th><th>Duplicates</th><th>Errors</th><th>Result</th><th>Report</th></tr></thead>
                    <tbody>
                    <?php foreach ($hist as $h): $st = $status_label[$h['status']] ?? [$h['status'], '#64748B']; ?>
                        <tr>
                            <td><?php echo htmlspecialchars(date('d M Y, H:i', strtotime($h['created_at']))); ?></td>
                            <td><?php echo htmlspecialchars($action_label[$h['action']] ?? $h['action']); ?></td>
                            <td><?php echo htmlspecialchars($entities[$h['entity']]['label'] ?? $h['entity']); ?></td>
                            <td><?php echo htmlspecialchars((string) $h['file_name']); ?> <small style="color:#64748B"><?php echo htmlspecialchars(strtoupper((string) $h['format'])); ?></small></td>
                            <td><?php echo htmlspecialchars((string) $h['campus_label']); ?></td>
                            <td><?php echo htmlspecialchars((string) $h['admin_username']); ?></td>
                            <td><?php echo (int) $h['total_rows']; ?></td>
                            <td><?php echo $h['action'] === 'export' ? '-' : (int) $h['imported']; ?></td>
                            <td><?php echo $h['action'] === 'export' ? '-' : (int) $h['updated']; ?></td>
                            <td><?php echo $h['action'] === 'export' ? '-' : (int) $h['duplicates']; ?></td>
                            <td><?php echo $h['action'] === 'export' ? '-' : (int) $h['errors']; ?></td>
                            <td><span class="dm-pill" style="background:<?php echo $st[1]; ?>"><?php echo htmlspecialchars($st[0]); ?></span><?php if (!empty($h['notes'])): ?><br><small style="color:#64748B"><?php echo htmlspecialchars($h['notes']); ?></small><?php endif; ?></td>
                            <td><?php if ($h['has_report']): ?><a href="data_management.php?report=<?php echo (int) $h['id']; ?>&amp;format=csv">CSV</a> &middot; <a href="data_management.php?report=<?php echo (int) $h['id']; ?>&amp;format=xlsx">Excel</a><?php else: ?>-<?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
            </div>
        </div>

    </div>
</div>
</div>
<script src="assets/admin.js?v=<?php echo assetVersion('AdminCP/assets/admin.js'); ?>"></script>
</body>
</html>
