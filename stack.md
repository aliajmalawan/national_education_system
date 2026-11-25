# stack.md
- PHP 8.2 (procedural), MariaDB 10.4, Apache with mod_rewrite (clean URLs), XAMPP locally, cPanel deploy (.cpanel.yml copies listed folders only).
- Front end: one stylesheet `css/style.css`, one script `js/main.js`, Font Awesome from CDN, Google Fonts (Poppins, Inter). No build step, no framework.
- Admin panel: `AdminCP/` with its own `assets/admin.css`.
- Test tooling (outside the project): puppeteer-core + Chrome headless, axe-core, scripts in the session scratchpad.
- Framework note: plain HTML/CSS/JS, so the upgrade is done in `css/style.css` and `js/main.js` with PHP templates changed only where markup is needed.
