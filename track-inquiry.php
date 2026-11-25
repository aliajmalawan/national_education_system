<?php
require_once 'includes/config.php';
$page_title = 'Track Your Inquiry';
$meta_description = 'Check the progress of your admission inquiry with the reference number and phone number you gave us.';
$noindex = true;   // a private lookup page: not for search results

ensureAdmissionSchema();
$error_message = '';
$inquiry = null;
$timeline = [];
$ref_input = '';

const TRACK_MAX_FAILS = 6;           // wrong lookups allowed ...
const TRACK_WINDOW = 900;            // ... within this many seconds (15 minutes)

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ref_input = strtoupper(trim((string) ($_POST['reference_no'] ?? '')));
    $phone_input = trim((string) ($_POST['phone'] ?? ''));
    $fails = array_filter($_SESSION['track_fails'] ?? [], fn($t) => $t > time() - TRACK_WINDOW);

    $error_message = formGuardError();
    if ($error_message === '' && count($fails) >= TRACK_MAX_FAILS) {
        $error_message = 'Too many unsuccessful attempts. Please wait a few minutes and try again, or call the admissions office.';
    }
    if ($error_message === '' && ($ref_input === '' || $phone_input === '')) {
        $error_message = 'Please enter both your reference number and the phone number you used.';
    }
    if ($error_message === '') {
        $inquiry = admissionLookupPublic($ref_input, $phone_input);
        if (!$inquiry) {
            $fails[] = time();
            $error_message = 'We could not find an inquiry with that reference number and phone number. Please check both and try again.';
        } else {
            $fails = [];
            $stmt = mysqli_prepare($conn, 'SELECT new_status, created_at FROM admission_status_log WHERE admission_id = ? ORDER BY id ASC');
            $inq_id = (int) $inquiry['id'];
            mysqli_stmt_bind_param($stmt, 'i', $inq_id);
            mysqli_stmt_execute($stmt);
            foreach (dbFetchAll($stmt) as $row) {
                $timeline[] = $row;
            }
        }
    }
    $_SESSION['track_fails'] = array_values($fails);
}
$statuses = admissionStatuses();
?>
<?php include 'includes/header.php'; ?>

<?php renderPageHero('images/site/banner-admission.jpg', 'Admissions', 'Track Your Inquiry', 'Check the progress of your admission inquiry', 'Track Inquiry'); ?>

<section class="bg-light">
    <div class="container" style="max-width: 820px;">
        <?php if ($error_message): ?>
            <div class="alert alert-error" role="alert"><i class="fas fa-exclamation-triangle"></i> <span><?php echo $error_message; ?></span></div>
        <?php endif; ?>

        <?php if (!$inquiry): ?>
        <div class="card" style="padding: 36px;">
            <div class="text-center mb-30">
                <span class="eyebrow">Inquiry status</span>
                <h2 style="color: var(--ink);">Find your inquiry</h2>
                <p class="inquiry-track-hint">Enter the reference number from your inquiry slip (for example NES-2026-00017) and the phone number you gave us.</p>
            </div>
            <form method="POST" id="trackForm" onsubmit="return validateForm('trackForm')">
                <?php echo formGuardFields(); ?>
                <div class="grid-2" style="gap: 20px; align-items: start;">
                    <div class="form-group">
                        <label for="reference_no">Reference Number *</label>
                        <input type="text" id="reference_no" name="reference_no" required maxlength="24" autocomplete="off" placeholder="NES-2026-00017" value="<?php echo htmlspecialchars($ref_input); ?>">
                    </div>
                    <div class="form-group">
                        <label for="phone">Phone Number *</label>
                        <input type="tel" id="phone" name="phone" required maxlength="20" autocomplete="tel" placeholder="03001234567">
                    </div>
                </div>
                <button type="submit" class="btn btn-primary" style="width: 100%;"><i class="fas fa-magnifying-glass"></i> Check Status</button>
            </form>
            <p class="inquiry-track-hint" style="margin-top: 18px; text-align: center;">Haven't applied yet? <a href="admission">Send an admission inquiry</a>.</p>
        </div>
        <?php else:
            $current = $statuses[$inquiry['status']] ?? [ucfirst($inquiry['status']), '#64748B', ''];
        ?>
        <article class="inquiry-slip card" id="inquirySlip">
            <header class="inquiry-slip-head">
                <img src="<?php echo htmlspecialchars(logoUrl(getLogoSmallPath())); ?>" alt="" width="64" height="64">
                <div><strong><?php echo htmlspecialchars(getSiteName()); ?></strong><span>Admission Inquiry Status</span></div>
            </header>
            <div class="inquiry-ref">
                <span>Reference number</span>
                <strong><?php echo htmlspecialchars($inquiry['reference_no']); ?></strong>
            </div>
            <div class="inquiry-status-box" style="border-left-color: <?php echo htmlspecialchars($current[1]); ?>;">
                <?php echo admissionStatusPill($inquiry['status']); ?>
                <p><?php echo htmlspecialchars($current[2]); ?></p>
                <?php if (trim((string) $inquiry['public_note']) !== ''): ?>
                    <p class="inquiry-note"><strong>Message from the admissions team:</strong><br><?php echo nl2br(htmlspecialchars($inquiry['public_note'])); ?></p>
                <?php endif; ?>
            </div>
            <dl class="inquiry-details">
                <div><dt>Student</dt><dd><?php echo htmlspecialchars($inquiry['student_name']); ?></dd></div>
                <?php if (!empty($inquiry['campus_name'])): ?><div><dt>Campus</dt><dd><?php echo htmlspecialchars($inquiry['campus_name']); ?></dd></div><?php endif; ?>
                <?php if (!empty($inquiry['class_applying'])): ?><div><dt>Class applying for</dt><dd><?php echo htmlspecialchars($inquiry['class_applying']); ?></dd></div><?php endif; ?>
                <div><dt>Submitted</dt><dd><?php echo htmlspecialchars(date('d M Y, h:i A', strtotime($inquiry['created_at']))); ?></dd></div>
            </dl>
            <?php if (!empty($timeline)): ?>
            <h3 class="inquiry-h3">Progress</h3>
            <ol class="inquiry-timeline">
                <?php foreach ($timeline as $step): ?>
                <li><span class="dot" style="background: <?php echo htmlspecialchars($statuses[$step['new_status']][1] ?? '#64748B'); ?>;"></span>
                    <strong><?php echo htmlspecialchars(admissionStatusLabel($step['new_status'])); ?></strong>
                    <time><?php echo htmlspecialchars(date('d M Y, h:i A', strtotime($step['created_at']))); ?></time></li>
                <?php endforeach; ?>
            </ol>
            <?php endif; ?>
            <div class="inquiry-slip-actions no-print">
                <button type="button" class="btn btn-primary" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
                <a class="btn btn-outline-dark" href="track-inquiry">Check another inquiry</a>
                <a class="btn btn-outline-dark" href="contact">Contact admissions</a>
            </div>
        </article>
        <?php endif; ?>
    </div>
</section>

<?php include 'includes/footer.php'; ?>
