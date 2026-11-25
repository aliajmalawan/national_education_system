<?php
require_once 'includes/config.php';
require_once 'includes/image_helper.php';
$page_title = content('seo_admission_title');
$meta_description = content('seo_admission_description');

ensureAdmissionSchema();
$campuses = getActiveCampuses();
$classes = admissionClasses();
$today = date('Y-m-d');

$success_message = formFlash();   // set after a successful submission, see formDone()
$error_message = '';
$receipt = null;                   // the printable slip shown right after a successful submission
if (!empty($_GET['sent']) && !empty($_SESSION['inquiry_receipt'])) {
    $receipt = $_SESSION['inquiry_receipt'];
    unset($_SESSION['inquiry_receipt']);
}

// Campus preselected by a link such as admission?campus=main-campus (from a campus profile)
$preselect_campus = 0;
if (!empty($_GET['campus'])) {
    $linked = getCampusByKey(trim((string) $_GET['campus']));
    $preselect_campus = $linked ? (int) $linked['id'] : 0;
} elseif (count($campuses) === 1) {
    $preselect_campus = (int) $campuses[0]['id'];
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $name_pattern = '/^[\p{L}\p{M}][\p{L}\p{M}\s.\'\x{2019}-]{1,99}$/u';
    $posted_student = trim((string) ($_POST['student_name'] ?? ''));
    $posted_father = trim((string) ($_POST['father_name'] ?? ''));
    $posted_dob = trim((string) ($_POST['dob'] ?? ''));
    $posted_gender = trim((string) ($_POST['gender'] ?? ''));
    $posted_class = trim((string) ($_POST['class_applying'] ?? ''));
    $posted_campus = (int) ($_POST['campus_id'] ?? 0);
    $posted_course = trim((string) ($_POST['course_id'] ?? ''));

    $error_message = formGuardError() ?: formValidate([
        'student_name' => ['Student name', 'required'],
        'father_name' => ['Father / guardian name', 'required'],
        'dob' => ['Date of birth', 'required'],
        'gender' => ['Gender', 'required'],
        'phone' => ['contact number', 'required', 'phone'],
        'email' => ['Email', 'email'],
        'class_applying' => ['Class applying for', 'required'],
        'address' => ['Residential address', 'required'],
        'cnic_bform' => ['CNIC / B-Form number', 'cnic'],
    ]);

    if ($error_message === '' && (!preg_match($name_pattern, $posted_student) || !preg_match($name_pattern, $posted_father))) {
        $error_message = 'Please enter the names using letters only (no numbers or links).';
    }
    if ($error_message === '') {
        $dob_time = DateTime::createFromFormat('Y-m-d', $posted_dob);
        $dob_ok = $dob_time && $dob_time->format('Y-m-d') === $posted_dob;
        $age = $dob_ok ? (int) $dob_time->diff(new DateTime($today))->y : -1;
        if (!$dob_ok || $dob_time > new DateTime($today) || $age < 2 || $age > 25) {
            $error_message = 'Please enter a valid date of birth (the student should be between 2 and 25 years old).';
        }
    }
    if ($error_message === '' && !in_array($posted_gender, ['Male', 'Female'], true)) {
        $error_message = 'Please choose the gender.';
    }
    if ($error_message === '' && !in_array($posted_class, $classes, true)) {
        $error_message = 'Please choose the class from the list.';
    }
    $campus_row = null;
    if ($error_message === '' && !empty($campuses)) {
        foreach ($campuses as $candidate) {
            if ((int) $candidate['id'] === $posted_campus) {
                $campus_row = $candidate;
            }
        }
        if (!$campus_row) {
            $error_message = 'Please choose a campus.';
        }
    }
    if ($error_message === '' && $posted_course !== '') {
        // optional program of interest: must be one of the active courses
        $course_check = mysqli_prepare($conn, "SELECT COUNT(*) FROM courses WHERE id = ? AND status = 'active'");
        $course_int = (int) $posted_course;
        mysqli_stmt_bind_param($course_check, 'i', $course_int);
        mysqli_stmt_execute($course_check);
        mysqli_stmt_bind_result($course_check, $course_exists);
        mysqli_stmt_fetch($course_check);
        mysqli_stmt_close($course_check);
        if (!$course_exists) {
            $error_message = 'Please choose a program from the list.';
        }
    }
    if ($error_message === '' && admissionLooksLikeSpam([$_POST['message'] ?? '', $_POST['address'] ?? '', $_POST['previous_school'] ?? ''])) {
        $error_message = 'Your inquiry could not be sent because it contains several web links. Please remove the links and try again.';
    }
    if ($error_message === '' && admissionRecentFromVisitor(3600) >= 8) {
        $error_message = 'Too many inquiries have been sent from this connection recently. Please wait a while, or call us to apply.';
    }
    if ($error_message === '' && ($existing = admissionFindDuplicate($posted_student, (string) $_POST['phone']))) {
        $error_message = 'We already have an inquiry for this student from this phone number (reference ' . htmlspecialchars($existing['reference_no']) . '). Please <a href="track-inquiry">check its progress</a> instead of sending it again.';
    }
}
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $error_message === '') {
    // Supporting document: PDF or photo/scan, checked by content, images compressed, random file name
    $document_path = '';
    $saved_doc = savePublicDocument($_FILES['documents'] ?? null, 'uploads/documents/', 'doc_' . time() . '_' . substr(uniqid(), -6));
    if (!empty($saved_doc['error'])) {
        $error_message = $saved_doc['error'];
    } elseif (!empty($saved_doc['name'])) {
        $document_path = 'uploads/documents/' . $saved_doc['name'];
    }
}
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $error_message === '') {
    $f = function ($key, $max = 255) { return mb_substr(trim((string) ($_POST[$key] ?? '')), 0, $max); };
    $row = [
        'student_name' => mb_substr($posted_student, 0, 100), 'father_name' => mb_substr($posted_father, 0, 100),
        'dob' => $posted_dob, 'gender' => $posted_gender, 'phone' => $f('phone', 20), 'email' => $f('email', 100),
        'campus_id' => $campus_row ? (int) $campus_row['id'] : null, 'class_applying' => $posted_class,
        'previous_school' => $f('previous_school', 200), 'cnic_bform' => $f('cnic_bform', 20),
        'address' => $f('address', 1000), 'course_id' => $posted_course, 'message' => $f('message', 2000),
        'documents' => $document_path, 'ip_hash' => admissionIpHash(),
    ];
    $stmt = mysqli_prepare($conn, "INSERT INTO admissions (student_name, father_name, dob, gender, phone, email, campus_id, class_applying, previous_school, cnic_bform, address, course_id, message, documents, ip_hash, previous_education, status, status_updated_at, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', 'pending', NOW(), NOW())");
    mysqli_stmt_bind_param($stmt, 'ssssssissssssss', $row['student_name'], $row['father_name'], $row['dob'], $row['gender'], $row['phone'], $row['email'], $row['campus_id'], $row['class_applying'], $row['previous_school'], $row['cnic_bform'], $row['address'], $row['course_id'], $row['message'], $row['documents'], $row['ip_hash']);

    if (mysqli_stmt_execute($stmt)) {
        $new_id = (int) mysqli_insert_id($conn);
        $row['id'] = $new_id;
        $row['reference_no'] = admissionReferenceFor($new_id);
        $ref_stmt = mysqli_prepare($conn, 'UPDATE admissions SET reference_no = ? WHERE id = ?');
        mysqli_stmt_bind_param($ref_stmt, 'si', $row['reference_no'], $new_id);
        mysqli_stmt_execute($ref_stmt);
        $log = mysqli_prepare($conn, "INSERT INTO admission_status_log (admission_id, old_status, new_status, note, changed_by) VALUES (?, NULL, 'pending', 'Inquiry submitted online', 'Website')");
        mysqli_stmt_bind_param($log, 'i', $new_id);
        mysqli_stmt_execute($log);

        $sent = sendInquiryEmails($row, $campus_row);
        $_SESSION['inquiry_receipt'] = [
            'reference_no' => $row['reference_no'], 'student_name' => $row['student_name'], 'father_name' => $row['father_name'],
            'dob' => $row['dob'], 'gender' => $row['gender'], 'phone' => $row['phone'], 'email' => $row['email'],
            'campus' => $campus_row['name'] ?? '', 'class_applying' => $row['class_applying'], 'previous_school' => $row['previous_school'],
            'submitted' => date('d M Y, h:i A'), 'family_emailed' => $sent['family'],
        ];
        $form_sent = true;
        formDone('Thank you! Your admission inquiry has been submitted. Your reference number is ' . $row['reference_no'] . '.' . ($sent['family'] ? ' A confirmation has been emailed to you.' : ''), 'form-status');
    } else {
        $error_message = 'Your inquiry could not be saved. Please try again, or call us to apply.';
    }
}
?>
<?php include 'includes/header.php'; ?>

<!-- Page Header -->
<?php renderPageBanner('admission'); ?>

<!-- Admission Form -->
<section class="bg-light">
    <div class="container">
        <?php if ($success_message): ?>
            <div class="alert alert-success" id="form-status" role="status" style="max-width: 800px; margin-left: auto; margin-right: auto;">
                <i class="fas fa-check-circle"></i>
                <span><?php echo htmlspecialchars($success_message); ?></span>
            </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
            <div class="alert alert-error" role="alert" style="max-width: 800px; margin-left: auto; margin-right: auto;">
                <i class="fas fa-exclamation-triangle"></i>
                <span><?php echo $error_message; ?></span>
            </div>
        <?php endif; ?>

        <?php if ($receipt): ?>
        <!-- Printable inquiry slip, shown once right after submitting -->
        <div style="max-width: 800px; margin: 0 auto;">
            <article class="inquiry-slip card" id="inquirySlip">
                <header class="inquiry-slip-head">
                    <img src="<?php echo htmlspecialchars(logoUrl(getLogoSmallPath())); ?>" alt="" width="64" height="64">
                    <div><strong><?php echo htmlspecialchars(getSiteName()); ?></strong><span>Admission Inquiry Slip</span></div>
                </header>
                <div class="inquiry-ref">
                    <span>Reference number</span>
                    <strong><?php echo htmlspecialchars($receipt['reference_no']); ?></strong>
                    <small>Please keep this number. You need it, with your phone number, to check the progress.</small>
                </div>
                <dl class="inquiry-details">
                    <div><dt>Student</dt><dd><?php echo htmlspecialchars($receipt['student_name']); ?></dd></div>
                    <div><dt>Father / guardian</dt><dd><?php echo htmlspecialchars($receipt['father_name']); ?></dd></div>
                    <div><dt>Date of birth</dt><dd><?php echo htmlspecialchars(date('d M Y', strtotime($receipt['dob']))); ?></dd></div>
                    <div><dt>Gender</dt><dd><?php echo htmlspecialchars($receipt['gender']); ?></dd></div>
                    <?php if ($receipt['campus'] !== ''): ?><div><dt>Campus</dt><dd><?php echo htmlspecialchars($receipt['campus']); ?></dd></div><?php endif; ?>
                    <div><dt>Class applying for</dt><dd><?php echo htmlspecialchars($receipt['class_applying']); ?></dd></div>
                    <div><dt>Contact number</dt><dd><?php echo htmlspecialchars($receipt['phone']); ?></dd></div>
                    <?php if ($receipt['previous_school'] !== ''): ?><div><dt>Previous school</dt><dd><?php echo htmlspecialchars($receipt['previous_school']); ?></dd></div><?php endif; ?>
                    <div><dt>Submitted</dt><dd><?php echo htmlspecialchars($receipt['submitted']); ?></dd></div>
                    <div><dt>Status</dt><dd>New: our admissions team will contact you within 2&ndash;3 working days.</dd></div>
                </dl>
                <div class="inquiry-slip-actions no-print">
                    <button type="button" class="btn btn-primary" onclick="window.print()"><i class="fas fa-print"></i> Print this slip</button>
                    <a class="btn btn-outline-dark" href="track-inquiry"><i class="fas fa-magnifying-glass"></i> Track this inquiry</a>
                    <a class="btn btn-outline-dark" href="admission">Send another inquiry</a>
                </div>
            </article>
        </div>
        <?php else: ?>
        <div style="max-width: 800px; margin: 0 auto;">
            <div class="card" style="padding: 40px;">
                <div class="text-center mb-30">
                    <span class="eyebrow"><?php echo htmlspecialchars(content('adm_form_eyebrow')); ?></span>
                    <h2 style="color: var(--ink);"><?php echo htmlspecialchars(content('adm_form_heading')); ?></h2>
                    <p class="inquiry-track-hint">Already sent an inquiry? <a href="track-inquiry">Track its progress</a> with your reference number.</p>
                </div>

                <form method="POST" enctype="multipart/form-data" id="admissionForm" data-guard onsubmit="return validateForm('admissionForm')">
                    <?php echo formGuardFields(); ?>
                    <div class="grid-2" style="gap: 20px; align-items: start;">
                        <div class="form-group">
                            <label for="student_name">Student Name *</label>
                            <input type="text" id="student_name" name="student_name" required maxlength="100" autocomplete="off" placeholder="Enter student's full name" value="<?php echo old('student_name'); ?>">
                        </div>
                        <div class="form-group">
                            <label for="father_name">Father/Guardian Name *</label>
                            <input type="text" id="father_name" name="father_name" required maxlength="100" autocomplete="name" placeholder="Enter father or guardian name" value="<?php echo old('father_name'); ?>">
                        </div>
                    </div>

                    <div class="grid-2" style="gap: 20px; align-items: start;">
                        <div class="form-group">
                            <label for="dob">Date of Birth *</label>
                            <input type="date" id="dob" name="dob" required min="<?php echo date('Y-m-d', strtotime('-25 years')); ?>" max="<?php echo date('Y-m-d', strtotime('-2 years')); ?>" value="<?php echo old('dob'); ?>">
                        </div>
                        <div class="form-group">
                            <span class="form-label" id="gender_label">Gender *</span>
                            <div class="inquiry-radios" role="radiogroup" aria-labelledby="gender_label">
                                <?php foreach (['Male', 'Female'] as $g): ?>
                                <label class="inquiry-radio"><input type="radio" name="gender" value="<?php echo $g; ?>" required <?php echo old('gender') === $g ? 'checked' : ''; ?>> <span><?php echo $g; ?></span></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="grid-2" style="gap: 20px; align-items: start;">
                        <div class="form-group">
                            <label for="phone">Contact Number *</label>
                            <input type="tel" id="phone" name="phone" required maxlength="20" autocomplete="tel" placeholder="03001234567" value="<?php echo old('phone'); ?>">
                        </div>
                        <div class="form-group">
                            <label for="email">Email Address</label>
                            <input type="email" id="email" name="email" maxlength="100" autocomplete="email" placeholder="your.email@example.com" value="<?php echo old('email'); ?>">
                        </div>
                    </div>

                    <div class="grid-2" style="gap: 20px; align-items: start;">
                        <?php if (!empty($campuses)): ?>
                        <div class="form-group">
                            <label for="campus_id">Campus *</label>
                            <select id="campus_id" name="campus_id" required>
                                <option value="">-- Choose a campus --</option>
                                <?php $chosen_campus = old('campus_id') !== '' ? (int) old('campus_id') : $preselect_campus; ?>
                                <?php foreach ($campuses as $c): ?>
                                <option value="<?php echo (int) $c['id']; ?>" <?php echo $chosen_campus === (int) $c['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($c['name'] . (!empty($c['city']) ? ' (' . $c['city'] . ')' : '')); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                        <div class="form-group">
                            <label for="class_applying">Class Applying For *</label>
                            <select id="class_applying" name="class_applying" required>
                                <option value="">-- Choose a class --</option>
                                <?php foreach ($classes as $cl): ?>
                                <option value="<?php echo htmlspecialchars($cl); ?>" <?php echo old('class_applying') === htmlspecialchars($cl, ENT_QUOTES) ? 'selected' : ''; ?>><?php echo htmlspecialchars($cl); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="previous_school">Previous School</label>
                        <input type="text" id="previous_school" name="previous_school" maxlength="200" placeholder="Name of the last school attended (leave empty if this is the first school)" value="<?php echo old('previous_school'); ?>">
                    </div>

                    <div class="form-group">
                        <label for="address">Residential Address *</label>
                        <textarea id="address" name="address" required maxlength="1000" placeholder="Enter complete address"><?php echo old('address'); ?></textarea>
                    </div>

                    <div class="grid-2" style="gap: 20px; align-items: start;">
                        <div class="form-group">
                            <label for="cnic_bform">CNIC / B-Form Number (optional)</label>
                            <input type="text" id="cnic_bform" name="cnic_bform" maxlength="20" placeholder="e.g., 12345-1234567-1" value="<?php echo old('cnic_bform'); ?>">
                        </div>
                        <div class="form-group">
                            <label for="course_id">Program of interest (optional)</label>
                            <select id="course_id" name="course_id">
                                <option value="">-- Not sure / not applicable --</option>
                                <?php
                                $courses_result = mysqli_query($conn, "SELECT DISTINCT id, name FROM courses WHERE status = 'active' ORDER BY display_order ASC, id ASC");
                                $chosen_course = old('course_id') !== '' ? old('course_id') : ($_GET['course'] ?? '');
                                if ($courses_result) {
                                    while ($course = mysqli_fetch_assoc($courses_result)) {
                                        echo '<option value="' . (int) $course['id'] . '" ' . ($chosen_course !== '' && (int) $chosen_course === (int) $course['id'] ? 'selected' : '') . '>' . htmlspecialchars($course['name']) . '</option>';
                                    }
                                }
                                ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="documents">Upload Documents (Optional)</label>
                        <input type="file" id="documents" name="documents" accept=".pdf,.jpg,.jpeg,.png" style="padding: 10px;">
                        <small style="color: var(--text-light); display: block; margin-top: 5px;">Supported formats: PDF, JPG, PNG (Max 5MB)</small>
                    </div>

                    <div class="form-group">
                        <label for="message">Additional Information</label>
                        <textarea id="message" name="message" maxlength="2000" placeholder="Any additional information you'd like to share..."><?php echo old('message'); ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary" style="width: 100%; font-size: var(--step-1); padding: 15px;">
                        <i class="fas fa-paper-plane"></i> Submit Inquiry
                    </button>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>
</section>

<!-- Admission Process -->
<section>
    <div class="container">
        <div class="section-header reveal">
            <span class="eyebrow"><?php echo htmlspecialchars(content('adm_process_eyebrow')); ?></span>
            <h2><?php echo htmlspecialchars(content('adm_process_heading')); ?></h2>
            <p><?php echo htmlspecialchars(content('adm_process_subtitle')); ?></p>
        </div>

        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr)); gap: 30px;">
            <?php foreach (getFeatureCards('admission_process') as $step): ?>
            <div class="card reveal" style="text-align: center;">
                <div style="width: 64px; height: 64px; background: linear-gradient(135deg, var(--primary-color), var(--primary-dark)); color: white; border-radius: var(--radius-md); display: flex; align-items: center; justify-content: center; font-size: var(--step-4); margin: 0 auto 20px; font-weight: 700;"><?php echo intval($step['display_order']); ?></div>
                <h3 style="margin-bottom: 12px;"><?php echo htmlspecialchars($step['title']); ?></h3>
                <p><?php echo htmlspecialchars($step['description']); ?></p>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- Fee Information -->
<section class="bg-light">
    <div class="container">
        <div class="section-header reveal">
            <span class="eyebrow"><?php echo htmlspecialchars(content('adm_fee_eyebrow')); ?></span>
            <h2><?php echo htmlspecialchars(content('adm_fee_heading')); ?></h2>
            <p><?php echo htmlspecialchars(content('adm_fee_subtitle')); ?></p>
        </div>

        <div class="card fee-card">
            <div style="text-align: center; margin-bottom: 30px;">
                <i class="fas fa-money-bill-wave" style="font-size: 60px; color: var(--accent-color);"></i>
            </div>

            <?php
            $fee_rows = [];
            $fee_result = mysqli_query($conn, "SELECT DISTINCT * FROM fee_items WHERE status = 'active' ORDER BY display_order ASC, id ASC");
            if ($fee_result) {
                while ($row = mysqli_fetch_assoc($fee_result)) {
                    $fee_rows[] = $row;
                }
            }
            ?>
            <ul style="list-style: none; padding: 0;">
                <?php foreach ($fee_rows as $i => $row): ?>
                <li style="display: flex; align-items: center; justify-content: space-between; gap: 15px; padding: 15px 0; <?php echo $i < count($fee_rows) - 1 ? 'border-bottom: 1px solid var(--border-color);' : ''; ?>">
                    <span style="display: flex; align-items: center; gap: 12px; font-weight: 600;">
                        <i class="fas <?php echo htmlspecialchars($row['icon']); ?>" style="color: var(--primary-color); width: 20px; text-align: center;"></i>
                        <?php echo htmlspecialchars($row['label']); ?>
                    </span>
                    <span class="fee-amount"><?php echo htmlspecialchars($row['amount']); ?></span>
                </li>
                <?php endforeach; ?>
            </ul>

            <div style="background: var(--bg-light); padding: 20px; border-radius: 10px; margin-top: 30px; text-align: center;">
                <p style="margin: 0;"><strong>Note:</strong> Flexible payment options available. Scholarships for deserving students.</p>
            </div>
        </div>
    </div>
</section>

<!-- Contact Info -->
<section>
    <div class="container">
        <div class="cta-banner reveal">
            <h2><?php echo htmlspecialchars(content('adm_cta_heading')); ?></h2>
            <p><?php echo htmlspecialchars(content('adm_cta_text')); ?></p>
            <div class="btn-group" style="justify-content: center;">
                <a href="contact" class="btn btn-secondary">Contact Us</a>
                <?php $admission_phone = trim(explode(',', getSitePhone())[0]); ?>
                <a href="tel:<?php echo htmlspecialchars(str_replace([' ', '-'], '', $admission_phone)); ?>" class="btn btn-outline"><i class="fas fa-phone"></i> Call Now</a>
            </div>
        </div>
    </div>
</section>

<?php include 'includes/footer.php'; ?>
