// AdminCP - Shared sidebar toggle behaviour (mobile drawer)
(function() {
    document.addEventListener('DOMContentLoaded', function() {
        const sidebar = document.getElementById('adminSidebar');
        const backdrop = document.getElementById('sidebarBackdrop');
        const openBtn = document.getElementById('sidebarToggle');
        const closeBtn = document.getElementById('sidebarClose');

        if (!sidebar || !backdrop) return;

        function openSidebar() {
            sidebar.classList.add('is-open');
            backdrop.classList.add('is-open');
            if (openBtn) openBtn.setAttribute('aria-expanded', 'true');
        }

        function closeSidebar() {
            sidebar.classList.remove('is-open');
            backdrop.classList.remove('is-open');
            if (openBtn) openBtn.setAttribute('aria-expanded', 'false');
        }

        if (openBtn) openBtn.addEventListener('click', openSidebar);
        if (closeBtn) closeBtn.addEventListener('click', closeSidebar);
        backdrop.addEventListener('click', closeSidebar);
    });
})();

// Ticking "Remove this photo" fades the preview so it's clear the image will go
document.addEventListener('change', function (e) {
    if (!e.target.matches('.remove-image input[type="checkbox"]')) return;
    var group = e.target.closest('.form-group');
    var preview = group && group.querySelector('img');
    if (preview) preview.style.opacity = e.target.checked ? '0.3' : '1';
});

// Every control gets a name that assistive technology can read (labels, icon-only links, picture alternatives).
// Written for the older admin screens whose fields are laid out without <label for>; newer screens already have them.
(function () {
    function text(el) { return (el && el.textContent || '').replace(/\s+/g, ' ').trim(); }
    function humanize(name) { return (name || '').replace(/\[\]$/, '').replace(/[_-]+/g, ' ').replace(/^./, function (c) { return c.toUpperCase(); }); }
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.main-content input, .main-content select, .main-content textarea').forEach(function (el) {
            if (el.type === 'hidden' || el.type === 'submit' || el.type === 'button' || el.type === 'image') return;
            if (el.getAttribute('aria-label') || el.getAttribute('aria-labelledby') || el.title) return;
            if (el.id && document.querySelector('label[for="' + el.id.replace(/"/g, '\\"') + '"]')) return;
            if (el.closest('label')) return;
            var group = el.closest('.form-group, .ad-field, td, .field');
            var label = group && group.querySelector('label');
            var name = text(label) || el.getAttribute('placeholder') || humanize(el.getAttribute('name'));
            if (name) el.setAttribute('aria-label', name.replace(/\s*\*$/, ''));
        });
        var icons = { 'fa-trash': 'Delete', 'fa-trash-alt': 'Delete', 'fa-edit': 'Edit', 'fa-pen': 'Edit', 'fa-pen-to-square': 'Edit', 'fa-eye': 'View', 'fa-check': 'Approve', 'fa-times': 'Remove', 'fa-xmark': 'Remove', 'fa-star': 'Rating' };
        document.querySelectorAll('.main-content a, .main-content button').forEach(function (el) {
            if (text(el) || el.getAttribute('aria-label') || el.title) return;
            var i = el.querySelector('i[class*="fa-"]');
            if (!i) return;
            var cls = (i.className.match(/fa-[a-z-]+/g) || []).find(function (c) { return icons[c]; });
            if (cls) el.setAttribute('aria-label', icons[cls]);
        });
        document.querySelectorAll('.main-content img:not([alt])').forEach(function (img) {
            var group = img.closest('.form-group, .card, tr, .ad-panel, div');
            img.setAttribute('alt', text(group && group.querySelector('h3, h4, strong, label')) || 'Uploaded picture');
        });
    });
})();

// Tell the admin straight away if a chosen picture is smaller than the screen needs (the server still checks on save).
(function () {
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.size-guide').forEach(function (guide) {
            var group = guide.parentElement;
            var input = guide.previousElementSibling && guide.previousElementSibling.matches('input[type=file]') ? guide.previousElementSibling : null;
            if (!input) { var all = group.querySelectorAll('input[type=file]'); input = all[all.length - 1] || null; }
            if (!input) return;
            var original = guide.innerHTML;
            var minW = +guide.dataset.minW, minH = +guide.dataset.minH, maxMb = +guide.dataset.maxMb || 0;
            input.addEventListener('change', function () {
                guide.classList.remove('is-warn', 'is-bad');
                guide.innerHTML = original;
                var files = Array.prototype.slice.call(input.files || []);
                if (!files.length) return;
                var f = files[0];
                if (maxMb && f.size > maxMb * 1048576) {
                    guide.classList.add('is-bad');
                    guide.innerHTML = '<i class="fas fa-circle-exclamation" aria-hidden="true"></i> This file is ' + (f.size / 1048576).toFixed(1) + ' MB. The limit is ' + maxMb + ' MB, so it would not be saved. Please choose a smaller picture.';
                    input.value = '';
                    return;
                }
                var url = URL.createObjectURL(f), img = new Image();
                img.onload = function () {
                    URL.revokeObjectURL(url);
                    var w = img.naturalWidth, h = img.naturalHeight;
                    if (w < minW || h < minH) {
                        guide.classList.add('is-warn');
                        guide.innerHTML = '<i class="fas fa-triangle-exclamation" aria-hidden="true"></i> This picture is ' + w + ' &times; ' + h + ' px, smaller than the ' + minW + ' &times; ' + minH + ' px minimum. It will be saved but may look blurry.' + (files.length > 1 ? ' (' + files.length + ' pictures chosen; this is the first.)' : '');
                    } else {
                        guide.innerHTML = '<i class="fas fa-circle-check" aria-hidden="true"></i> ' + w + ' &times; ' + h + ' px, ' + (f.size / 1048576).toFixed(1) + ' MB: good.' + (files.length > 1 ? ' (' + files.length + ' pictures chosen; checked the first.)' : '');
                    }
                };
                img.src = url;
            });
        });
    });
})();
