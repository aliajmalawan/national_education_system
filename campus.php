<?php
require_once 'includes/config.php';

// Each campus has its own profile page: campus?slug=main-campus
$campus = getCampusByKey(trim((string) ($_GET['slug'] ?? '')), (int) ($_GET['id'] ?? 0));
if (!$campus) {
    include '404.php';   // unknown or switched-off campus: the normal friendly 404 (sends the 404 status itself)
    exit;
}

$c = $campus;
$programs = campusLines($c['programs'] ?? '');
$highlights = campusLines($c['highlights'] ?? '');
$directions = campusDirectionsUrl($c);
$map_embed = campusMapEmbedUrl($c);
$site_url = campusSafeUrl($c['website_url'] ?? '');
$has_principal = !empty($c['principal_name']);
$hero_image = !empty($c['image_path']) ? $c['image_path'] : content('banner_campuses_image');

$page_title = $c['name'];
$plain_description = trim(preg_replace('/\s+/', ' ', strip_tags((string) $c['description'])));
$meta_description = $plain_description !== ''
    ? (mb_strlen($plain_description) > 155 ? rtrim(mb_substr($plain_description, 0, 152)) . '...' : $plain_description)
    : $c['name'] . ', a campus of ' . getSiteName() . '. Find the address, contact details and directions.';

// One clean address per campus for search engines (the query part identifies the campus)
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$site_root = $scheme . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
$canonical_url = $site_root . '/' . campusUrl($c);

// other campuses for the "explore" strip at the bottom
$others = array_values(array_filter(getActiveCampuses(), fn($o) => (int) $o['id'] !== (int) $c['id']));
$others = array_slice($others, 0, 3);

// search-engine description of this campus
$schema = ['@context' => 'https://schema.org', '@type' => 'School', 'name' => $c['name'], 'url' => $canonical_url,
    'parentOrganization' => ['@type' => 'EducationalOrganization', 'name' => getSiteName(), 'url' => $site_root . '/']];
if (!empty($c['phone'])) { $schema['telephone'] = $c['phone']; }
if (!empty($c['email'])) { $schema['email'] = $c['email']; }
if (!empty($c['address'])) { $schema['address'] = ['@type' => 'PostalAddress', 'streetAddress' => $c['address'], 'addressLocality' => $c['city'] ?: '']; }
if (!empty($c['image_path'])) { $schema['image'] = $site_root . '/' . $c['image_path']; }
?>
<?php include 'includes/header.php'; ?>

<!-- Campus header -->
<section class="page-hero">
    <?php $hero_webp = webpBackground($hero_image); ?>
    <div class="page-hero-bg campus-hero-bg" style="background-image: url('<?php echo htmlspecialchars($hero_image); ?>');<?php echo $hero_webp !== '' ? ' background-image: ' . $hero_webp . ';' : ''; ?>"></div>
    <div class="container"><div class="page-hero-content">
        <script type="application/ld+json"><?php echo json_encode([
            '@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $site_root . '/'],
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Campuses', 'item' => $site_root . '/campuses'],
                ['@type' => 'ListItem', 'position' => 3, 'name' => $c['name'], 'item' => $canonical_url],
            ]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?></script>
        <script type="application/ld+json"><?php echo json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?></script>
        <nav class="breadcrumb" aria-label="Breadcrumb"><a href="./"><i class="fas fa-house" aria-hidden="true"></i> Home</a>
            <i class="fas fa-chevron-right" aria-hidden="true"></i><a href="campuses">Campuses</a>
            <i class="fas fa-chevron-right" aria-hidden="true"></i><span aria-current="page"><?php echo htmlspecialchars($c['name']); ?></span></nav>
        <?php if (!empty($c['city'])): ?><span class="eyebrow on-dark"><i class="fas fa-location-dot" aria-hidden="true"></i> <?php echo htmlspecialchars($c['city']); ?></span><?php endif; ?>
        <h1><?php echo htmlspecialchars($c['name']); ?></h1>
        <span class="page-hero-line" aria-hidden="true"></span>
        <?php if (!empty($c['tagline'])): ?><p><?php echo htmlspecialchars($c['tagline']); ?></p><?php endif; ?>
    </div></div>
</section>

<section class="bg-light campus-profile">
    <div class="container">
        <div class="campus-profile-grid">

            <!-- Main column -->
            <div class="campus-profile-main">
                <?php if (trim((string) $c['description']) !== ''): ?>
                <article class="campus-panel reveal">
                    <h2>About this campus</h2>
                    <p class="campus-about"><?php echo nl2br(htmlspecialchars($c['description'])); ?></p>
                </article>
                <?php endif; ?>

                <?php if (!empty($programs)): ?>
                <article class="campus-panel reveal">
                    <h2>Programs offered</h2>
                    <ul class="campus-tags">
                        <?php foreach ($programs as $item): ?><li><i class="fas fa-graduation-cap" aria-hidden="true"></i> <?php echo htmlspecialchars($item); ?></li><?php endforeach; ?>
                    </ul>
                </article>
                <?php endif; ?>

                <?php if (!empty($highlights)): ?>
                <article class="campus-panel reveal">
                    <h2>Campus highlights</h2>
                    <ul class="campus-highlights">
                        <?php foreach ($highlights as $item): ?><li><i class="fas fa-circle-check" aria-hidden="true"></i> <span><?php echo htmlspecialchars($item); ?></span></li><?php endforeach; ?>
                    </ul>
                </article>
                <?php endif; ?>

                <?php if ($map_embed !== ''): ?>
                <article class="campus-panel reveal">
                    <h2>Location</h2>
                    <div class="campus-map">
                        <iframe title="Map showing <?php echo htmlspecialchars($c['name']); ?>" src="<?php echo htmlspecialchars($map_embed); ?>" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen></iframe>
                    </div>
                    <?php if ($directions !== ''): ?>
                    <a class="btn btn-outline-dark mt-20" href="<?php echo htmlspecialchars($directions); ?>" target="_blank" rel="noopener"><i class="fas fa-diamond-turn-right" aria-hidden="true"></i> Get directions on Google Maps</a>
                    <?php endif; ?>
                </article>
                <?php endif; ?>
            </div>

            <!-- Sidebar -->
            <aside class="campus-profile-side" aria-label="Campus contact details">
                <div class="campus-panel campus-contact reveal">
                    <?php if (!empty($c['logo_path'])): ?>
                        <img class="campus-contact-logo" src="<?php echo htmlspecialchars($c['logo_path']); ?>" alt="<?php echo htmlspecialchars($c['name']); ?> logo">
                    <?php endif; ?>
                    <h2>Contact &amp; location</h2>
                    <ul class="campus-facts">
                        <?php if (!empty($c['address'])): ?><li><i class="fas fa-map-marker-alt" aria-hidden="true"></i><span><strong>Address</strong><?php echo nl2br(htmlspecialchars($c['address'])); ?></span></li><?php endif; ?>
                        <?php if (!empty($c['phone'])): ?><li><i class="fas fa-phone" aria-hidden="true"></i><span><strong>Phone</strong><a href="<?php echo htmlspecialchars(campusTelHref($c['phone'])); ?>"><?php echo htmlspecialchars($c['phone']); ?></a></span></li><?php endif; ?>
                        <?php if (!empty($c['email'])): ?><li><i class="fas fa-envelope" aria-hidden="true"></i><span><strong>Email</strong><a href="mailto:<?php echo htmlspecialchars($c['email']); ?>"><?php echo htmlspecialchars($c['email']); ?></a></span></li><?php endif; ?>
                        <?php if (!empty($c['timings'])): ?><li><i class="fas fa-clock" aria-hidden="true"></i><span><strong>Timings</strong><?php echo htmlspecialchars($c['timings']); ?></span></li><?php endif; ?>
                        <?php if ($site_url !== ''): ?><li><i class="fas fa-globe" aria-hidden="true"></i><span><strong>Website</strong><a href="<?php echo htmlspecialchars($site_url); ?>" target="_blank" rel="noopener"><?php echo htmlspecialchars(preg_replace('#^https?://(www\.)?#i', '', rtrim($site_url, '/'))); ?></a></span></li><?php endif; ?>
                    </ul>
                    <div class="campus-side-actions">
                        <?php if ($directions !== ''): ?><a class="btn btn-primary" href="<?php echo htmlspecialchars($directions); ?>" target="_blank" rel="noopener"><i class="fas fa-diamond-turn-right" aria-hidden="true"></i> Get Directions</a><?php endif; ?>
                        <a class="btn btn-secondary" href="admission?campus=<?php echo rawurlencode((string) $c['slug']); ?>">Apply Now</a>
                        <a class="btn btn-outline-dark" href="contact">Contact Admissions</a>
                    </div>
                </div>

                <?php if ($has_principal): ?>
                <div class="campus-panel campus-head reveal">
                    <h2>Campus head</h2>
                    <div class="campus-head-card">
                        <?php if (!empty($c['principal_photo'])): ?>
                            <img src="<?php echo htmlspecialchars($c['principal_photo']); ?>" alt="<?php echo htmlspecialchars($c['principal_name']); ?>" loading="lazy">
                        <?php else: ?>
                            <span class="campus-head-fallback"><i class="fas fa-user-tie" aria-hidden="true"></i></span>
                        <?php endif; ?>
                        <div>
                            <strong><?php echo htmlspecialchars($c['principal_name']); ?></strong>
                            <?php if (!empty($c['principal_title'])): ?><span><?php echo htmlspecialchars($c['principal_title']); ?></span><?php endif; ?>
                            <?php if (!empty($c['principal_phone'])): ?><a href="<?php echo htmlspecialchars(campusTelHref($c['principal_phone'])); ?>"><i class="fas fa-phone" aria-hidden="true"></i> <?php echo htmlspecialchars($c['principal_phone']); ?></a><?php endif; ?>
                            <?php if (!empty($c['principal_email'])): ?><a href="mailto:<?php echo htmlspecialchars($c['principal_email']); ?>"><i class="fas fa-envelope" aria-hidden="true"></i> <?php echo htmlspecialchars($c['principal_email']); ?></a><?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </aside>
        </div>
    </div>
</section>

<?php $campus_news = getPublicNews(3, (int) $c['id']); ?>
<?php if (!empty($campus_news)): ?>
<section>
    <div class="container">
        <div class="section-header reveal">
            <span class="eyebrow">Announcements</span>
            <h2>News from <?php echo htmlspecialchars($c['name']); ?></h2>
        </div>
        <div class="card-grid update-grid">
            <?php foreach ($campus_news as $post) { $post['campus_name'] = ''; renderUpdateCard('news', $post); } ?>
        </div>
        <div class="text-center mt-30"><a href="events?campus=<?php echo htmlspecialchars(urlencode($c['slug'])); ?>#news-list" class="btn btn-outline-dark">All news of this campus</a></div>
    </div>
</section>
<?php endif; ?>

<?php if (!empty($others)): ?>
<section>
    <div class="container">
        <div class="section-header reveal">
            <span class="eyebrow">More campuses</span>
            <h2>Explore our other campuses</h2>
        </div>
        <div class="campus-dir-grid campus-dir-grid-compact">
            <?php foreach ($others as $o) { renderCampusDirectoryCard($o); } ?>
        </div>
        <div class="text-center mt-30"><a href="campuses" class="btn btn-outline-dark">View all campuses</a></div>
    </div>
</section>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>
