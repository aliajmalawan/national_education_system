<?php
require_once 'includes/config.php';
$page_title = content('seo_principal_title');
$meta_description = content('seo_principal_description');
?>
<?php include 'includes/header.php'; ?>

<?php renderPageBanner('principal'); ?>

<?php if (!empty(getLeadershipMessages())): ?>
<?php include 'includes/leadership_section.php'; ?>
<?php elseif (trim(getSetting('principal_message_quote')) !== ''): ?>
<section class="bg-light">
    <div class="container">
        <?php $principal_photo = getSetting('principal_photo'); ?>
        <div class="card reveal" style="max-width: 900px; margin: 0 auto; padding: 40px;">
            <div style="text-align: center; margin-bottom: 30px;">
                <?php if (!empty($principal_photo)): ?>
                    <img src="<?php echo htmlspecialchars($principal_photo); ?>" alt="Principal" style="width: 150px; height: 150px; border-radius: 50%; object-fit: cover; margin-bottom: 15px;">
                <?php endif; ?>
                <h3 style="color: var(--primary-color); margin-bottom: 5px;">Principal's Message</h3>
                <p style="color: var(--text-light);"><?php echo htmlspecialchars(getSiteName()); ?></p>
            </div>
            <p style="font-size: var(--step-1); line-height: 1.8; font-style: italic; margin-bottom: 20px;">&ldquo;<?php echo nl2br(htmlspecialchars(getSetting('principal_message_quote'))); ?>&rdquo;</p>
            <p style="line-height: 1.8; margin-bottom: 15px;"><?php echo nl2br(htmlspecialchars(getSetting('principal_message_para_1'))); ?></p>
            <p style="line-height: 1.8;"><?php echo nl2br(htmlspecialchars(getSetting('principal_message_para_2'))); ?></p>
        </div>
    </div>
</section>
<?php else: ?>
<section>
    <div class="container">
        <div class="section-header reveal">
            <h2>Message Coming Soon</h2>
            <p>The principal's message will be published here shortly.</p>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- CTA Section -->
<section>
    <div class="container">
        <div class="cta-banner reveal">
            <h2><?php echo htmlspecialchars(content('about_cta_heading')); ?></h2>
            <p><?php echo htmlspecialchars(content('about_cta_text')); ?></p>
            <div class="btn-group" style="justify-content: center;">
                <a href="admission" class="btn btn-secondary">Apply for Admission</a>
                <a href="contact" class="btn btn-outline">Contact Us</a>
            </div>
        </div>
    </div>
</section>

<?php include 'includes/footer.php'; ?>
