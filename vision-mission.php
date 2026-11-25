<?php
require_once 'includes/config.php';
$page_title = content('seo_vision_title');
$meta_description = content('seo_vision_description');
$about = getAboutContent();
?>
<?php include 'includes/header.php'; ?>

<?php renderPageBanner('vision'); ?>

<!-- Vision and Mission -->
<section class="bg-light">
    <div class="container">
        <div class="section-header reveal">
            <span class="eyebrow">Our Purpose</span>
            <h2>Why We Exist</h2>
            <p>Our vision is where we are heading; our mission is how we get there every day.</p>
        </div>
        <div class="card-grid">
            <div class="card reveal">
                <div class="card-icon"><i class="fas fa-eye"></i></div>
                <h3>Our Vision</h3>
                <p><?php echo nl2br(htmlspecialchars($about['vision'])); ?></p>
            </div>
            <div class="card reveal">
                <div class="card-icon"><i class="fas fa-bullseye"></i></div>
                <h3>Our Mission</h3>
                <p><?php echo nl2br(htmlspecialchars($about['mission'])); ?></p>
            </div>
        </div>
    </div>
</section>

<!-- Core values -->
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
