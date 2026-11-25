<?php
require_once 'includes/config.php';
$page_title = 'Notices & Circulars';
$meta_description = 'Official notices, circulars, date sheets, holiday and admission announcements from ' . getSiteName() . '.';

ensureNoticeSchema();
ensureCampusSchema();
$categories = noticeCategories();
$campuses = getActiveCampuses();

$view = ($_GET['view'] ?? '') === 'archive' ? 'archive' : 'current';
$cat = isset($categories[$_GET['category'] ?? '']) ? $_GET['category'] : '';
$campus_id = 0;
foreach ($campuses as $c) {
    if ((string) $c['id'] === (string) ($_GET['campus'] ?? '')) {
        $campus_id = (int) $c['id'];
    }
}
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$page = max(1, (int) ($_GET['page'] ?? 1));
$per_page = 10;

$result = noticeFetch(['view' => $view, 'category' => $cat, 'campus' => $campus_id, 'q' => $q, 'page' => $page, 'per_page' => $per_page]);
$pages = max(1, (int) ceil($result['total'] / $per_page));
if ($page > $pages) {
    $page = $pages;
    $result = noticeFetch(['view' => $view, 'category' => $cat, 'campus' => $campus_id, 'q' => $q, 'page' => $page, 'per_page' => $per_page]);
}

// how many notices each category holds (for the filter chips), within the chosen view and campus
$counts = [];
try {
    $camp_sql = $campus_id ? ' AND (NOT EXISTS (SELECT 1 FROM notice_campuses x WHERE x.notice_id = n.id) OR EXISTS (SELECT 1 FROM notice_campuses y WHERE y.notice_id = n.id AND y.campus_id = ' . (int) $campus_id . '))' : '';
    $view_sql = $view === 'archive' ? noticeArchiveSql('n') . " AND n.status <> 'draft'" : noticeLiveSql('n');
    $res = mysqli_query($conn, "SELECT n.category, COUNT(*) AS c FROM notices n WHERE $view_sql$camp_sql GROUP BY n.category");
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $counts[$r['category']] = (int) $r['c'];
    }
} catch (mysqli_sql_exception $e) {
}
$all_count = array_sum($counts);

/** Link to this page with the current choices, changed by $extra. */
$link = function (array $extra = []) use ($view, $cat, $campus_id, $q) {
    $base = array_filter(['view' => $view === 'archive' ? 'archive' : '', 'category' => $cat, 'campus' => $campus_id ?: '', 'q' => $q], fn($v) => $v !== '' && $v !== null);
    $merged = array_filter(array_merge($base, $extra), fn($v) => $v !== '' && $v !== null);
    return 'notices' . ($merged ? '?' . http_build_query($merged) : '');
};
?>
<?php include 'includes/header.php'; ?>

<?php renderPageHero('images/site/banner-events.jpg', 'Notice Board', $view === 'archive' ? 'Notice Archive' : 'Notices & Circulars', $view === 'archive' ? 'Older notices that have expired or been archived' : 'Official announcements for students and parents', 'Notices'); ?>

<section class="bg-light" id="notice-board">
    <div class="container">

        <div class="notice-toolbar reveal">
            <div class="notice-views" role="tablist" aria-label="Current notices or archive">
                <a href="<?php echo htmlspecialchars($link(['view' => '', 'page' => ''])); ?>" role="tab" aria-selected="<?php echo $view === 'current' ? 'true' : 'false'; ?>" class="<?php echo $view === 'current' ? 'is-active' : ''; ?>"><i class="fas fa-bullhorn" aria-hidden="true"></i> Current notices</a>
                <a href="<?php echo htmlspecialchars($link(['view' => 'archive', 'page' => ''])); ?>" role="tab" aria-selected="<?php echo $view === 'archive' ? 'true' : 'false'; ?>" class="<?php echo $view === 'archive' ? 'is-active' : ''; ?>"><i class="fas fa-box-archive" aria-hidden="true"></i> Archive</a>
            </div>
            <form method="GET" class="notice-search" role="search">
                <?php if ($view === 'archive'): ?><input type="hidden" name="view" value="archive"><?php endif; ?>
                <?php if ($cat !== ''): ?><input type="hidden" name="category" value="<?php echo htmlspecialchars($cat); ?>"><?php endif; ?>
                <?php if (!empty($campuses)): ?>
                <label for="nCampus" class="sr-only">Campus</label>
                <select id="nCampus" name="campus" onchange="this.form.submit()">
                    <option value="">All campuses</option>
                    <?php foreach ($campuses as $c): ?><option value="<?php echo (int) $c['id']; ?>" <?php echo $campus_id === (int) $c['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($c['name']); ?></option><?php endforeach; ?>
                </select>
                <?php endif; ?>
                <label for="nSearch" class="sr-only">Search notices</label>
                <div class="notice-search-box"><i class="fas fa-magnifying-glass" aria-hidden="true"></i><input type="search" id="nSearch" name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="Search notices" maxlength="80"></div>
                <button type="submit" class="btn btn-primary">Search</button>
            </form>
        </div>

        <nav class="notice-cats reveal" aria-label="Notice categories">
            <a href="<?php echo htmlspecialchars($link(['category' => '', 'page' => ''])); ?>" class="<?php echo $cat === '' ? 'is-active' : ''; ?>">All <span><?php echo $all_count; ?></span></a>
            <?php foreach ($categories as $key => $info): if (empty($counts[$key]) && $cat !== $key) continue; ?>
                <a href="<?php echo htmlspecialchars($link(['category' => $key, 'page' => ''])); ?>" class="<?php echo $cat === $key ? 'is-active' : ''; ?>"><?php echo htmlspecialchars($info[0]); ?> <span><?php echo (int) ($counts[$key] ?? 0); ?></span></a>
            <?php endforeach; ?>
        </nav>

        <?php if (!empty($result['rows'])): ?>
        <h2 class="sr-only"><?php echo $view === 'archive' ? 'Archived notices' : 'Notices'; ?></h2>
        <div class="notice-list">
            <?php foreach ($result['rows'] as $n) { renderNoticeCard($n); } ?>
        </div>

        <?php if ($pages > 1): ?>
        <nav class="notice-pager" aria-label="Pages">
            <?php if ($page > 1): ?><a href="<?php echo htmlspecialchars($link(['page' => $page - 1])); ?>">&laquo; Newer</a><?php endif; ?>
            <span>Page <?php echo $page; ?> of <?php echo $pages; ?></span>
            <?php if ($page < $pages): ?><a href="<?php echo htmlspecialchars($link(['page' => $page + 1])); ?>">Older &raquo;</a><?php endif; ?>
        </nav>
        <?php endif; ?>

        <?php else: ?>
            <?php if ($q !== '' || $cat !== '' || $campus_id): ?>
                <?php renderEmptyState('fa-magnifying-glass', 'No notices match your choices', 'Try another category or campus, or clear the search.'); ?>
                <div class="text-center mt-30"><a class="btn btn-outline-dark" href="<?php echo htmlspecialchars($view === 'archive' ? 'notices?view=archive' : 'notices'); ?>">Show all</a></div>
            <?php elseif ($view === 'archive'): ?>
                <?php renderEmptyState('fa-box-archive', 'The archive is empty', 'Notices move here after they expire.'); ?>
            <?php else: ?>
                <?php renderEmptyState('fa-bullhorn', 'No notices right now', 'New notices and circulars will appear here as soon as they are published.'); ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>

<?php include 'includes/footer.php'; ?>
