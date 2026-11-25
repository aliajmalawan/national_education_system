<?php
require_once 'includes/config.php';
$page_title = content('seo_campuses_title');
$meta_description = content('seo_campuses_description');

// Every active campus; the Super Admin manages them under AdminCP > Campuses
$campuses_list = getActiveCampuses();
$campus_count = count($campuses_list);
$campus_cities = [];
foreach ($campuses_list as $c0) {
    $city0 = trim((string) ($c0['city'] ?? ''));
    if ($city0 !== '') { $campus_cities[strtolower($city0)] = $city0; }
}
$campus_heads = 0;
foreach ($campuses_list as $c0) { if (!empty($c0['principal_name'])) { $campus_heads++; } }
?>
<?php include 'includes/header.php'; ?>

<!-- Page Header -->
<?php renderPageBanner('campuses'); ?>

<?php if ($campus_count > 1): ?>
<!-- At a glance (counts come from the campus list, nothing is typed in by hand) -->
<section class="campus-glance-wrap" aria-label="Our campuses at a glance">
    <div class="container">
        <ul class="campus-glance reveal">
            <li><span class="campus-glance-icon"><i class="fas fa-school" aria-hidden="true"></i></span><span><strong><?php echo $campus_count; ?></strong> Campuses</span></li>
            <li><span class="campus-glance-icon"><i class="fas fa-city" aria-hidden="true"></i></span><span><strong><?php echo count($campus_cities); ?></strong> <?php echo count($campus_cities) === 1 ? 'City' : 'Cities'; ?></span></li>
            <li><span class="campus-glance-icon"><i class="fas fa-user-tie" aria-hidden="true"></i></span><span><strong><?php echo $campus_heads; ?></strong> Dedicated campus heads</span></li>
            <li class="campus-glance-cta"><a href="admission" class="btn btn-secondary">Apply Online <i class="fas fa-arrow-right" aria-hidden="true"></i></a></li>
        </ul>
    </div>
</section>
<?php endif; ?>

<section class="bg-light campus-directory-section" id="campus-directory">
    <div class="container">
        <?php if ($campus_count > 0): ?>
        <div class="section-header reveal">
            <span class="eyebrow"><?php echo htmlspecialchars(content('home_campuses_eyebrow')); ?></span>
            <h2><?php echo $campus_count === 1 ? 'Our Campus' : 'Our ' . $campus_count . ' Campuses'; ?></h2>
            <p><?php echo htmlspecialchars(content('home_campuses_subtitle')); ?></p>
        </div>

        <?php if ($campus_count > 3): ?>
        <div class="campus-toolbar reveal">
            <?php if (count($campus_cities) > 1): ?>
            <div class="campus-filters" role="group" aria-label="Filter campuses by city">
                <button type="button" class="campus-chip is-active" data-city="" aria-pressed="true">All campuses <span><?php echo $campus_count; ?></span></button>
                <?php foreach ($campus_cities as $key => $city): $n = 0; foreach ($campuses_list as $c0) { if (strtolower(trim((string) ($c0['city'] ?? ''))) === $key) { $n++; } } ?>
                <button type="button" class="campus-chip" data-city="<?php echo htmlspecialchars($key); ?>" aria-pressed="false"><?php echo htmlspecialchars($city); ?> <span><?php echo $n; ?></span></button>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="campus-search">
                <label for="campusSearch" class="sr-only">Search campuses by name, city or address</label>
                <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" id="campusSearch" placeholder="Search by campus name, city or address" autocomplete="off">
            </div>
        </div>
        <?php endif; ?>

        <div class="campus-dir-grid<?php echo $campus_count === 4 ? ' campus-dir-grid--four' : ''; ?>" id="campusGrid">
            <?php foreach ($campuses_list as $c) { renderCampusDirectoryCard($c); } ?>
        </div>
        <p class="campus-no-match" id="campusNoMatch" hidden>No campus matches your search. Try a different name or city.</p>
        <?php else: ?>
            <?php renderEmptyState('fa-school', 'Campus details are coming soon', 'Please check back shortly, or contact us for the address and details of our campuses.'); ?>
            <div class="text-center mt-30"><a href="contact" class="btn btn-primary">Contact Us</a></div>
        <?php endif; ?>
    </div>
</section>

<!-- CTA -->
<section>
    <div class="container">
        <div class="cta-banner reveal">
            <h2><?php echo htmlspecialchars(content('campuses_cta_heading')); ?></h2>
            <p><?php echo htmlspecialchars(content('campuses_cta_text')); ?></p>
            <div class="btn-group" style="justify-content: center;">
                <a href="admission" class="btn btn-secondary">Apply Now</a>
                <a href="contact" class="btn btn-outline">Contact Us</a>
            </div>
        </div>
    </div>
</section>

<?php include 'includes/footer.php'; ?>
