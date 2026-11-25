<?php
/**
 * Multi-campus directory helpers (campuses.php, campus.php, the home page and AdminCP > Campuses).
 *
 * The campuses table started with a few display columns. The extra columns below (slug, logo,
 * principal, map link...) are added automatically the first time they are needed, so a deployment
 * never breaks because a database script was forgotten. database/module-1-2-campuses.sql holds the
 * same changes for anyone who prefers to run them by hand.
 */

/** column => definition for everything added on top of the original campuses table */
function campusExtraColumns() {
    return [
        'slug'            => 'VARCHAR(120) NULL',
        'city'            => 'VARCHAR(100) NULL',
        'logo_path'       => 'VARCHAR(255) NULL',
        'principal_name'  => 'VARCHAR(150) NULL',
        'principal_title' => 'VARCHAR(150) NULL',
        'principal_photo' => 'VARCHAR(255) NULL',
        'principal_phone' => 'VARCHAR(50) NULL',
        'principal_email' => 'VARCHAR(150) NULL',
        'maps_url'        => 'VARCHAR(500) NULL',
        'website_url'     => 'VARCHAR(255) NULL',
        'timings'         => 'VARCHAR(255) NULL',
        'programs'        => 'TEXT NULL',
        'highlights'      => 'TEXT NULL',
    ];
}

/** Adds any missing campus column and gives every campus a unique address (slug). Safe to call often. */
function ensureCampusSchema() {
    global $conn;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (getSetting('campus_schema_v2', '') === '1') {
        return;
    }
    try {
        $have = [];
        $res = mysqli_query($conn, 'SHOW COLUMNS FROM campuses');
        while ($res && ($col = mysqli_fetch_assoc($res))) {
            $have[$col['Field']] = true;
        }
        foreach (campusExtraColumns() as $name => $definition) {
            if (empty($have[$name])) {
                mysqli_query($conn, "ALTER TABLE campuses ADD COLUMN `$name` $definition");
            }
        }
        $idx = mysqli_query($conn, "SHOW INDEX FROM campuses WHERE Key_name = 'uq_campus_slug'");
        if ($idx && mysqli_num_rows($idx) === 0) {
            mysqli_query($conn, 'ALTER TABLE campuses ADD UNIQUE KEY uq_campus_slug (slug)');
        }
        $rows = mysqli_query($conn, "SELECT id, name FROM campuses WHERE slug IS NULL OR slug = ''");
        while ($rows && ($row = mysqli_fetch_assoc($rows))) {
            $slug = uniqueCampusSlug($row['name'], (int) $row['id']);
            $stmt = mysqli_prepare($conn, 'UPDATE campuses SET slug = ? WHERE id = ?');
            $id = (int) $row['id'];
            mysqli_stmt_bind_param($stmt, 'si', $slug, $id);
            mysqli_stmt_execute($stmt);
        }
        saveSetting('campus_schema_v2', '1');
    } catch (mysqli_sql_exception $e) {
        // the campuses table is missing on this database: the pages simply show "no campuses yet"
    }
}

/** "Main Campus - Lahore" -> "main-campus-lahore" (a unique address for the campus profile page) */
function campusSlugify($text) {
    $text = strtolower(trim((string) $text));
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim($text, '-');
}

/** A slug nobody else uses; $ownId is the campus being saved (its own current slug does not count as taken). */
function uniqueCampusSlug($name, $ownId = 0) {
    global $conn;
    $base = campusSlugify($name);
    if ($base === '') {
        $base = 'campus';
    }
    $slug = $base;
    $n = 2;
    while (true) {
        $stmt = mysqli_prepare($conn, 'SELECT id FROM campuses WHERE slug = ? AND id <> ? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'si', $slug, $ownId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_store_result($stmt);
        $taken = mysqli_stmt_num_rows($stmt) > 0;
        mysqli_stmt_close($stmt);
        if (!$taken) {
            return $slug;
        }
        $slug = $base . '-' . $n++;
    }
}

/** Active campuses in display order (empty list when none, or when the table does not exist). */
function getActiveCampuses() {
    global $conn;
    ensureCampusSchema();
    $list = [];
    try {
        $res = mysqli_query($conn, "SELECT * FROM campuses WHERE status = 'active' ORDER BY display_order ASC, id ASC");
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $list[] = $row;
        }
    } catch (mysqli_sql_exception $e) {
        return [];
    }
    return $list;
}

/** One active campus by its address (slug) or numeric id; null when not found or switched off. */
function getCampusByKey($slug, $id = 0) {
    global $conn;
    ensureCampusSchema();
    try {
        if ($slug !== '') {
            $stmt = mysqli_prepare($conn, "SELECT * FROM campuses WHERE slug = ? AND status = 'active' LIMIT 1");
            mysqli_stmt_bind_param($stmt, 's', $slug);
        } elseif ($id > 0) {
            $stmt = mysqli_prepare($conn, "SELECT * FROM campuses WHERE id = ? AND status = 'active' LIMIT 1");
            mysqli_stmt_bind_param($stmt, 'i', $id);
        } else {
            return null;
        }
        mysqli_stmt_execute($stmt);
        $row = dbFetchOne($stmt);
        mysqli_stmt_close($stmt);
        return $row ?: null;
    } catch (mysqli_sql_exception $e) {
        return null;
    }
}

/** Address of a campus's own profile page. */
function campusUrl($c) {
    return !empty($c['slug']) ? 'campus?slug=' . rawurlencode($c['slug']) : 'campus?id=' . (int) $c['id'];
}

/** Only http(s) links are ever printed, so a saved "javascript:" address can't run anything. */
function campusSafeUrl($url) {
    $url = trim((string) $url);
    return preg_match('#^https?://[^\s<>"\']+$#i', $url) ? $url : '';
}

/** Google Maps link: the saved link when there is one, otherwise a search for the campus name and address. */
function campusDirectionsUrl($c) {
    $saved = campusSafeUrl($c['maps_url'] ?? '');
    if ($saved !== '') {
        return $saved;
    }
    $query = trim(($c['name'] ?? '') . ' ' . ($c['address'] ?? ''));
    return $query === '' ? '' : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($query);
}

/** Embeddable map for the profile page (needs an address; the same embed the Contact page uses). */
function campusMapEmbedUrl($c) {
    $query = trim(($c['name'] ?? '') . ' ' . ($c['address'] ?? ''));
    if (trim((string) ($c['address'] ?? '')) === '') {
        return '';
    }
    return 'https://maps.google.com/maps?width=600&height=400&hl=en&q=' . rawurlencode($query) . '&t=&z=15&ie=UTF8&iwloc=B&output=embed';
}

/** Text typed one item per line -> clean list. */
function campusLines($text) {
    return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $text)), fn($l) => $l !== ''));
}

function campusTelHref($phone) {
    return 'tel:' . preg_replace('/[^0-9+]/', '', (string) $phone);
}

/** Picture for a campus card: photo, else a navy tile with the campus logo or icon. */
function campusCardMedia($c) {
    $name = htmlspecialchars($c['name']);
    if (!empty($c['image_path'])) {
        $thumb = mediaThumb($c['image_path'], 640, 80);
        $dims = $thumb['width'] ? ' width="' . $thumb['width'] . '" height="' . $thumb['height'] . '"' : '';
        // the whole photo is always shown (never cropped); a blurred copy of it fills the space around it
        return '<span class="campus-dir-photo' . (($thumb['width'] && $thumb['height'] && $thumb['width'] / $thumb['height'] >= 0.85) ? ' is-wide' : '') . '" style="--photo: url(&quot;' . htmlspecialchars(rtrim(SITE_URL, '/') . '/' . ltrim($thumb['src'], '/'), ENT_QUOTES) . '&quot;)"><img src="' . htmlspecialchars($thumb['src']) . '"' . $dims . ' alt="' . $name . '" loading="lazy" decoding="async"></span>';
    }
    if (!empty($c['logo_path'])) {
        return '<span class="campus-dir-fallback"><img class="campus-dir-fallback-logo" src="' . htmlspecialchars($c['logo_path']) . '" alt="' . $name . ' logo" loading="lazy"></span>';
    }
    return '<span class="campus-dir-fallback"><i class="fas ' . htmlspecialchars($c['icon'] ?: 'fa-school') . '" aria-hidden="true"></i></span>';
}

/** One campus card for the directory page. */
function renderCampusDirectoryCard($c) {
    $url = campusUrl($c);
    $directions = campusDirectionsUrl($c);
    $site = campusSafeUrl($c['website_url'] ?? '');
    $search = strtolower(($c['name'] ?? '') . ' ' . ($c['city'] ?? '') . ' ' . ($c['address'] ?? '') . ' ' . ($c['tagline'] ?? ''));
    echo '<article class="campus-dir-card reveal" data-city="' . htmlspecialchars(strtolower(trim((string) ($c['city'] ?? '')))) . '" data-search="' . htmlspecialchars($search) . '">';
    echo '<a class="campus-dir-media" href="' . htmlspecialchars($url) . '" tabindex="-1" aria-hidden="true">' . campusCardMedia($c) . '</a>';
    echo '<div class="campus-dir-body">';
    if (!empty($c['logo_path']) && !empty($c['image_path'])) {
        echo '<img class="campus-dir-logo" src="' . htmlspecialchars($c['logo_path']) . '" alt="" loading="lazy">';
    }
    if (!empty($c['city'])) {
        echo '<span class="campus-dir-city"><i class="fas fa-location-dot" aria-hidden="true"></i> ' . htmlspecialchars($c['city']) . '</span>';
    }
    echo '<h3><a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($c['name']) . '</a></h3>';
    if (!empty($c['tagline'])) {
        echo '<p class="campus-dir-tagline">' . htmlspecialchars($c['tagline']) . '</p>';
    }
    if (!empty($c['description'])) {
        $d = trim(preg_replace('/\s+/', ' ', (string) $c['description']));
        echo '<p class="campus-dir-desc">' . htmlspecialchars(mb_strlen($d) > 220 ? rtrim(mb_substr($d, 0, 217)) . '...' : $d) . '</p>';
    }
    echo '<ul class="campus-dir-info">';
    if (!empty($c['address'])) {
        echo '<li><i class="fas fa-map-marker-alt" aria-hidden="true"></i><span>' . htmlspecialchars($c['address']) . '</span></li>';
    }
    if (!empty($c['phone'])) {
        echo '<li><i class="fas fa-phone" aria-hidden="true"></i><a href="' . htmlspecialchars(campusTelHref($c['phone'])) . '">' . htmlspecialchars($c['phone']) . '</a></li>';
    }
    if (!empty($c['email'])) {
        echo '<li><i class="fas fa-envelope" aria-hidden="true"></i><a href="mailto:' . htmlspecialchars($c['email']) . '">' . htmlspecialchars($c['email']) . '</a></li>';
    }
    if (!empty($c['principal_name'])) {
        echo '<li><i class="fas fa-user-tie" aria-hidden="true"></i><span>' . htmlspecialchars($c['principal_name']) . (!empty($c['principal_title']) ? ', ' . htmlspecialchars($c['principal_title']) : '') . '</span></li>';
    }
    echo '</ul>';
    echo '<div class="campus-dir-actions">';
    echo '<a class="btn btn-primary" href="' . htmlspecialchars($url) . '">View Profile <i class="fas fa-arrow-right" aria-hidden="true"></i></a>';
    if ($directions !== '') {
        echo '<a class="btn btn-outline-dark" href="' . htmlspecialchars($directions) . '" target="_blank" rel="noopener"><i class="fas fa-diamond-turn-right" aria-hidden="true"></i> Directions</a>';
    }
    if ($site !== '') {
        echo '<a class="campus-dir-site" href="' . htmlspecialchars($site) . '" target="_blank" rel="noopener" aria-label="Website of ' . htmlspecialchars($c['name']) . '"><i class="fas fa-globe" aria-hidden="true"></i></a>';
    }
    echo '</div></div></article>';
}
