<?php
require_once '../includes/config.php';
require_once __DIR__ . '/includes/admin_guard.php';   // login check, idle timeout, CSRF protection
require_once '../includes/image_helper.php';

if (!isset($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}
// Creating, activating, deactivating and deleting campuses is for the Super Admin. Admins and the campus's own
// administrator can update campus details (a campus administrator only their own campus). Moderators have no access.
requireAdminRole(['super_admin', 'admin', 'campus_admin']);
$is_super = adminRole() === 'super_admin';
$scoped = adminIsScoped();
ensureCampusSchema();

const CAMPUS_UPLOAD_DIR = '../uploads/campuses/';
const CAMPUS_MAX_UPLOAD = 8388608;   // 8 MB

$message = '';
$message_ok = true;

/** Deletes an uploaded campus file and the copies the site made from it (WebP twin, thumbnails). Only inside uploads/campuses/. */
function removeCampusFile($relPath) {
    $relPath = (string) $relPath;
    if ($relPath === '' || strpos($relPath, 'uploads/campuses/') !== 0 || strpos($relPath, '..') !== false) {
        return;
    }
    $full = '../' . $relPath;
    $stem = pathinfo($full, PATHINFO_FILENAME);
    $dir = dirname($full);
    $doomed = array_merge([$full, $dir . '/' . $stem . '.webp'], glob($dir . '/thumbs/' . $stem . '-w*.webp') ?: []);
    foreach ($doomed as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

/**
 * Saves one uploaded image (field name in $_FILES). $kind: 'photo' (JPEG, up to 1600px), 'logo' (keeps
 * transparency, up to 700px) or 'person' (JPEG, up to 800px). Returns ['path' => 'uploads/campuses/x.jpg'],
 * ['none' => true] when nothing was chosen, or ['error' => 'text'].
 */
function saveCampusUpload($field, $kind) {
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) {
        return ['none' => true];
    }
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        return ['error' => 'An image could not be uploaded. Please try a smaller file.'];
    }
    if ($f['size'] > CAMPUS_MAX_UPLOAD) {
        return ['error' => 'An image is larger than 8 MB.'];
    }
    $info = @getimagesize($f['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        return ['error' => 'Please upload JPG, PNG or WebP images only.'];
    }
    $base = 'campus_' . $kind . '_' . time() . '_' . bin2hex(random_bytes(4));
    if ($kind === 'logo') {
        $name = compressUploadedImageKeepFormat($f['tmp_name'], CAMPUS_UPLOAD_DIR, $base, 700, 88);
    } else {
        $name = compressUploadedPhotoAsJpeg($f['tmp_name'], CAMPUS_UPLOAD_DIR, $base, $kind === 'person' ? 800 : 1600, 85);
    }
    return $name ? ['path' => 'uploads/campuses/' . $name] : ['error' => 'An image could not be processed.'];
}

// Switch a campus on or off (the link carries the CSRF token automatically)
if (isset($_GET['toggle'])) {
    if (!$is_super) {
        adminDeny('Only the Super Admin can activate or deactivate a campus.');
    }
    $id = (int) $_GET['toggle'];
    $stmt = mysqli_prepare($conn, "UPDATE campuses SET status = IF(status = 'active', 'inactive', 'active') WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $message = 'Campus status updated. Inactive campuses disappear from the website but are kept here.';
}

// Delete a campus and its images
if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
    if (!$is_super) {
        adminDeny('Only the Super Admin can delete a campus.');
    }
    $id = (int) $_GET['id'];
    $deps = campusDependencies($id);
    if ($deps) {
        $message = 'This campus cannot be deleted because it still has ' . implode(', ', $deps) . '. Deactivate it instead, or move those records first.';
        $message_ok = false;
    } elseif (($stmt = mysqli_prepare($conn, 'SELECT image_path, logo_path, principal_photo FROM campuses WHERE id = ?'))
        && mysqli_stmt_bind_param($stmt, 'i', $id) && mysqli_stmt_execute($stmt) && ($old = dbFetchOne($stmt))) {
        $del = mysqli_prepare($conn, 'DELETE FROM campuses WHERE id = ?');
        mysqli_stmt_bind_param($del, 'i', $id);
        if (mysqli_stmt_execute($del)) {
            removeCampusFile($old['image_path']);
            removeCampusFile($old['logo_path']);
            removeCampusFile($old['principal_photo']);
            $message = 'Campus deleted.';
        }
    }
}

// Add / edit
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $campus_id = (int) ($_POST['campus_id'] ?? 0);
    if ($scoped) {
        $campus_id = adminCampusId();   // a campus account can only ever save its own campus, whatever the form says
    } elseif ($campus_id === 0 && !$is_super) {
        adminDeny('Only the Super Admin can create a campus.');
    }
    $name = trim((string) ($_POST['name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $principal_email = trim((string) ($_POST['principal_email'] ?? ''));
    $maps_url = trim((string) ($_POST['maps_url'] ?? ''));
    $website_url = trim((string) ($_POST['website_url'] ?? ''));

    if ($name === '') {
        $message = 'Please enter the campus name.'; $message_ok = false;
    } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = 'The campus email address is not valid.'; $message_ok = false;
    } elseif ($principal_email !== '' && !filter_var($principal_email, FILTER_VALIDATE_EMAIL)) {
        $message = 'The campus head email address is not valid.'; $message_ok = false;
    } elseif (($maps_url !== '' && campusSafeUrl($maps_url) === '') || ($website_url !== '' && campusSafeUrl($website_url) === '')) {
        $message = 'Website and map links must start with http:// or https://'; $message_ok = false;
    }

    if ($message_ok && $name !== '') {
        // images: keep the current one unless a new file was chosen (or "remove" was ticked)
        $current = ['image_path' => null, 'logo_path' => null, 'principal_photo' => null, 'slug' => ''];
        if ($campus_id) {
            $stmt = mysqli_prepare($conn, 'SELECT image_path, logo_path, principal_photo, slug, status, display_order FROM campuses WHERE id = ?');
            mysqli_stmt_bind_param($stmt, 'i', $campus_id);
            mysqli_stmt_execute($stmt);
            $current = dbFetchOne($stmt) ?: $current;
        }
        $paths = [];
        foreach (['image_path' => ['image', 'photo', 'remove_image'], 'logo_path' => ['logo', 'logo', 'remove_logo'], 'principal_photo' => ['principal_photo_file', 'person', 'remove_principal_photo']] as $col => [$field, $kind, $remove]) {
            $paths[$col] = $current[$col];
            $up = saveCampusUpload($field, $kind);
            if (isset($up['error'])) {
                $message = $up['error']; $message_ok = false; break;
            }
            if (isset($up['path'])) {
                removeCampusFile($current[$col]);
                $paths[$col] = $up['path'];
            } elseif (!empty($_POST[$remove])) {
                removeCampusFile($current[$col]);
                $paths[$col] = null;
            }
        }
    }

    if ($message_ok && $name !== '') {
        $slug_source = trim((string) ($_POST['slug'] ?? '')) !== '' ? $_POST['slug'] : $name;
        $slug = uniqueCampusSlug($slug_source, $campus_id);
        $tagline = trim((string) ($_POST['tagline'] ?? ''));
        $city = trim((string) ($_POST['city'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $timings = trim((string) ($_POST['timings'] ?? ''));
        $principal_name = trim((string) ($_POST['principal_name'] ?? ''));
        $principal_title = trim((string) ($_POST['principal_title'] ?? ''));
        $principal_phone = trim((string) ($_POST['principal_phone'] ?? ''));
        $programs = trim((string) ($_POST['programs'] ?? ''));
        $highlights = trim((string) ($_POST['highlights'] ?? ''));
        $icon = trim((string) ($_POST['icon'] ?? ''));
        $display_order = (int) ($_POST['display_order'] ?? 0);
        $status = ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        $img = $paths['image_path']; $logo = $paths['logo_path']; $pphoto = $paths['principal_photo'];
        if ($campus_id && !$is_super) {
            // status and order are decided by the Super Admin; a campus account keeps its page address too
            $status = $current['status'] ?? $status;
            $display_order = (int) ($current['display_order'] ?? $display_order);
            if ($scoped && !empty($current['slug'])) {
                $slug = $current['slug'];
            }
        }

        if ($campus_id) {
            $stmt = mysqli_prepare($conn, 'UPDATE campuses SET name=?, slug=?, tagline=?, city=?, description=?, address=?, phone=?, email=?, website_url=?, maps_url=?, timings=?, principal_name=?, principal_title=?, principal_phone=?, principal_email=?, programs=?, highlights=?, icon=?, display_order=?, status=?, image_path=?, logo_path=?, principal_photo=? WHERE id=?');
            mysqli_stmt_bind_param($stmt, 'ssssssssssssssssssissssi', $name, $slug, $tagline, $city, $description, $address, $phone, $email, $website_url, $maps_url, $timings, $principal_name, $principal_title, $principal_phone, $principal_email, $programs, $highlights, $icon, $display_order, $status, $img, $logo, $pphoto, $campus_id);
        } else {
            $stmt = mysqli_prepare($conn, 'INSERT INTO campuses (name, slug, tagline, city, description, address, phone, email, website_url, maps_url, timings, principal_name, principal_title, principal_phone, principal_email, programs, highlights, icon, display_order, status, image_path, logo_path, principal_photo) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            mysqli_stmt_bind_param($stmt, 'ssssssssssssssssssissss', $name, $slug, $tagline, $city, $description, $address, $phone, $email, $website_url, $maps_url, $timings, $principal_name, $principal_title, $principal_phone, $principal_email, $programs, $highlights, $icon, $display_order, $status, $img, $logo, $pphoto);
        }
        if (mysqli_stmt_execute($stmt)) {
            $message = 'Campus saved. Its page is: ' . campusUrl(['slug' => $slug, 'id' => $campus_id]);
            $_GET['edit'] = null;
        } else {
            $message = 'The campus could not be saved.'; $message_ok = false;
        }
    }
}

// Campus being edited
$edit_campus = null;
if (!empty($_GET['edit'])) {
    $stmt = mysqli_prepare($conn, 'SELECT * FROM campuses WHERE id = ?' . adminScopeSql('id'));
    $edit_id = (int) $_GET['edit'];
    mysqli_stmt_bind_param($stmt, 'i', $edit_id);
    mysqli_stmt_execute($stmt);
    $edit_campus = dbFetchOne($stmt) ?: null;
}
// keep what was typed when a save failed validation
$form = $edit_campus ?: [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$message_ok) {
    $form = array_merge($form, array_map(fn($v) => is_string($v) ? $v : '', $_POST));
}
$v = fn($key) => htmlspecialchars((string) ($form[$key] ?? ''));

$campuses = mysqli_query($conn, 'SELECT * FROM campuses WHERE 1=1' . adminScopeSql('id') . ' ORDER BY display_order ASC, id ASC');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <title>Manage Campuses - Admin Panel</title>
    <link rel="stylesheet" href="../css/style.css?v=<?php echo assetVersion('css/style.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/admin.css?v=<?php echo assetVersion('AdminCP/assets/admin.css'); ?>">
    <style>
        .cm-section { border-top: 1px solid var(--border-color); margin-top: 8px; padding-top: 18px; }
        .cm-section > h3 { font-size: 15px; color: var(--primary-color); margin: 0 0 14px; }
        .cm-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .cm-hint { display: block; margin-top: 5px; font-size: 12px; color: var(--text-light); }
        .cm-size-guide { padding: 8px 10px; border-radius: 6px; background: #E6F4FF; color: #0B2A4A; line-height: 1.5; }
        .cm-size-guide i { color: #00679E; }
        .cm-size-guide.is-warn { background: #FFF4E5; color: #7A4B00; }
        .cm-size-guide.is-bad { background: #FDECEA; color: #A32A24; }
        .cm-thumb { width: 64px; height: 64px; object-fit: cover; border-radius: 8px; border: 1px solid var(--border-color); background: #fff; }
        .cm-current { display: flex; align-items: center; gap: 12px; margin-top: 8px; font-size: 13px; color: var(--text-light); }
        .cm-pill { display: inline-block; padding: 4px 12px; border-radius: 8px; font-size: 12px; font-weight: 600; color: #fff; text-decoration: none; }
        .cm-actions { display: flex; flex-wrap: wrap; gap: 6px; }
        .cm-actions .btn { padding: 6px 12px; font-size: 12px; }
        @media (max-width: 760px) { .cm-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body style="background: var(--bg-light);">
<div class="admin-shell">
<?php $active_page = 'manage_campuses.php'; include 'includes/sidebar.php'; ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="main-content" role="main">
    <div class="container" style="padding: 30px 20px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 30px; flex-wrap: wrap; gap: 15px;">
            <div class="admin-topbar-left">
                <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu" aria-expanded="false" aria-controls="adminSidebar"><i class="fas fa-bars"></i></button>
                <h1 style="color: var(--primary-color); margin:0;">Manage Campuses</h1>
            </div>
            <a href="../campuses" target="_blank" rel="noopener" class="btn btn-outline-dark"><i class="fas fa-up-right-from-square"></i> View public directory</a>
        </div>

        <?php if ($message): ?>
            <div role="status" style="background: <?php echo $message_ok ? 'var(--success-bg)' : 'var(--error-bg)'; ?>; color: <?php echo $message_ok ? 'var(--success-text)' : 'var(--error-text)'; ?>; padding: 15px; border-radius: 8px; margin-bottom: 20px;">
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>

        <!-- Add/Edit Form -->
        <?php if ($is_super || $edit_campus): ?>
        <div class="card" style="margin-bottom: 30px;">
            <h2 style="color: var(--primary-color); margin-bottom: 20px;"><?php echo $edit_campus ? 'Edit Campus: ' . htmlspecialchars($edit_campus['name']) : 'Add New Campus'; ?></h2>
            <form method="POST" enctype="multipart/form-data" id="campusForm">
                <?php if ($edit_campus): ?><input type="hidden" name="campus_id" value="<?php echo (int) $edit_campus['id']; ?>"><?php endif; ?>

                <div class="cm-grid">
                    <div class="form-group">
                        <label for="f_name">Campus name *</label>
                        <input type="text" id="f_name" name="name" required maxlength="150" placeholder="e.g., National Education System - Main Campus" value="<?php echo $v('name'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="f_tagline">Short tagline</label>
                        <input type="text" id="f_tagline" name="tagline" maxlength="200" placeholder="e.g., Play Group to Matric" value="<?php echo $v('tagline'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="f_city">City</label>
                        <input type="text" id="f_city" name="city" maxlength="100" placeholder="e.g., Lahore" value="<?php echo $v('city'); ?>">
                    </div>
                    <?php if (!$scoped): ?>
                    <div class="form-group">
                        <label for="f_slug">Page address (optional)</label>
                        <input type="text" id="f_slug" name="slug" maxlength="120" placeholder="made from the name automatically" value="<?php echo $v('slug'); ?>">
                        <small class="cm-hint">The campus page will be <strong>campus?slug=<?php echo $edit_campus && !empty($edit_campus['slug']) ? htmlspecialchars($edit_campus['slug']) : 'your-address'; ?></strong>. Changing it changes the page's web address.</small>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="form-group">
                    <label for="f_desc">About this campus</label>
                    <textarea id="f_desc" name="description" rows="4" placeholder="A short introduction to this campus"><?php echo $v('description'); ?></textarea>
                </div>

                <div class="cm-section">
                    <h3><i class="fas fa-location-dot"></i> Address and contact</h3>
                    <div class="form-group">
                        <label for="f_address">Complete address</label>
                        <textarea id="f_address" name="address" rows="2" placeholder="Street, area, city"><?php echo $v('address'); ?></textarea>
                    </div>
                    <div class="cm-grid">
                        <div class="form-group"><label for="f_phone">Contact number</label><input type="text" id="f_phone" name="phone" maxlength="50" value="<?php echo $v('phone'); ?>"></div>
                        <div class="form-group"><label for="f_email">Email address</label><input type="email" id="f_email" name="email" maxlength="150" value="<?php echo $v('email'); ?>"></div>
                        <div class="form-group"><label for="f_web">Campus website or contact link</label><input type="url" id="f_web" name="website_url" maxlength="255" placeholder="https://" value="<?php echo $v('website_url'); ?>"></div>
                        <div class="form-group"><label for="f_timings">Office timings</label><input type="text" id="f_timings" name="timings" maxlength="255" placeholder="e.g., Mon - Sat: 8:00 AM - 5:00 PM" value="<?php echo $v('timings'); ?>"></div>
                    </div>
                    <div class="form-group">
                        <label for="f_maps">Google Maps link (optional)</label>
                        <input type="url" id="f_maps" name="maps_url" maxlength="500" placeholder="https://maps.app.goo.gl/..." value="<?php echo $v('maps_url'); ?>">
                        <small class="cm-hint">Open the campus in Google Maps, press Share, and paste the link here. If left empty, directions are searched from the name and address.</small>
                    </div>
                </div>

                <div class="cm-section">
                    <h3><i class="fas fa-user-tie"></i> Campus principal or head (optional)</h3>
                    <div class="cm-grid">
                        <div class="form-group"><label for="f_pn">Name</label><input type="text" id="f_pn" name="principal_name" maxlength="150" value="<?php echo $v('principal_name'); ?>"></div>
                        <div class="form-group"><label for="f_pt">Title</label><input type="text" id="f_pt" name="principal_title" maxlength="150" placeholder="e.g., Campus Principal" value="<?php echo $v('principal_title'); ?>"></div>
                        <div class="form-group"><label for="f_pp">Phone</label><input type="text" id="f_pp" name="principal_phone" maxlength="50" value="<?php echo $v('principal_phone'); ?>"></div>
                        <div class="form-group"><label for="f_pe">Email</label><input type="email" id="f_pe" name="principal_email" maxlength="150" value="<?php echo $v('principal_email'); ?>"></div>
                    </div>
                    <div class="form-group">
                        <label for="f_pph">Photo</label>
                        <input type="file" id="f_pph" name="principal_photo_file" accept=".jpg,.jpeg,.png,.webp" data-min-w="400" data-min-h="400" data-hint="f_pph_hint">
                        <small class="cm-hint cm-size-guide" id="f_pph_hint"><i class="fas fa-ruler-combined"></i> <strong>Recommended size: 600 &times; 600 px</strong> (square, face centred). Minimum 400 &times; 400 px. JPG, PNG or WebP, up to <?php echo CAMPUS_MAX_UPLOAD / 1048576; ?> MB.</small>
                        <?php if ($edit_campus && !empty($edit_campus['principal_photo'])): ?>
                            <div class="cm-current"><img class="cm-thumb" src="../<?php echo htmlspecialchars($edit_campus['principal_photo']); ?>" alt=""> <label style="margin:0;"><input type="checkbox" name="remove_principal_photo" value="1"> Remove this photo</label></div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="cm-section">
                    <h3><i class="fas fa-circle-info"></i> Campus-specific information</h3>
                    <div class="cm-grid">
                        <div class="form-group">
                            <label for="f_prog">Programs offered (one per line)</label>
                            <textarea id="f_prog" name="programs" rows="5" placeholder="One program or class range per line"><?php echo $v('programs'); ?></textarea>
                        </div>
                        <div class="form-group">
                            <label for="f_high">Highlights and facilities (one per line)</label>
                            <textarea id="f_high" name="highlights" rows="5" placeholder="One highlight per line"><?php echo $v('highlights'); ?></textarea>
                        </div>
                    </div>
                </div>

                <div class="cm-section">
                    <h3><i class="fas fa-images"></i> Pictures</h3>
                    <div class="cm-grid">
                        <div class="form-group">
                            <label for="f_img">Campus photo</label>
                            <input type="file" id="f_img" name="image" accept=".jpg,.jpeg,.png,.webp" data-min-w="800" data-min-h="600" data-hint="f_img_hint">
                            <small class="cm-hint cm-size-guide" id="f_img_hint"><i class="fas fa-ruler-combined"></i> <strong>Recommended size: 1200 &times; 900 px</strong> (landscape, 4:3). Minimum 800 &times; 600 px. JPG, PNG or WebP, up to <?php echo CAMPUS_MAX_UPLOAD / 1048576; ?> MB. The whole photo is always shown; larger photos are resized and compressed automatically.</small>
                            <?php if ($edit_campus && !empty($edit_campus['image_path'])): ?>
                                <div class="cm-current"><img class="cm-thumb" src="../<?php echo htmlspecialchars($edit_campus['image_path']); ?>" alt=""> <label style="margin:0;"><input type="checkbox" name="remove_image" value="1"> Remove this photo</label></div>
                            <?php endif; ?>
                        </div>
                        <div class="form-group">
                            <label for="f_logo">Campus logo (optional)</label>
                            <input type="file" id="f_logo" name="logo" accept=".jpg,.jpeg,.png,.webp" data-min-w="200" data-min-h="200" data-hint="f_logo_hint">
                            <small class="cm-hint cm-size-guide" id="f_logo_hint"><i class="fas fa-ruler-combined"></i> <strong>Recommended size: 500 &times; 500 px</strong> (square). Minimum 200 &times; 200 px. PNG with a transparent background keeps its quality. Up to <?php echo CAMPUS_MAX_UPLOAD / 1048576; ?> MB. Shown on the campus card and beside the contact details.</small>
                            <?php if ($edit_campus && !empty($edit_campus['logo_path'])): ?>
                                <div class="cm-current"><img class="cm-thumb" src="../<?php echo htmlspecialchars($edit_campus['logo_path']); ?>" alt=""> <label style="margin:0;"><input type="checkbox" name="remove_logo" value="1"> Remove this logo</label></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="f_icon">Icon when there is no photo (Font Awesome class)</label>
                        <input type="text" id="f_icon" name="icon" maxlength="50" placeholder="e.g., fa-school" value="<?php echo $v('icon'); ?>">
                    </div>
                </div>

                <?php if ($is_super): ?>
                <div class="cm-section">
                    <h3><i class="fas fa-toggle-on"></i> Publishing</h3>
                    <div class="cm-grid">
                        <div class="form-group"><label for="f_order">Display order (smaller shows first)</label><input type="number" id="f_order" name="display_order" value="<?php echo (int) ($form['display_order'] ?? 0); ?>"></div>
                        <div class="form-group">
                            <label for="f_status">Status</label>
                            <select id="f_status" name="status">
                                <option value="active" <?php echo (($form['status'] ?? 'active') === 'active') ? 'selected' : ''; ?>>Active (visible on the website)</option>
                                <option value="inactive" <?php echo (($form['status'] ?? '') === 'inactive') ? 'selected' : ''; ?>>Inactive (hidden, kept here)</option>
                            </select>
                        </div>
                    </div>
                </div>

                <?php endif; ?>

                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> <?php echo $edit_campus ? 'Update Campus' : 'Add Campus'; ?></button>
                <?php if ($edit_campus): ?><a href="manage_campuses.php" class="btn btn-primary" style="background: var(--text-light); margin-left: 10px;">Cancel</a><?php endif; ?>
            </form>
        </div>
        <?php endif; ?>

        <!-- Campuses List -->
        <div class="card" style="overflow-x: auto;">
            <h2 style="color: var(--primary-color); margin-bottom: 20px;">All Campuses</h2>
            <table style="width: 100%; border-collapse: collapse;">
                <thead>
                    <tr style="background: var(--primary-color); color: white;">
                        <th style="padding: 15px; text-align: left;">Picture</th>
                        <th style="padding: 15px; text-align: left;">Campus</th>
                        <th style="padding: 15px; text-align: left;">Contact</th>
                        <th style="padding: 15px; text-align: left;">Status</th>
                        <th style="padding: 15px; text-align: left;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($campuses && mysqli_num_rows($campuses) > 0): while ($campus = mysqli_fetch_assoc($campuses)): $on = $campus['status'] === 'active'; ?>
                    <tr style="border-bottom: 1px solid var(--border);">
                        <td style="padding: 15px;">
                            <?php $thumb = $campus['image_path'] ?: $campus['logo_path']; if (!empty($thumb)): ?>
                                <img class="cm-thumb" src="../<?php echo htmlspecialchars($thumb); ?>" alt="">
                            <?php else: ?>
                                <div class="cm-thumb" style="display:flex;align-items:center;justify-content:center;color:var(--text-light);"><i class="fas <?php echo htmlspecialchars($campus['icon'] ?: 'fa-school'); ?>"></i></div>
                            <?php endif; ?>
                        </td>
                        <td style="padding: 15px;"><strong><?php echo htmlspecialchars($campus['name']); ?></strong><br><small style="color: var(--text-light);"><?php echo htmlspecialchars(trim(($campus['city'] ?? '') . ($campus['tagline'] ? ' · ' . $campus['tagline'] : ''), ' ·')); ?></small></td>
                        <td style="padding: 15px; font-size: 13px;"><?php echo htmlspecialchars($campus['phone'] ?? ''); ?><br><?php echo htmlspecialchars($campus['email'] ?? ''); ?></td>
                        <td style="padding: 15px;"><span class="cm-pill" style="background: <?php echo $on ? 'var(--success)' : 'var(--error)'; ?>;"><?php echo $on ? 'Active' : 'Inactive'; ?></span></td>
                        <td style="padding: 15px;">
                            <div class="cm-actions">
                                <a href="?edit=<?php echo (int) $campus['id']; ?>" class="btn btn-primary">Edit</a>
                                <?php if ($on): ?><a href="../<?php echo htmlspecialchars(campusUrl($campus)); ?>" target="_blank" rel="noopener" class="btn btn-outline-dark">View</a><?php endif; ?>
                                <?php if ($is_super): ?><a href="?toggle=<?php echo (int) $campus['id']; ?>" class="btn btn-outline-dark"><?php echo $on ? 'Deactivate' : 'Activate'; ?></a><?php endif; ?>
                                <?php if ($is_super): ?><a href="?action=delete&id=<?php echo (int) $campus['id']; ?>" class="btn btn-primary" style="background: var(--error);" onclick="return confirm('Delete this campus and its pictures? This cannot be undone. (To hide it instead, use Deactivate.)')">Delete</a><?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endwhile; else: ?>
                    <tr><td colspan="5" style="padding: 30px; text-align: center; color: var(--text-light);">No campuses yet. Add the first one above.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    </div>
</div>
<script src="assets/admin.js?v=<?php echo assetVersion('AdminCP/assets/admin.js'); ?>"></script>
<script>
// Tell the admin straight away if a chosen picture is too big or too small (the server checks again on save)
(function () {
    var MAX = <?php echo (int) CAMPUS_MAX_UPLOAD; ?>;
    document.querySelectorAll('input[type=file][data-hint]').forEach(function (input) {
        var hint = document.getElementById(input.dataset.hint);
        if (!hint) return;
        var original = hint.innerHTML;
        input.addEventListener('change', function () {
            hint.classList.remove('is-warn', 'is-bad');
            hint.innerHTML = original;
            var f = input.files && input.files[0];
            if (!f) return;
            if (f.size > MAX) {
                hint.classList.add('is-bad');
                hint.innerHTML = '<i class="fas fa-circle-exclamation"></i> This file is ' + (f.size / 1048576).toFixed(1) + ' MB. The limit is ' + (MAX / 1048576) + ' MB, so it will not be saved. Please choose a smaller picture.';
                input.value = '';
                return;
            }
            var url = URL.createObjectURL(f), img = new Image();
            img.onload = function () {
                URL.revokeObjectURL(url);
                var w = img.naturalWidth, h = img.naturalHeight, minW = +input.dataset.minW, minH = +input.dataset.minH;
                if (w < minW || h < minH) {
                    hint.classList.add('is-warn');
                    hint.innerHTML = '<i class="fas fa-triangle-exclamation"></i> This picture is ' + w + ' &times; ' + h + ' px, smaller than the ' + minW + ' &times; ' + minH + ' px minimum. It will be saved but may look blurry.' ;
                } else {
                    hint.innerHTML = '<i class="fas fa-circle-check"></i> ' + w + ' &times; ' + h + ' px, ' + (f.size / 1048576).toFixed(1) + ' MB: good.';
                }
            };
            img.src = url;
        });
    });
})();
</script>
</body>
</html>
