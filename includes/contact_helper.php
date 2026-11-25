<?php
/**
 * Contact page (contact.php) and AdminCP > Contact Messages.
 *
 * The contacts table gets two extra columns (campus, visitor hash) automatically the first time they
 * are needed, so a deployment never breaks because a database script was forgotten.
 * database/module-1-5-contact.sql holds the same change for anyone who prefers to run it by hand.
 */

/** Adds campus_id and ip_hash to the contacts table when missing. Safe to call often. */
function ensureContactSchema() {
    global $conn;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (getSetting('contact_schema_v1', '') === '1') {
        return;
    }
    try {
        $have = [];
        $res = mysqli_query($conn, 'SHOW COLUMNS FROM contacts');
        while ($res && ($col = mysqli_fetch_assoc($res))) {
            $have[$col['Field']] = true;
        }
        if (empty($have['campus_id'])) {
            mysqli_query($conn, 'ALTER TABLE contacts ADD COLUMN `campus_id` INT NULL');
        }
        if (empty($have['ip_hash'])) {
            mysqli_query($conn, 'ALTER TABLE contacts ADD COLUMN `ip_hash` CHAR(64) NULL');
        }
        foreach ([['idx_contact_campus', 'campus_id'], ['idx_contact_iphash', 'ip_hash'], ['idx_contact_status', 'status']] as [$idx, $column]) {
            $r = mysqli_query($conn, "SHOW INDEX FROM contacts WHERE Key_name = '$idx'");
            if ($r && mysqli_num_rows($r) === 0) {
                mysqli_query($conn, "ALTER TABLE contacts ADD KEY $idx ($column)");
            }
        }
        saveSetting('contact_schema_v1', '1');
    } catch (mysqli_sql_exception $e) {
        // the table is missing on this database: the page reports the problem when it tries to save
    }
}

/** The sender's connection, stored hashed: enough to spot one visitor flooding the form, without keeping the address. */
function contactVisitorHash() {
    return hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', 'nes-contact-' . (defined('DB_NAME') ? DB_NAME : ''));
}

/** Messages sent from this connection in the last $seconds. */
function contactRecentFromVisitor($seconds) {
    global $conn;
    $hash = contactVisitorHash();
    $stmt = mysqli_prepare($conn, 'SELECT COUNT(*) FROM contacts WHERE ip_hash = ? AND created_at > (NOW() - INTERVAL ? SECOND)');
    mysqli_stmt_bind_param($stmt, 'si', $hash, $seconds);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $n);
    mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);
    return (int) $n;
}

/** The same message from the same email address in the last 24 hours (a double click, a refresh, or a bot repeating itself). */
function contactIsRepeat($email, $message) {
    global $conn;
    $stmt = mysqli_prepare($conn, 'SELECT COUNT(*) FROM contacts WHERE LOWER(email) = LOWER(?) AND message = ? AND created_at > (NOW() - INTERVAL 1 DAY)');
    mysqli_stmt_bind_param($stmt, 'ss', $email, $message);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $n);
    mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);
    return (int) $n > 0;
}

/** Messages that paste several web addresses are almost always advertising. */
function contactLooksLikeSpam($text) {
    return preg_match_all('~(?:https?://|www\.)~i', (string) $text) >= 2;
}

/**
 * Emails after a new message: the school (plus the chosen campus, when it has an email address) and the sender.
 * Returns ['school' => bool, 'sender' => bool]; false means PHP could not hand the message to a mail server.
 */
function sendContactEmails(array $m, ?array $campus) {
    require_once __DIR__ . '/email_helper.php';
    $sent = ['school' => false, 'sender' => false];

    $body = brandEmail('New contact message', '<p style="margin:0 0 6px;">Someone has sent a message through the website contact form.</p>'
        . emailInfoTable([
            'Name' => $m['name'], 'Email' => $m['email'], 'Phone' => $m['phone'], 'Campus' => $campus['name'] ?? 'Head office / general',
            'Subject' => $m['subject'], 'Message' => $m['message'], 'Received' => date('d M Y, h:i A'),
        ])
        . emailNote('<strong>Quick action:</strong> reply to <a href="mailto:' . htmlspecialchars($m['email']) . '" style="color:' . EMAIL_OLIVE . ';">' . htmlspecialchars($m['email']) . '</a>'
            . ($m['phone'] !== '' ? ' or call ' . htmlspecialchars($m['phone']) : '') . '. The message is also saved under Contact Messages in the admin panel.', 'action'));
    $subject = 'New Contact Message' . ($campus ? ' (' . $campus['name'] . ')' : '') . ' - ' . getSiteName();
    foreach (array_unique(array_filter([ADMIN_EMAIL, $campus['email'] ?? ''])) as $to) {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) && @mail($to, $subject, $body, emailHeaders($m['email']))) {
            $sent['school'] = true;
        }
    }

    $phone = $campus && !empty($campus['phone']) ? $campus['phone'] : getSitePhone();
    $reply = brandEmail('Thank you for contacting us', '<p style="margin:0 0 12px;">Dear ' . htmlspecialchars($m['name']) . ',</p>'
        . emailNote('<strong>&#10003; We have received your message.</strong>')
        . '<p style="margin:0 0 12px;">Your message about &ldquo;<strong>' . htmlspecialchars($m['subject']) . '</strong>&rdquo; has reached our team'
        . ($campus ? ' at <strong>' . htmlspecialchars($campus['name']) . '</strong>' : '') . '. We will get back to you within <strong>24&ndash;48 hours</strong>.</p>'
        . '<p style="margin:0 0 12px;">Need help sooner? Call us on <strong>' . htmlspecialchars($phone) . '</strong> during office hours (' . htmlspecialchars(($campus && !empty($campus['timings'])) ? $campus['timings'] : getOfficeHours()) . ').</p>'
        . '<p style="margin:22px 0 0;">Best regards,<br><strong>' . htmlspecialchars(getSiteName()) . '</strong></p>'
        . '<p style="margin:18px 0 0;font-size: var(--step-n2);color:' . EMAIL_MUTED . ';">This is an automatic confirmation; replies go to the school office.</p>');
    $sent['sender'] = (bool) @mail($m['email'], 'Thank You for Contacting ' . getSiteName(), $reply, emailHeaders(hasSiteEmail() ? getSiteEmail() : ''));
    return $sent;
}

/** Number of unread messages (admin menu badge). */
function contactUnreadCount() {
    global $conn;
    try {
        $res = mysqli_query($conn, "SELECT COUNT(*) AS n FROM contacts WHERE status = 'unread'");
        return $res ? (int) mysqli_fetch_assoc($res)['n'] : 0;
    } catch (mysqli_sql_exception $e) {
        return 0;
    }
}

/** Social networks from Settings plus WhatsApp: key => [label, icon class, url]. Only the ones that are set. */
function contactSocialLinks() {
    $labels = ['facebook' => ['Facebook', 'fab fa-facebook-f'], 'instagram' => ['Instagram', 'fab fa-instagram'], 'youtube' => ['YouTube', 'fab fa-youtube'], 'twitter' => ['X (Twitter)', 'fab fa-x-twitter']];
    $out = [];
    foreach (getSocialMedia() as $key => $url) {
        $url = campusSafeUrl($url);
        if ($url !== '' && isset($labels[$key])) {
            $out[$key] = [$labels[$key][0], $labels[$key][1], $url];
        }
    }
    $wa = getWhatsAppUrl('Assalam-o-Alaikum, I would like to know more about ' . getSiteName() . '.');
    if ($wa !== '') {
        $out['whatsapp'] = ['WhatsApp', 'fab fa-whatsapp', $wa];
    }
    return $out;
}
