<?php
require_once '../includes/config.php';
require_once __DIR__ . '/includes/admin_guard.php';   // login check, idle timeout, CSRF protection
require_once __DIR__ . '/includes/image_guide.php';
require_once '../includes/image_helper.php';

if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}

ensureCampusSchema();
ensureOperationsSchema();
ensureNewsCampusSchema();

$scoped = adminIsScoped();                      // a Campus Administrator only ever works with their own campus's news
$message = '';

// the campuses this account may publish for
$campus_rows = [];
$cres = mysqli_query($conn, 'SELECT id, name FROM campuses WHERE 1=1' . adminScopeSql('id') . ' ORDER BY display_order ASC, id ASC');
while ($cres && ($cr = mysqli_fetch_assoc($cres))) {
    $campus_rows[(int) $cr['id']] = $cr['name'];
}

// Handle delete
if (isset($_GET['action']) && $_GET['action'] == 'delete' && isset($_GET['id'])) {
    $id = intval($_GET['id']);

    $stmt = mysqli_prepare($conn, 'SELECT image FROM news WHERE id = ?' . adminScopeSql('campus_id'));
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $img_row = dbFetchOne($stmt);
    mysqli_stmt_close($stmt);
    if (!$img_row) {
        $message = 'Error: that announcement is not one you can change.';
    } else {
        if (!empty($img_row['image']) && file_exists('../' . $img_row['image'])) {
            unlink('../' . $img_row['image']);
        }
        $del = mysqli_prepare($conn, 'DELETE FROM news WHERE id = ?' . adminScopeSql('campus_id'));
        mysqli_stmt_bind_param($del, 'i', $id);
        if (mysqli_stmt_execute($del)) {
            $message = "News deleted successfully!";
        }
    }
}

// Handle add/edit
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $title = trim((string) ($_POST['title'] ?? ''));
    $content = trim((string) ($_POST['content'] ?? ''));
    $author = trim((string) ($_POST['author'] ?? ''));
    $status = ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
    $edit_id_post = (int) ($_POST['news_id'] ?? 0);

    // which campus is this announcement for? (a Campus Administrator's choice is always their own campus, whatever the form says)
    $campus_raw = (string) ($_POST['campus_id'] ?? '');
    $campus_post = $scoped ? adminCampusId() : ($campus_raw === '0' ? 0 : (ctype_digit($campus_raw) ? (int) $campus_raw : -1));   // an empty choice is not "all campuses"
    $campus_err = '';
    if ($campus_post === 0 && !$scoped) {
        $campus_value = null;                       // whole school
    } elseif ($campus_post > 0 && isset($campus_rows[$campus_post])) {
        $campus_value = $campus_post;
    } else {
        $campus_value = null;
        $campus_err = 'Please choose the campus this announcement is for.';
    }

    $existing_news = null;
    if ($edit_id_post) {
        $stmt = mysqli_prepare($conn, 'SELECT id, image FROM news WHERE id = ?' . adminScopeSql('campus_id'));
        mysqli_stmt_bind_param($stmt, 'i', $edit_id_post);
        mysqli_stmt_execute($stmt);
        $existing_news = dbFetchOne($stmt);
        mysqli_stmt_close($stmt);
    }

    if ($campus_err !== '') {
        $message = 'Error: ' . $campus_err;
    } elseif ($title === '' || $content === '') {
        $message = 'Error: please fill in the title and the content.';
    } elseif ($edit_id_post && !$existing_news) {
        $message = 'Error: that announcement is not one you can change.';
    } else {
        // Handle image upload
        $image_path = '';
        $image_savings = '';
        if (isset($_FILES['image']) && $_FILES['image']['error'] == 0) {
            $upload_dir = '../uploads/news/';

            // Create directory if not exists
            if (!file_exists($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }

            $file_extension = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
            $allowed_extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

            if (in_array($file_extension, $allowed_extensions)) {
                $base_filename = time() . '_' . uniqid();
                $new_filename = compressUploadedPhotoAsJpeg($_FILES['image']['tmp_name'], $upload_dir, $base_filename, 1600, 85);

                if ($new_filename) {
                    $target_file = $upload_dir . $new_filename;
                    $image_path = 'uploads/news/' . $new_filename;
                    $image_savings = describeCompressionSavings($_FILES['image']['tmp_name'], $target_file);
                }
            }
        }

        if ($edit_id_post) {
            // Update
            if ($image_path) {
                if (!empty($existing_news['image']) && file_exists('../' . $existing_news['image'])) {
                    unlink('../' . $existing_news['image']);
                }
                $stmt = mysqli_prepare($conn, 'UPDATE news SET title=?, content=?, author=?, image=?, status=?, campus_id=? WHERE id=?' . adminScopeSql('campus_id'));
                mysqli_stmt_bind_param($stmt, 'sssssii', $title, $content, $author, $image_path, $status, $campus_value, $edit_id_post);
            } else {
                $stmt = mysqli_prepare($conn, 'UPDATE news SET title=?, content=?, author=?, status=?, campus_id=? WHERE id=?' . adminScopeSql('campus_id'));
                mysqli_stmt_bind_param($stmt, 'ssssii', $title, $content, $author, $status, $campus_value, $edit_id_post);
            }
        } else {
            // Insert
            $stmt = mysqli_prepare($conn, 'INSERT INTO news (title, content, author, image, status, campus_id) VALUES (?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($stmt, 'sssssi', $title, $content, $author, $image_path, $status, $campus_value);
        }

        if (mysqli_stmt_execute($stmt)) {
            $for = $campus_value === null ? 'all campuses' : $campus_rows[$campus_value];
            $message = "News saved successfully for " . htmlspecialchars($for) . "!" . ($image_savings ? " Image compressed{$image_savings}." : "");
        } else {
            $message = "Error saving news.";
        }
    }
}

// Fetch news for editing
$edit_news = null;
if (isset($_GET['edit'])) {
    $edit_id = intval($_GET['edit']);
    $result = mysqli_query($conn, "SELECT * FROM news WHERE id = $edit_id" . adminScopeSql('campus_id'));
    $edit_news = mysqli_fetch_assoc($result);
}

// Fetch news (filtered by campus on request; a Campus Administrator only ever gets their own campus)
$f_campus = $scoped ? (string) adminCampusId() : (string) ($_GET['campus'] ?? '');
$news_where = '1=1' . adminScopeSql('n.campus_id');
if (!$scoped && $f_campus === 'all') {
    $news_where .= ' AND n.campus_id IS NULL';
} elseif (!$scoped && ctype_digit($f_campus) && (int) $f_campus > 0) {
    $news_where .= ' AND n.campus_id = ' . (int) $f_campus;
}
$news = mysqli_query($conn, "SELECT n.*, c.name AS campus_name FROM news n LEFT JOIN campuses c ON c.id = n.campus_id WHERE $news_where ORDER BY n.created_at DESC");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>Manage News & Announcements - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
</head>
<body style="background: var(--bg-light);">
<div class="admin-shell">
<?php $active_page = 'manage_news.php'; include 'includes/sidebar.php'; ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="main-content" role="main">
    <div class="container" style="padding: 30px 20px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 30px; flex-wrap: wrap; gap: 15px;">
            <div class="admin-topbar-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-expanded="false" aria-controls="adminSidebar"><i class="fas fa-bars"></i></button>
                <h1 style="color: var(--primary-color); margin:0;"><i class="fas fa-newspaper"></i> Manage News & Announcements</h1>
            </div>
        </div>

        <?php if ($message): ?>
            <div style="background: <?php echo strpos($message, 'Error') !== false ? 'var(--error-bg)' : 'var(--success-bg)'; ?>; color: <?php echo strpos($message, 'Error') !== false ? 'var(--error-text)' : 'var(--success-text)'; ?>; padding: 15px; border-radius: 8px; margin-bottom: 20px;">
                <?php echo $message; ?>
            </div>
        <?php endif; ?>

        <!-- Add/Edit Form -->
        <div class="card" style="margin-bottom: 30px;">
            <h2 style="color: var(--primary-color); margin-bottom: 20px;"><?php echo $edit_news ? 'Edit News' : 'Add New News/Announcement'; ?></h2>
            <form method="POST" enctype="multipart/form-data">
                <?php if ($edit_news): ?>
                    <input type="hidden" name="news_id" value="<?php echo $edit_news['id']; ?>">
                <?php endif; ?>

                <div class="form-group">
                    <label for="news_campus">Campus *</label>
                    <?php if ($scoped): ?>
                        <input type="text" id="news_campus" value="<?php echo htmlspecialchars(reset($campus_rows) ?: ''); ?>" disabled>
                        <small style="color: var(--text-light); display: block; margin-top: 6px;">Your announcements are published for your own campus only.</small>
                    <?php else: ?>
                        <?php $sel_campus = $edit_news ? (string) ($edit_news['campus_id'] === null ? '0' : $edit_news['campus_id']) : (string) ($_POST['campus_id'] ?? ''); ?>
                        <select id="news_campus" name="campus_id" required>
                            <option value="">-- Choose the campus --</option>
                            <?php foreach ($campus_rows as $cid => $cname): ?>
                                <option value="<?php echo (int) $cid; ?>" <?php echo $sel_campus === (string) $cid ? 'selected' : ''; ?>><?php echo htmlspecialchars($cname); ?></option>
                            <?php endforeach; ?>
                            <option value="0" <?php echo $sel_campus === '0' ? 'selected' : ''; ?>>All campuses (whole school)</option>
                        </select>
                        <small style="color: var(--text-light); display: block; margin-top: 6px;">The announcement is shown for the campus you choose only. Choose "All campuses" for news that concerns the whole school.</small>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label>Title *</label>
                    <input type="text" name="title" required value="<?php echo $edit_news ? htmlspecialchars($edit_news['title']) : ''; ?>" placeholder="e.g., Admissions Open for Session 2024">
                </div>

                <div class="form-group">
                    <label>Content *</label>
                    <textarea name="content" required rows="8" placeholder="Write the full news content here..."><?php echo $edit_news ? htmlspecialchars($edit_news['content']) : ''; ?></textarea>
                </div>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
                    <div class="form-group">
                        <label>Author</label>
                        <input type="text" name="author" value="<?php echo $edit_news ? htmlspecialchars($edit_news['author']) : 'Admin'; ?>" placeholder="e.g., Admin, Principal">
                    </div>

                    <div class="form-group">
                        <label>Status</label>
                        <select name="status">
                            <option value="active" <?php echo ($edit_news && $edit_news['status'] == 'active') ? 'selected' : ''; ?>>Active (Published)</option>
                            <option value="inactive" <?php echo ($edit_news && $edit_news['status'] == 'inactive') ? 'selected' : ''; ?>>Inactive (Draft)</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label>Featured Image (Optional)</label>
                    <input type="file" name="image" accept="image/*">
                    <?php echo imageSizeGuide(1200, 750, 800, 500, 'News card, wide 16:10'); ?>
                    <small style="color: var(--primary-color); font-size: 12px; display: block; margin-top: 6px;"><i class="fas fa-compress-alt"></i> Images are automatically compressed on upload.</small>
                    <?php if ($edit_news && !empty($edit_news['image'])): ?>
                        <div style="margin-top: 10px;">
                            <img src="../<?php echo htmlspecialchars($edit_news['image']); ?>" alt="Current Image" style="max-width: 300px; border-radius: 8px; box-shadow: var(--shadow);">
                            <p style="margin-top: 5px; font-size: 13px; color: var(--text-light);">Current image (upload new to replace)</p>
                        </div>
                    <?php endif; ?>
                </div>

                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save"></i> <?php echo $edit_news ? 'Update News' : 'Publish News'; ?>
                </button>
                <?php if ($edit_news): ?>
                    <a href="manage_news.php" class="btn btn-primary" style="background: var(--text-light); margin-left: 10px;">Cancel</a>
                <?php endif; ?>
            </form>
        </div>

        <!-- News List -->
        <div class="card" style="overflow-x: auto;">
            <h2 style="color: var(--primary-color); margin-bottom: 20px;">All News & Announcements</h2>
            <?php if (!$scoped): ?>
            <form method="GET" style="display: flex; gap: 12px; align-items: end; flex-wrap: wrap; margin-bottom: 18px;">
                <div style="min-width: 240px;">
                    <label for="news_filter" style="display: block; font-weight: 600; margin-bottom: 6px;">Show announcements of</label>
                    <select id="news_filter" name="campus" onchange="this.form.submit()" style="width: 100%;">
                        <option value="">Every campus</option>
                        <?php foreach ($campus_rows as $cid => $cname): ?>
                            <option value="<?php echo (int) $cid; ?>" <?php echo $f_campus === (string) $cid ? 'selected' : ''; ?>><?php echo htmlspecialchars($cname); ?></option>
                        <?php endforeach; ?>
                        <option value="all" <?php echo $f_campus === 'all' ? 'selected' : ''; ?>>All campuses (whole school)</option>
                    </select>
                </div>
                <noscript><button type="submit" class="btn btn-primary">Show</button></noscript>
            </form>
            <?php endif; ?>
            <table style="width: 100%; border-collapse: collapse;">
                <thead>
                    <tr style="background: var(--primary-color); color: white;">
                        <th style="padding: 15px; text-align: left;">ID</th>
                        <th style="padding: 15px; text-align: left;">Image</th>
                        <th style="padding: 15px; text-align: left;">Title</th>
                        <th style="padding: 15px; text-align: left;">Campus</th>
                        <th style="padding: 15px; text-align: left;">Author</th>
                        <th style="padding: 15px; text-align: left;">Date</th>
                        <th style="padding: 15px; text-align: left;">Status</th>
                        <th style="padding: 15px; text-align: left;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    if ($news && mysqli_num_rows($news) > 0) {
                        while ($item = mysqli_fetch_assoc($news)) {
                            echo '<tr style="border-bottom: 1px solid var(--border);">';
                            echo '<td style="padding: 15px;">#' . $item['id'] . '</td>';
                            echo '<td style="padding: 15px;">';
                            if (!empty($item['image'])) {
                                echo '<img src="../' . htmlspecialchars($item['image']) . '" alt="News" style="width: 60px; height: 60px; object-fit: cover; border-radius: 8px;">';
                            } else {
                                echo '<div style="width: 60px; height: 60px; background: var(--bg-light); border-radius: 8px; display: flex; align-items: center; justify-content: center;"><i class="fas fa-newspaper" style="color: var(--text-light);"></i></div>';
                            }
                            echo '</td>';
                            echo '<td style="padding: 15px;"><strong>' . htmlspecialchars($item['title']) . '</strong><br><small style="color: var(--text-light);">' . substr(htmlspecialchars($item['content']), 0, 60) . '...</small></td>';
                            echo '<td style="padding: 15px;">' . ($item['campus_id'] === null ? '<span style="background: var(--light-blue); color: var(--navy); padding: 4px 10px; border-radius: 8px; font-size: 12px; font-weight: 600;">All campuses</span>' : '<span style="background: var(--navy); color: #fff; padding: 4px 10px; border-radius: 8px; font-size: 12px; font-weight: 600;">' . htmlspecialchars((string) $item['campus_name']) . '</span>') . '</td>';
                            echo '<td style="padding: 15px;">' . htmlspecialchars($item['author']) . '</td>';
                            echo '<td style="padding: 15px;">' . date('M d, Y', strtotime($item['created_at'])) . '</td>';
                            echo '<td style="padding: 15px;"><span style="background: ' . ($item['status'] == 'active' ? 'var(--success)' : 'var(--accent)') . '; color: white; padding: 5px 12px; border-radius: 20px; font-size: 12px;">' . ($item['status'] == 'active' ? 'Published' : 'Draft') . '</span></td>';
                            echo '<td style="padding: 15px;">';
                            echo '<a href="?edit=' . $item['id'] . '" class="btn btn-primary" style="padding: 5px 10px; font-size: 12px; margin-right: 5px;">Edit</a>';
                            echo '<a href="?action=delete&id=' . $item['id'] . '" class="btn btn-primary" style="padding: 5px 10px; font-size: 12px; background: var(--error);" onclick="return confirm(\'Delete this news?\')">Delete</a>';
                            echo '</td>';
                            echo '</tr>';
                        }
                    } else {
                        echo '<tr><td colspan="8" style="padding: 30px; text-align: center; color: var(--text-light);">No news yet</td></tr>';
                    }
                    ?>
                </tbody>
            </table>
        </div>
    </div>
    </div>
</div>
<script src="assets/admin.js?v=<?php echo assetVersion('AdminCP/assets/admin.js'); ?>"></script>
</body>
</html>
