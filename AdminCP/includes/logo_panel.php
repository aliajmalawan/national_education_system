<?php
/**
 * Logo & Favicon panel, shown as a tab of AdminCP > Page Content (manage_content.php?tab=logo).
 * The logo is stored on the active theme; the favicon and phone/app icons are rebuilt from it automatically.
 */
require_once __DIR__ . '/../../includes/image_helper.php';

const DEFAULT_LOGO = 'images/nes-logo.png';

/** Handles a POST of this panel. Returns [message, 'success'|'error', notes]. */
function logoPanelHandle() {
    $message = '';
    $message_type = 'success';
    $upload_notes = [];
    if (!empty($_POST['reset_favicon'])) {
        if (resetSiteFavicon()) {
            $message = 'The browser-tab icon now follows the school logo again.';
        } else {
            $message = 'Could not rebuild the icon from the logo.';
            $message_type = 'error';
        }
    } elseif (isset($_FILES['favicon_file'])) {
        $path = saveFaviconUpload($_FILES['favicon_file']);
        if ($path === null) {
            $message = 'Please choose an icon file first.';
            $message_type = 'error';
        } elseif ($path === false) {
            $message = 'Use a PNG, JPG or WebP image up to 8 MB.';
            $message_type = 'error';
        } elseif (setSiteFavicon($path)) {
            $message = 'Browser-tab icon updated (favicon, iPhone and Android icons).';
        } else {
            $message = 'The icon was uploaded but could not be saved. Please try again.';
            $message_type = 'error';
        }
    } elseif (!empty($_POST['reset_logo'])) {
        if (setSiteLogo(DEFAULT_LOGO)) {
            $message = 'The default logo has been restored.';
        } else {
            $message = 'Could not restore the default logo.';
            $message_type = 'error';
        }
    } else {
        $path = saveLogoUpload($_FILES['logo_file'] ?? null);
        if ($path === null) {
            $message = 'Please choose a logo file first.';
            $message_type = 'error';
        } elseif ($path === false) {
            $message = 'Use a PNG, JPG or WebP image up to 8 MB.';
            $message_type = 'error';
        } elseif (setSiteLogo($path)) {
            $message = 'Logo updated. It now shows in the header, footer, admin panel and emails.' . (trim((string) getSetting('favicon_source')) === '' ? ' The browser-tab icon was rebuilt from it too.' : '');
        } else {
            $message = 'The logo was uploaded but could not be saved. Please try again.';
            $message_type = 'error';
        }
    }
    return [$message, $message_type, $upload_notes];
}

/** The page styles of this panel. */
function logoPanelStyles() {
    ?>
    <style>
        .logo-previews { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; margin-bottom: 8px; }
        .logo-preview { border-radius: 14px; border: 1px solid var(--border); padding: 22px; text-align: center; }
        .logo-preview.on-light { background: var(--white); }
        .logo-preview.on-dark { background: var(--primary); }
        .logo-preview img { background: transparent; max-width: 100%; max-height: 120px; width: auto; height: auto; object-fit: contain; }
        .logo-preview small { display: block; margin-top: 12px; font-size: 12px; color: var(--muted); }
        .logo-preview.on-dark small { color: rgba(255, 255, 255, .75); }
        .logo-tips { margin: 0; padding-left: 20px; color: var(--text-light); font-size: 14px; line-height: 1.8; }
        .logo-actions { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin-top: 18px; }
    </style>
    <?php
}

/** The cards of this panel. */
function logoPanelRender() {
    $custom_favicon = trim((string) getSetting('favicon_source')) !== '';
    $fav_ver = max(@filemtime(__DIR__ . '/../../images/icons/favicon-32.png') ?: 0, 1);
    $current_logo = getLogoPath();
    $logo_file = __DIR__ . '/../../' . $current_logo;
    $logo_size = is_file($logo_file) ? @getimagesize($logo_file) : false;
    $is_default = ($current_logo === DEFAULT_LOGO);
    $bust = is_file($logo_file) ? filemtime($logo_file) : time();
    ?>
        <p style="margin: 0 0 18px;">
            <a href="#favicon" class="btn btn-primary" style="padding: 10px 22px;"><i class="fas fa-arrow-down"></i> Jump to Favicon (browser-tab icon)</a>
        </p>

        <div class="card" style="margin-bottom: 24px;">
            <h2 style="color: var(--primary-color); margin-bottom: 6px;">Current logo</h2>
            <p style="color: var(--text-light); margin-bottom: 18px;">
                <?php echo $is_default ? 'The default National Education System logo is in use.' : 'A custom logo is in use.'; ?>
                <?php if ($logo_size): ?>Size: <?php echo (int) $logo_size[0]; ?> &times; <?php echo (int) $logo_size[1]; ?> px.<?php endif; ?>
            </p>
            <div class="logo-previews">
                <div class="logo-preview on-light">
                    <img src="../<?php echo htmlspecialchars($current_logo); ?>?v=<?php echo $bust; ?>" alt="Current school logo on a light background">
                    <small>On a light background (header)</small>
                </div>
                <div class="logo-preview on-dark">
                    <img src="../<?php echo htmlspecialchars($current_logo); ?>?v=<?php echo $bust; ?>" alt="Current school logo on a dark purple background">
                    <small>On a dark background (footer)</small>
                </div>
            </div>
        </div>

        <div class="card" style="margin-bottom: 24px;">
            <h2 style="color: var(--primary-color); margin-bottom: 16px;">Change logo</h2>
            <form method="POST" enctype="multipart/form-data">
                <div class="form-group">
                    <label for="logo_file">Choose the new logo (PNG, JPG or WebP, up to 8 MB)</label>
                    <input type="file" id="logo_file" name="logo_file" accept="image/png,image/jpeg,image/webp" required>
                </div>
                <div id="logoPreviewWrap" style="display: none; margin: 14px 0;">
                    <p style="font-size: 13px; color: var(--text-light); margin-bottom: 8px;">Preview of the file you chose:</p>
                    <img id="logoPreviewImg" alt="Preview of the chosen logo" style="max-width: 200px; max-height: 120px; border: 1px solid var(--border); border-radius: 10px; padding: 8px; background: #fff;">
                </div>
                <div class="logo-actions">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-upload"></i> Upload and use this logo</button>
                </div>
            </form>

            <?php if (!$is_default): ?>
            <form method="POST" style="margin-top: 14px;" onsubmit="return confirm('Go back to the default National Education System logo?');">
                <input type="hidden" name="reset_logo" value="1">
                <button type="submit" class="btn btn-primary" style="background: var(--text-light);"><i class="fas fa-rotate-left"></i> Restore the default logo</button>
            </form>
            <?php endif; ?>
        </div>

        <div class="card" id="favicon" style="margin-bottom: 24px; scroll-margin-top: 20px;">
            <h2 style="color: var(--primary-color); margin-bottom: 6px;">Favicon (browser-tab icon)</h2>
            <p style="color: var(--text-light); margin-bottom: 18px;">
                The small icon shown on the browser tab, in bookmarks and on a phone's home screen.
                <?php echo $custom_favicon ? 'A separate icon is in use.' : 'It is built from the school logo automatically.'; ?>
            </p>
            <div class="logo-previews" style="margin-bottom: 18px;">
                <div class="logo-preview on-light">
                    <img src="../images/icons/favicon-32.png?v=<?php echo $fav_ver; ?>" alt="Current favicon" width="32" height="32" style="width: 32px; height: 32px;">
                    <small>Browser tab (32 px)</small>
                </div>
                <div class="logo-preview on-light">
                    <img src="../images/icons/icon-192.png?v=<?php echo $fav_ver; ?>" alt="Current phone icon" width="96" height="96" style="width: 96px; height: 96px;">
                    <small>Phone home screen</small>
                </div>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <div class="form-group">
                    <label for="favicon_file">Choose a new icon (PNG, JPG or WebP, up to 8 MB; a square image, at least 192 &times; 192 px, works best)</label>
                    <input type="file" id="favicon_file" name="favicon_file" accept="image/png,image/jpeg,image/webp" required>
                </div>
                <div class="logo-actions">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-upload"></i> Upload and use this icon</button>
                </div>
            </form>
            <?php if ($custom_favicon): ?>
            <form method="POST" style="margin-top: 14px;" onsubmit="return confirm('Build the icon from the school logo again?');">
                <input type="hidden" name="reset_favicon" value="1">
                <button type="submit" class="btn btn-primary" style="background: var(--text-light);"><i class="fas fa-rotate-left"></i> Use the school logo as the icon</button>
            </form>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2 style="color: var(--primary-color); margin-bottom: 12px;">Tips for a sharp logo</h2>
            <ul class="logo-tips">
                <li>Use a <strong>PNG with a transparent background</strong> if you can. A round or square logo around 500 &times; 500 px or larger looks best.</li>
                <li>The logo is never stretched or cropped. A wide logo simply shows wider in the header.</li>
                <li>Unless you choose a separate icon above, the favicon and the iPhone and Android home-screen icons are rebuilt from the logo automatically.</li>
                <li>If you do not see the change straight away, refresh the page with Ctrl + F5. Browsers keep icons for a while.</li>
            </ul>
        </div>
    <script>
// Show the chosen file before uploading
document.getElementById('logo_file').addEventListener('change', function () {
    var f = this.files && this.files[0];
    var wrap = document.getElementById('logoPreviewWrap');
    if (!f) { wrap.style.display = 'none'; return; }
    var img = document.getElementById('logoPreviewImg');
    img.src = URL.createObjectURL(f);
    wrap.style.display = 'block';
});
    </script>
    <?php
}
