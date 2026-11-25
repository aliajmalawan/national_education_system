<?php
require_once 'includes/config.php';
$page_title = content('seo_contact_title');
$meta_description = content('seo_contact_description');

ensureContactSchema();
ensureCampusSchema();
$campuses = getActiveCampuses();
$socials = contactSocialLinks();

$subjects = ['Admission Inquiry', 'Course Information', 'Fee Inquiry', 'General Question', 'Feedback', 'Complaint', 'Other'];
$success_message = formFlash();   // set after a successful submission, see formDone()
$error_message = '';

// Campus chosen by a link such as contact?campus=azeem-campus (from a campus card or profile)
$preselect_campus = 0;
if (!empty($_GET['campus'])) {
    $linked = getCampusByKey(trim((string) $_GET['campus']));
    $preselect_campus = $linked ? (int) $linked['id'] : 0;
}

// Handle contact form submission. The same checks the browser makes are repeated here, because bots post without a browser.
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $p_name = trim((string) ($_POST['name'] ?? ''));
    $p_email = trim((string) ($_POST['email'] ?? ''));
    $p_phone = trim((string) ($_POST['phone'] ?? ''));
    $p_subject = trim((string) ($_POST['subject'] ?? ''));
    $p_message = trim((string) ($_POST['message'] ?? ''));
    $p_campus = (int) ($_POST['campus_id'] ?? 0);
    $campus_row = null;

    $error_message = formGuardError();
    if ($error_message === '' && ($p_name === '' || $p_message === '' || !filter_var($p_email, FILTER_VALIDATE_EMAIL))) {
        $error_message = 'Please fill in your name, a valid email address and your message.';
    }
    if ($error_message === '' && (mb_strlen($p_name) > 100 || preg_match('~https?://|www\.|@~i', $p_name))) {
        $error_message = 'Please enter your name without links or email addresses.';
    }
    if ($error_message === '') {
        $error_message = formValidate(['phone' => ['phone number', 'required', 'phone']]);
    }
    if ($error_message === '' && !in_array($p_subject, $subjects, true)) {
        $error_message = 'Please choose a subject from the list.';
    }
    if ($error_message === '' && (mb_strlen($p_message) < 10 || mb_strlen($p_message) > 3000)) {
        $error_message = 'Please write a message of at least 10 characters (up to 3000).';
    }
    if ($error_message === '' && !empty($campuses) && $p_campus <= 0) {
        $error_message = 'Please choose the campus your message is for.';
    }
    if ($error_message === '' && $p_campus > 0) {
        foreach ($campuses as $candidate) {
            if ((int) $candidate['id'] === $p_campus) {
                $campus_row = $candidate;
            }
        }
        if (!$campus_row) {
            $error_message = 'Please choose a campus from the list.';
        }
    }
    if ($error_message === '' && contactLooksLikeSpam($p_message)) {
        $error_message = 'Your message could not be sent because it contains several web links. Please remove the links and try again.';
    }
    if ($error_message === '' && contactIsRepeat($p_email, $p_message)) {
        $error_message = 'We have already received this message. We will reply within 24-48 hours.';
    }
    if ($error_message === '' && contactRecentFromVisitor(3600) >= 8) {
        $error_message = 'Too many messages have been sent from this connection recently. Please wait a while, or call us.';
    }

    if ($error_message === '') {
        $hash = contactVisitorHash();
        $cid = $campus_row ? (int) $campus_row['id'] : null;
        $stmt = mysqli_prepare($conn, "INSERT INTO contacts (name, email, phone, subject, message, campus_id, ip_hash, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'unread', NOW())");
        mysqli_stmt_bind_param($stmt, 'sssssis', $p_name, $p_email, $p_phone, $p_subject, $p_message, $cid, $hash);
        if (mysqli_stmt_execute($stmt)) {
            $sent = sendContactEmails(['name' => $p_name, 'email' => $p_email, 'phone' => $p_phone, 'subject' => $p_subject, 'message' => $p_message], $campus_row);
            $form_sent = true;
            formDone('Thank you! Your message has been sent' . ($campus_row ? ' to ' . $campus_row['name'] : '') . '. We will get back to you soon.' . ($sent['sender'] ? ' A confirmation has been emailed to you.' : ''), 'form-status');
        } else {
            $error_message = 'Your message could not be saved. Please try again, or call us.';
        }
    }
}

// Map choices: one per campus. Only when there are no campuses yet does the school's general address stand in.
$map_points = [];
foreach ($campuses as $c) {
    $map_points[] = ['key' => $c['slug'] ?: 'c' . $c['id'], 'label' => $c['name'], 'query' => trim($c['name'] . ' ' . $c['address']), 'link' => campusDirectionsUrl($c)];
}
if (!$map_points) {
    $map_points[] = ['key' => 'main', 'label' => 'Our location', 'query' => content('contact_map_query'), 'link' => 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode(content('contact_map_query'))];
}
$map_active = 0;
if ($preselect_campus) {
    foreach ($campuses as $i => $c) {
        if ((int) $c['id'] === $preselect_campus) {
            $map_active = $i;
        }
    }
}
$embed = fn($q) => 'https://maps.google.com/maps?width=600&height=400&hl=en&q=' . rawurlencode($q) . '&t=&z=14&ie=UTF8&iwloc=B&output=embed';
$contact_wa = getWhatsAppUrl('Assalam-o-Alaikum, I would like to know more about ' . getSiteName() . '.');
?>
<?php include 'includes/header.php'; ?>

<!-- Page Header -->
<?php renderPageBanner('contact'); ?>

<!-- Main institutional contact details -->
<section class="bg-light">
    <div class="container">
        <h2 class="sr-only">Contact details</h2>
        <div class="card-grid">
            <div class="card" style="text-align: center;">
                <div class="card-icon" style="margin: 0 auto 20px;"><i class="fas fa-map-marker-alt"></i></div>
                <h3>Visit Us</h3>
                <p><?php echo htmlspecialchars(getSiteName()); ?><br><?php echo nl2br(htmlspecialchars(getSiteAddress())); ?></p>
            </div>

            <div class="card" style="text-align: center;">
                <div class="card-icon" style="margin: 0 auto 20px;"><i class="fas fa-phone"></i></div>
                <h3>Call Us</h3>
                <p><?php foreach (array_filter(array_map('trim', explode(',', getSitePhone()))) as $num): ?><a href="tel:<?php echo htmlspecialchars(preg_replace('/[^0-9+]/', '', $num)); ?>"><?php echo htmlspecialchars($num); ?></a><br><?php endforeach; ?>
                <?php if ($contact_wa !== ''): ?><a href="<?php echo htmlspecialchars($contact_wa); ?>" target="_blank" rel="noopener" style="display:inline-block;margin:6px 0;font-weight:600;"><i class="fab fa-whatsapp"></i> WhatsApp us</a><br><?php endif; ?>
                <?php echo htmlspecialchars(getOfficeHours()); ?></p>
            </div>

            <div class="card" style="text-align: center;">
                <div class="card-icon" style="margin: 0 auto 20px;"><i class="fas fa-envelope"></i></div>
                <h3>Email Us</h3>
                <p><a href="mailto:<?php echo htmlspecialchars(getSiteEmail()); ?>"><?php echo htmlspecialchars(getSiteEmail()); ?></a><br>We reply within 24 hours</p>
            </div>
        </div>
    </div>
</section>

<?php if (!empty($campuses)): ?>
<!-- Campus-wise contact information -->
<section id="campus-contacts">
    <div class="container">
        <div class="section-header reveal">
            <span class="eyebrow">Our Campuses</span>
            <h2>Contact Your Campus</h2>
            <p>Call, email or visit the campus nearest you. Each campus has its own head and timings.</p>
        </div>
        <div class="cc-grid">
            <?php foreach ($campuses as $c): $dir = campusDirectionsUrl($c); ?>
            <article class="cc-card reveal">
                <header>
                    <span class="cc-icon"><i class="fas fa-school" aria-hidden="true"></i></span>
                    <div>
                        <h3><a href="<?php echo htmlspecialchars(campusUrl($c)); ?>"><?php echo htmlspecialchars($c['name']); ?></a></h3>
                        <?php if (!empty($c['city'])): ?><span class="cc-city"><i class="fas fa-location-dot" aria-hidden="true"></i> <?php echo htmlspecialchars($c['city']); ?></span><?php endif; ?>
                    </div>
                </header>
                <ul class="cc-info">
                    <?php if (!empty($c['address'])): ?><li><i class="fas fa-map-marker-alt" aria-hidden="true"></i><span><?php echo htmlspecialchars($c['address']); ?></span></li><?php endif; ?>
                    <?php if (!empty($c['phone'])): ?><li><i class="fas fa-phone" aria-hidden="true"></i><a href="<?php echo htmlspecialchars(campusTelHref($c['phone'])); ?>"><?php echo htmlspecialchars($c['phone']); ?></a></li><?php endif; ?>
                    <?php if (!empty($c['email'])): ?><li><i class="fas fa-envelope" aria-hidden="true"></i><a href="mailto:<?php echo htmlspecialchars($c['email']); ?>"><?php echo htmlspecialchars($c['email']); ?></a></li><?php endif; ?>
                    <li><i class="fas fa-clock" aria-hidden="true"></i><span><?php echo htmlspecialchars(!empty($c['timings']) ? $c['timings'] : getOfficeHours()); ?></span></li>
                    <?php if (!empty($c['principal_name'])): ?><li><i class="fas fa-user-tie" aria-hidden="true"></i><span><?php echo htmlspecialchars(($c['principal_title'] ?: 'Campus Head') . ': ' . $c['principal_name']); ?></span><?php if (!empty($c['principal_phone'])): ?> <a href="<?php echo htmlspecialchars(campusTelHref($c['principal_phone'])); ?>" aria-label="Call <?php echo htmlspecialchars($c['principal_name']); ?>"><?php echo htmlspecialchars($c['principal_phone']); ?></a><?php endif; ?></li><?php endif; ?>
                </ul>
                <div class="cc-actions">
                    <a class="btn btn-primary" href="contact?campus=<?php echo rawurlencode((string) $c['slug']); ?>#contactForm"><i class="fas fa-paper-plane" aria-hidden="true"></i> Message this campus</a>
                    <?php if ($dir !== ''): ?><a class="btn btn-outline-dark" href="<?php echo htmlspecialchars($dir); ?>" target="_blank" rel="noopener"><i class="fas fa-diamond-turn-right" aria-hidden="true"></i> Directions</a><?php endif; ?>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- Contact Form & Map -->
<section class="<?php echo !empty($campuses) ? 'bg-light' : ''; ?>">
    <div class="container">
        <div class="grid-2 reveal" style="align-items: start;">
            <!-- Contact Form -->
            <div>
                <span class="eyebrow"><?php echo htmlspecialchars(content('contact_form_eyebrow')); ?></span>
                <h2 style="color: var(--ink); margin-bottom: 20px;"><?php echo htmlspecialchars(content('contact_form_heading')); ?></h2>

                <?php if ($success_message): ?>
                    <div class="alert alert-success" id="form-status" role="status">
                        <i class="fas fa-check-circle"></i>
                        <span><?php echo htmlspecialchars($success_message); ?></span>
                    </div>
                <?php endif; ?>

                <?php if ($error_message): ?>
                    <div class="alert alert-error" role="alert">
                        <i class="fas fa-exclamation-triangle"></i>
                        <span><?php echo $error_message; ?></span>
                    </div>
                <?php endif; ?>

                <form method="POST" id="contactForm" onsubmit="return validateForm('contactForm')">
                    <?php echo formGuardFields(); ?>
                    <div class="grid-2" style="gap: 20px; align-items: start;">
                        <div class="form-group">
                            <label for="name">Your Name *</label>
                            <input type="text" id="name" name="name" required maxlength="100" autocomplete="name" placeholder="Enter your name" value="<?php echo old('name'); ?>">
                        </div>
                        <div class="form-group">
                            <label for="email">Email Address *</label>
                            <input type="email" id="email" name="email" required maxlength="100" autocomplete="email" placeholder="your.email@example.com" value="<?php echo old('email'); ?>">
                        </div>
                    </div>

                    <div class="grid-2" style="gap: 20px; align-items: start;">
                        <div class="form-group">
                            <label for="phone">Phone Number *</label>
                            <input type="tel" id="phone" name="phone" required maxlength="20" autocomplete="tel" placeholder="03001234567" value="<?php echo old('phone'); ?>">
                        </div>
                        <div class="form-group">
                            <label for="subject">Subject *</label>
                            <select id="subject" name="subject" required>
                                <option value="">-- Select Subject --</option>
                                <?php foreach ($subjects as $s): ?>
                                <option value="<?php echo htmlspecialchars($s); ?>"<?php echo old('subject') === htmlspecialchars($s, ENT_QUOTES) ? ' selected' : ''; ?>><?php echo htmlspecialchars($s); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <?php if (!empty($campuses)): ?>
                    <div class="form-group">
                        <label for="campus_id">Which campus is your message for? *</label>
                        <select id="campus_id" name="campus_id" required>
                            <option value="">-- Select Campus --</option>
                            <?php $chosen_campus = old('campus_id') !== '' ? (int) old('campus_id') : $preselect_campus; ?>
                            <?php foreach ($campuses as $c): ?>
                            <option value="<?php echo (int) $c['id']; ?>" <?php echo $chosen_campus === (int) $c['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($c['name'] . (!empty($c['city']) ? ' (' . $c['city'] . ')' : '')); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>

                    <div class="form-group">
                        <label for="message">Your Message *</label>
                        <textarea id="message" name="message" required minlength="10" maxlength="3000" placeholder="Write your message here..."><?php echo old('message'); ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary" style="width: 100%;">
                        <i class="fas fa-paper-plane"></i> Send Message
                    </button>
                </form>
            </div>

            <!-- Google Map, timings and social links -->
            <div>
                <span class="eyebrow"><?php echo htmlspecialchars(content('contact_map_eyebrow')); ?></span>
                <h2 style="color: var(--ink); margin-bottom: 20px;"><?php echo htmlspecialchars(content('contact_map_heading')); ?></h2>

                <?php if (count($map_points) > 1): ?>
                <div class="map-tabs" role="tablist" aria-label="Choose a location">
                    <?php foreach ($map_points as $i => $pt): ?>
                    <button type="button" role="tab" class="map-tab<?php echo $i === $map_active ? ' is-active' : ''; ?>" aria-selected="<?php echo $i === $map_active ? 'true' : 'false'; ?>"
                        data-src="<?php echo htmlspecialchars($embed($pt['query'])); ?>" data-link="<?php echo htmlspecialchars($pt['link']); ?>" data-label="<?php echo htmlspecialchars($pt['label']); ?>"><?php echo htmlspecialchars($pt['label']); ?></button>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <div class="contact-map">
                    <iframe id="contactMap" title="Map showing <?php echo htmlspecialchars($map_points[$map_active]['label']); ?>" src="<?php echo htmlspecialchars($embed($map_points[$map_active]['query'])); ?>" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen></iframe>
                </div>
                <a id="contactMapLink" class="btn btn-outline-dark" href="<?php echo htmlspecialchars($map_points[$map_active]['link']); ?>" target="_blank" rel="noopener" style="margin-bottom: 28px;"><i class="fas fa-diamond-turn-right" aria-hidden="true"></i> Open in Google Maps</a>

                <!-- Working Hours -->
                <div class="card" style="margin-bottom: 24px;">
                    <h3 style="color: var(--primary-color); margin-bottom: 20px;"><i class="fas fa-clock"></i> Office Timings</h3>
                    <ul class="hours-list">
                        <?php
                        // One "Day | Time" per line, edited under Page Content > Contact page
                        foreach (array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', content('contact_hours')))) as $hours_line):
                            [$hours_day, $hours_time] = array_pad(array_map('trim', explode('|', $hours_line, 2)), 2, '');
                            $hours_closed = strcasecmp($hours_time, 'Closed') === 0;
                        ?>
                        <li>
                            <span class="hours-day"><i class="fas <?php echo $hours_closed ? 'fa-calendar-times' : 'fa-calendar-day'; ?>"></i> <?php echo htmlspecialchars($hours_day); ?></span>
                            <span class="<?php echo $hours_closed ? 'hours-closed' : ''; ?>"><?php echo htmlspecialchars($hours_time); ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if (!empty($campuses)): ?><p class="hours-note">Campus timings may differ. Each campus's own timings are shown above.</p><?php endif; ?>
                </div>

                <?php if (!empty($socials)): ?>
                <!-- Social media -->
                <div class="card social-card">
                    <h3 style="color: var(--primary-color); margin-bottom: 16px;"><i class="fas fa-share-nodes"></i> Follow Us</h3>
                    <ul class="social-list">
                        <?php foreach ($socials as $key => [$label, $icon, $url]): ?>
                        <li><a href="<?php echo htmlspecialchars($url); ?>" target="_blank" rel="noopener" aria-label="<?php echo htmlspecialchars($label); ?> (opens in a new tab)"><i class="<?php echo htmlspecialchars($icon); ?>" aria-hidden="true"></i><span><?php echo htmlspecialchars($label); ?></span></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<!-- FAQ Section -->
<section class="<?php echo !empty($campuses) ? '' : 'bg-light'; ?>">
    <div class="container">
        <div class="section-header reveal">
            <span class="eyebrow"><?php echo htmlspecialchars(content('contact_faq_eyebrow')); ?></span>
            <h2><?php echo htmlspecialchars(content('contact_faq_heading')); ?></h2>
            <p><?php echo htmlspecialchars(content('contact_faq_subtitle')); ?></p>
        </div>

        <div class="faq-list">
            <?php
            $faqs_result = mysqli_query($conn, "SELECT DISTINCT * FROM faqs WHERE status = 'active' ORDER BY display_order ASC, id ASC");
            if ($faqs_result) {
                while ($faq = mysqli_fetch_assoc($faqs_result)) {
                    echo '<div class="faq-item">';
                    echo '<button type="button" class="faq-question"><span>' . htmlspecialchars($faq['question']) . '</span><i class="fas fa-chevron-down"></i></button>';
                    echo '<div class="faq-answer"><p>' . nl2br(htmlspecialchars($faq['answer'])) . '</p></div>';
                    echo '</div>';
                }
            }
            ?>
        </div>
    </div>
</section>

<?php include 'includes/footer.php'; ?>
