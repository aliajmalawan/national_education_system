<?php
require_once 'includes/config.php';

$is_admin = !empty($_SESSION['admin_logged_in']);   // admins may preview drafts and scheduled notices
$notice = noticeGet((int) ($_GET['id'] ?? 0), $is_admin);
if (!$notice) {
    include '404.php';   // unknown, draft or not-yet-published notice: the normal friendly 404
    exit;
}

$n = $notice;
$state = $n['state'];
$plain = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($n['summary'] !== '' && $n['summary'] !== null ? $n['summary'] : $n['body']))));
$page_title = $n['title'];
$meta_description = $plain !== '' ? (mb_strlen($plain) > 155 ? rtrim(mb_substr($plain, 0, 152)) . '...' : $plain) : noticeCategoryLabel($n['category']) . ' from ' . getSiteName();
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$canonical_url = $scheme . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/' . noticeUrl($n);
if ($state !== 'live') {
    $noindex = true;   // expired, archived or preview: keep out of search results
}

/** Plain text -> safe HTML: line breaks kept, web addresses turned into links. */
$body_html = nl2br(preg_replace('~(https?://[^\s<]+)~i', '<a href="$1" target="_blank" rel="noopener">$1</a>', htmlspecialchars((string) $n['body'])));

// other recent notices
$more = noticeFetch(['view' => 'current', 'limit' => 4]);
$more_rows = array_values(array_filter($more['rows'], fn($r) => (int) $r['id'] !== (int) $n['id']));
$more_rows = array_slice($more_rows, 0, 3);
?>
<?php include 'includes/header.php'; ?>

<!-- Notice header -->
<section class="page-hero is-compact">
    <div class="page-hero-bg" style="background-image: url('images/site/banner-events.jpg');"></div>
    <div class="container"><div class="page-hero-content">
        <nav class="breadcrumb" aria-label="Breadcrumb"><a href="./"><i class="fas fa-house" aria-hidden="true"></i> Home</a>
            <i class="fas fa-chevron-right" aria-hidden="true"></i><a href="notices">Notices</a>
            <i class="fas fa-chevron-right" aria-hidden="true"></i><span aria-current="page"><?php echo htmlspecialchars(noticeCategoryLabel($n['category'])); ?></span></nav>
        <span class="eyebrow on-dark"><i class="fas <?php echo htmlspecialchars(noticeCategories()[$n['category']][2] ?? 'fa-bullhorn'); ?>" aria-hidden="true"></i> <?php echo htmlspecialchars(noticeCategoryLabel($n['category'])); ?></span>
        <h1><?php echo htmlspecialchars($n['title']); ?></h1>
        <span class="page-hero-line" aria-hidden="true"></span>
    </div></div>
</section>

<section class="bg-light">
    <div class="container" style="max-width: 900px;">

        <?php if ($state === 'draft' || $state === 'scheduled'): ?>
            <div class="alert alert-error no-print" role="status"><i class="fas fa-eye"></i> <span>Preview for admins only: this notice is <strong><?php echo $state === 'draft' ? 'a draft' : 'scheduled for ' . htmlspecialchars(date('d M Y, h:i A', strtotime($n['publish_at']))); ?></strong> and is not visible to the public yet.</span></div>
        <?php elseif ($state === 'expired' || $state === 'archived'): ?>
            <div class="alert alert-error no-print" role="status"><i class="fas fa-box-archive"></i> <span>This notice is <strong>archived</strong><?php echo $n['expires_at'] && $state === 'expired' ? ' (it expired on ' . htmlspecialchars(noticeDate($n['expires_at'])) . ')' : ''; ?>. It is kept here for reference. <a href="notices">See current notices</a>.</span></div>
        <?php endif; ?>

        <article class="notice-sheet print-sheet card">
            <header class="print-only notice-letterhead">
                <img src="<?php echo htmlspecialchars(logoUrl(getLogoSmallPath())); ?>" alt="" width="60" height="60">
                <div><strong><?php echo htmlspecialchars(getSiteName()); ?></strong><span><?php echo htmlspecialchars(noticeCategoryLabel($n['category'])); ?></span></div>
            </header>
            <h2 class="print-only notice-print-title"><?php echo htmlspecialchars($n['title']); ?></h2>

            <ul class="notice-facts">
                <li><i class="fas fa-calendar" aria-hidden="true"></i><span><strong>Published</strong><?php echo htmlspecialchars(date('d M Y, h:i A', strtotime($n['publish_at']))); ?></span></li>
                <li><i class="fas fa-school" aria-hidden="true"></i><span><strong>For</strong><?php echo htmlspecialchars(noticeAudience($n)); ?></span></li>
                <?php if (!empty($n['expires_at'])): ?><li><i class="fas fa-hourglass-end" aria-hidden="true"></i><span><strong>Valid until</strong><?php echo htmlspecialchars(date('d M Y, h:i A', strtotime($n['expires_at']))); ?></span></li><?php endif; ?>
            </ul>

            <?php if (trim((string) $n['summary']) !== ''): ?><p class="notice-lead"><?php echo htmlspecialchars($n['summary']); ?></p><?php endif; ?>
            <?php if (trim((string) $n['body']) !== ''): ?><div class="notice-body"><?php echo $body_html; ?></div><?php endif; ?>

            <?php if (!empty($n['files'])): ?>
            <div class="notice-files">
                <h2>Attachments</h2>
                <ul>
                    <?php foreach ($n['files'] as $f): ?>
                    <li>
                        <i class="fas fa-file-pdf" aria-hidden="true"></i>
                        <span><strong><?php echo htmlspecialchars($f['display_name']); ?></strong><small>PDF &middot; <?php echo htmlspecialchars(noticeFileSize($f['file_size'])); ?></small></span>
                        <span class="notice-file-actions no-print">
                            <a class="btn btn-primary" href="<?php echo htmlspecialchars($f['file_path']); ?>" download="<?php echo htmlspecialchars($f['display_name']); ?>"><i class="fas fa-download" aria-hidden="true"></i> Download</a>
                            <a class="btn btn-outline-dark" href="<?php echo htmlspecialchars($f['file_path']); ?>" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square" aria-hidden="true"></i> Open</a>
                        </span>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <p class="print-only">Attached document(s) are available on the school website.</p>
            </div>
            <?php endif; ?>

            <div class="notice-sheet-actions no-print">
                <button type="button" class="btn btn-primary" onclick="window.print()"><i class="fas fa-print"></i> Print this notice</button>
                <a class="btn btn-outline-dark" href="notices"><i class="fas fa-arrow-left"></i> All notices</a>
            </div>
        </article>
    </div>
</section>

<?php if (!empty($more_rows)): ?>
<section class="no-print">
    <div class="container" style="max-width: 900px;">
        <div class="section-header reveal"><span class="eyebrow">More notices</span><h2>Recent notices</h2></div>
        <div class="notice-list">
            <?php foreach ($more_rows as $m) { renderNoticeCard($m, true); } ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>
