<?php
require_once 'includes/config.php';
$page_title = content('seo_facilities_title');
$meta_description = content('seo_facilities_description');

// Cards come from Feature Cards > Facilities in the admin panel; these defaults show until the school adds its own.
$facility_cards = getFeatureCards('facilities');
if (empty($facility_cards)) {
    $facility_cards = [
        ['icon' => 'fas fa-chalkboard', 'title' => 'Bright Classrooms', 'description' => 'Comfortable, well-lit classrooms that keep students focused and engaged.'],
        ['icon' => 'fas fa-book-open', 'title' => 'Library', 'description' => 'A quiet reading space with books that build a love of learning.'],
        ['icon' => 'fas fa-computer', 'title' => 'Computer Lab', 'description' => 'Hands-on digital skills in a supervised, modern lab.'],
        ['icon' => 'fas fa-flask', 'title' => 'Science Learning', 'description' => 'Practical experiments that bring science lessons to life.'],
        ['icon' => 'fas fa-futbol', 'title' => 'Sports and Play', 'description' => 'Open spaces for exercise, teamwork and healthy play.'],
        ['icon' => 'fas fa-shield-heart', 'title' => 'Safe Environment', 'description' => 'A secure, caring campus where every child is looked after.'],
    ];
}
?>
<?php include 'includes/header.php'; ?>

<?php renderPageBanner('facilities'); ?>

<section class="bg-light">
    <div class="container">
        <div class="section-header reveal">
            <span class="eyebrow"><?php echo htmlspecialchars(content('home_facilities_eyebrow')); ?></span>
            <h2><?php echo htmlspecialchars(content('facilities_intro_heading')); ?></h2>
            <p><?php echo htmlspecialchars(content('facilities_intro_text')); ?></p>
        </div>
        <div class="grid-auto facilities-grid">
            <?php foreach ($facility_cards as $card): ?>
            <div class="card reveal">
                <div class="card-icon"><i class="<?php echo htmlspecialchars($card['icon']); ?>"></i></div>
                <h3><?php echo htmlspecialchars($card['title']); ?></h3>
                <p><?php echo htmlspecialchars($card['description']); ?></p>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="text-center" style="margin-top: 40px;">
            <a href="gallery" class="btn btn-primary">See Our Photo Gallery <i class="fas fa-arrow-right"></i></a>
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
