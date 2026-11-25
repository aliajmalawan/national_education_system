<?php
require_once 'includes/config.php';
$page_title = content('seo_about_title');
$meta_description = content('seo_about_description');
$about = getAboutContent();
$story_img = content('about_story_image');
$story_webp = preg_replace('/\.(jpe?g|png)$/i', '.webp', $story_img);
$story_has_webp = $story_webp !== $story_img && is_file(__DIR__ . '/' . $story_webp);
$story_paras = array_filter([$about['description'], getSetting('about_paragraph_2'), getSetting('about_paragraph_3')], function ($p) { return trim((string) $p) !== ''; });
?>
<?php include 'includes/header.php'; ?>

<?php renderPageBanner('about'); ?>

<!-- Our story: text beside a school photo -->
<section class="about-story-section">
    <div class="container">
        <div class="about-story">
            <div class="about-story-text reveal">
                <span class="eyebrow"><?php echo htmlspecialchars(content('about_story_eyebrow')); ?></span>
                <h2><?php echo htmlspecialchars(content('about_story_heading')); ?></h2>
                <?php foreach ($story_paras as $i => $para): ?>
                    <p class="<?php echo $i === 0 ? 'about-story-lead' : ''; ?>"><?php echo nl2br(htmlspecialchars($para)); ?></p>
                <?php endforeach; ?>
                <ul class="about-highlights" aria-label="School highlights">
                    <li><i class="fas fa-award" aria-hidden="true"></i> Academic excellence</li>
                    <li><i class="fas fa-hand-holding-heart" aria-hidden="true"></i> Character building</li>
                    <li><i class="fas fa-chalkboard-teacher" aria-hidden="true"></i> Caring, qualified teachers</li>
                    <li><i class="fas fa-shield-heart" aria-hidden="true"></i> Safe, disciplined campus</li>
                </ul>
            </div>
            <figure class="about-story-media reveal">
                <picture>
                    <?php if ($story_has_webp): ?><source type="image/webp" srcset="<?php echo htmlspecialchars($story_webp); ?>"><?php endif; ?>
                    <img src="<?php echo htmlspecialchars($story_img); ?>" alt="Students and staff of <?php echo htmlspecialchars(getSiteName()); ?> at a school event"<?php echo imgSizeAttrs($story_img); ?> loading="lazy" decoding="async">
                </picture>
                <figcaption class="about-story-badge"><i class="fas fa-graduation-cap" aria-hidden="true"></i> <?php echo htmlspecialchars(content('site_tagline')); ?></figcaption>
            </figure>
        </div>
    </div>
</section>

<!-- Mission & Vision -->
<section class="bg-light about-mv-section">
    <div class="container">
        <div class="about-mv">
            <article class="about-mv-card is-mission reveal">
                <div class="about-mv-icon"><i class="fas fa-bullseye" aria-hidden="true"></i></div>
                <h3>Our Mission</h3>
                <p><?php echo nl2br(htmlspecialchars($about['mission'])); ?></p>
            </article>
            <article class="about-mv-card is-vision reveal">
                <div class="about-mv-icon"><i class="fas fa-eye" aria-hidden="true"></i></div>
                <h3>Our Vision</h3>
                <p><?php echo nl2br(htmlspecialchars($about['vision'])); ?></p>
            </article>
        </div>
    </div>
</section>

<!-- Our Values -->
<section>
    <div class="container">
        <div class="section-header reveal">
            <span class="eyebrow"><?php echo htmlspecialchars(content('about_values_eyebrow')); ?></span>
            <h2><?php echo htmlspecialchars(content('about_values_heading')); ?></h2>
            <p><?php echo htmlspecialchars(content('about_values_subtitle')); ?></p>
        </div>
        <div class="card-grid">
            <?php renderFeatureCardGrid('core_values'); ?>
        </div>
    </div>
</section>

<!-- Keep exploring -->
<section class="bg-light about-explore-section">
    <div class="container">
        <div class="about-explore">
            <a class="about-explore-card reveal" href="vision-mission">
                <i class="fas fa-compass" aria-hidden="true"></i>
                <span><strong>Vision &amp; Mission</strong> Where we are headed and why</span>
                <i class="fas fa-arrow-right about-explore-go" aria-hidden="true"></i>
            </a>
            <a class="about-explore-card reveal" href="principal-message">
                <i class="fas fa-user-tie" aria-hidden="true"></i>
                <span><strong>Principal's Message</strong> A word from our leadership</span>
                <i class="fas fa-arrow-right about-explore-go" aria-hidden="true"></i>
            </a>
            <a class="about-explore-card reveal" href="facilities">
                <i class="fas fa-school" aria-hidden="true"></i>
                <span><strong>Our Facilities</strong> Spaces that support learning</span>
                <i class="fas fa-arrow-right about-explore-go" aria-hidden="true"></i>
            </a>
        </div>
    </div>
</section>

<!-- Leadership: the same messages as the homepage (AdminCP > Leadership); the older single
     principal's message from Settings is only used when no leadership entries exist -->
<?php if (!empty(getLeadershipMessages())): ?>
<?php include 'includes/leadership_section.php'; ?>
<?php elseif (trim(getSetting('principal_message_quote')) !== ''): ?>
<section>
    <div class="container">
        <div class="section-header reveal">
            <span class="eyebrow">Leadership</span>
            <h2>Message from Our Leadership</h2>
        </div>
        <?php $principal_photo = getSetting('principal_photo'); ?>
        <div class="about-principal reveal">
            <div class="about-principal-head">
                <?php if (!empty($principal_photo)): ?>
                    <img src="<?php echo htmlspecialchars($principal_photo); ?>" alt="Principal" width="150" height="150">
                <?php else: ?>
                    <div class="about-principal-avatar"><i class="fas fa-user-tie" aria-hidden="true"></i></div>
                <?php endif; ?>
                <h3>Principal's Message</h3>
                <p><?php echo htmlspecialchars(getSiteName()); ?></p>
            </div>
            <p class="about-principal-quote">&ldquo;<?php echo nl2br(htmlspecialchars(getSetting('principal_message_quote'))); ?>&rdquo;</p>
            <p><?php echo nl2br(htmlspecialchars(getSetting('principal_message_para_1'))); ?></p>
            <p><?php echo nl2br(htmlspecialchars(getSetting('principal_message_para_2'))); ?></p>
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
