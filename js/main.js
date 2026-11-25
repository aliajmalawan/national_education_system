// National Education System - Main JavaScript

// Header: mobile drawer + dropdowns
document.addEventListener('DOMContentLoaded', function() {
    const toggle = document.getElementById('nav-toggle');
    const nav = document.getElementById('site-nav');
    const backdrop = document.getElementById('nav-backdrop');
    if (!toggle || !nav) return;

    const DRAWER_MAX = 900;

    function setOpen(open) {
        nav.classList.toggle('is-open', open);
        toggle.classList.toggle('is-open', open);
        if (backdrop) backdrop.classList.toggle('is-open', open);
        toggle.setAttribute('aria-expanded', String(open));
        document.body.style.overflow = open ? 'hidden' : '';
        if (!open) nav.querySelectorAll('.nav-dropdown').forEach(d => d.classList.remove('is-open'));
    }

    toggle.addEventListener('click', () => setOpen(!nav.classList.contains('is-open')));
    if (backdrop) backdrop.addEventListener('click', () => setOpen(false));

    // Dropdown groups expand inline inside the drawer; on desktop they open on hover/focus (CSS)
    nav.querySelectorAll('.nav-dropdown-trigger').forEach(trigger => {
        const group = trigger.closest('.nav-dropdown');
        function toggleGroup() {
            if (window.innerWidth > DRAWER_MAX) return;
            const open = !group.classList.contains('is-open');
            group.classList.toggle('is-open', open);
            trigger.setAttribute('aria-expanded', String(open));
        }
        trigger.addEventListener('click', toggleGroup);
        trigger.addEventListener('keydown', e => {
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggleGroup(); }
        });
    });

    // Close the drawer after choosing a link, on Escape, or when resizing up to desktop
    nav.querySelectorAll('a').forEach(a => a.addEventListener('click', () => setOpen(false)));
    document.addEventListener('keydown', e => { if (e.key === 'Escape') setOpen(false); });
    window.addEventListener('resize', () => { if (window.innerWidth > DRAWER_MAX) setOpen(false); });

    // Open the current page's group inside the drawer
    if (window.innerWidth <= DRAWER_MAX) {
        const active = nav.querySelector('.nav-dropdown.is-active');
        if (active) active.classList.add('is-open');
    }
});

// Home hero slider: automatic crossfade with captions, progress line, dots, arrows and swipe.
// It auto-plays, except for visitors who asked for reduced motion (then it stays on the first slide until they
// use the arrows or dots). A pause / play button lets anyone stop it (WCAG 2.2.2).
document.addEventListener('DOMContentLoaded', function() {
    const hero = document.getElementById('hero');
    if (!hero || !hero.classList.contains('hero-slider')) return;

    const slides = Array.from(hero.querySelectorAll('.hero-slide'));
    if (slides.length < 2) return;
    const captions = Array.from(hero.querySelectorAll('.hero-caption'));
    const dots = Array.from(hero.querySelectorAll('.hero-dot'));
    const INTERVAL = 5000;
    const canHover = window.matchMedia('(hover: hover)').matches;
    const reduceQuery = window.matchMedia('(prefers-reduced-motion: reduce)');

    let current = 0;
    let timer = null;
    let hovering = false;     // mouse is over the slider (desktop only)
    let paused = reduceQuery.matches;   // reduced motion: no automatic advance

    hero.style.setProperty('--hero-interval', INTERVAL + 'ms');

    function restartProgress() {
        hero.classList.remove('is-running');
        if (paused) return;
        void hero.offsetWidth;            // reflow so the CSS animation starts from 0 again
        hero.classList.add('is-running');
    }

    function show(index) {
        current = (index + slides.length) % slides.length;
        slides.forEach((slide, i) => {
            slide.classList.toggle('is-active', i === current);
            slide.setAttribute('aria-hidden', i === current ? 'false' : 'true');
        });
        captions.forEach((cap, i) => {
            const on = i === current;
            cap.classList.toggle('is-active', on);
            cap.setAttribute('aria-hidden', on ? 'false' : 'true');
            cap.querySelectorAll('a').forEach(a => a.tabIndex = on ? 0 : -1);
        });
        dots.forEach((dot, i) => {
            dot.classList.toggle('is-active', i === current);
            dot.setAttribute('aria-selected', i === current ? 'true' : 'false');
        });
        restartProgress();
    }

    function schedule() {
        clearTimeout(timer);
        if (hovering || document.hidden || paused) return;
        timer = setTimeout(function () {
            show(current + 1);
            schedule();
        }, INTERVAL);
    }

    // after any manual change: show the slide, then start a fresh countdown
    function go(index) { show(index); schedule(); }

    // keep the progress line and the countdown in step when hover state changes
    function syncState() {
        hero.classList.toggle('is-hovered', hovering);
        if (hovering || document.hidden) {
            clearTimeout(timer);
        } else {
            go(current);        // resume with a full interval so text can be read
        }
    }

    // pause / play control
    const dotsBox = hero.querySelector('.hero-controls');   // beside the dots, not inside the tab list
    if (dotsBox) {
        const pauseBtn = document.createElement('button');
        pauseBtn.type = 'button';
        pauseBtn.className = 'hero-pause';
        const paint = () => {
            pauseBtn.setAttribute('aria-label', paused ? 'Play the slideshow' : 'Pause the slideshow');
            pauseBtn.innerHTML = '<i class="fas ' + (paused ? 'fa-play' : 'fa-pause') + '" aria-hidden="true"></i>';
        };
        paint();
        pauseBtn.addEventListener('click', () => {
            paused = !paused;
            paint();
            hero.classList.toggle('is-paused', paused);
            if (paused) { clearTimeout(timer); hero.classList.remove('is-running'); } else { go(current); }
        });
        dotsBox.appendChild(pauseBtn);
    }
    hero.classList.toggle('is-paused', paused);

    const prev = hero.querySelector('.hero-prev');
    const next = hero.querySelector('.hero-next');
    if (prev) prev.addEventListener('click', () => go(current - 1));
    if (next) next.addEventListener('click', () => go(current + 1));
    dots.forEach((dot, i) => dot.addEventListener('click', () => go(i)));

    // the slider never pauses on hover: it moves to the next slide every 5 seconds
    document.addEventListener('visibilitychange', syncState);

    // keyboard: left/right arrows while focus is inside the slider
    hero.addEventListener('keydown', e => {
        if (e.key === 'ArrowLeft') go(current - 1);
        if (e.key === 'ArrowRight') go(current + 1);
    });

    // swipe on touch screens
    let startX = null;
    hero.addEventListener('touchstart', e => { startX = e.touches[0].clientX; }, { passive: true });
    hero.addEventListener('touchend', e => {
        if (startX === null) return;
        const dx = e.changedTouches[0].clientX - startX;
        if (Math.abs(dx) > 50) go(current + (dx < 0 ? 1 : -1));
        startX = null;
    }, { passive: true });

    show(0);
    schedule();
});

// Smooth Scrolling for anchor links
document.querySelectorAll('a[href^="#"]').forEach(anchor => {
    anchor.addEventListener('click', function(e) {
        e.preventDefault();
        const target = document.querySelector(this.getAttribute('href'));
        if (target) {
            target.scrollIntoView({
                behavior: 'smooth',
                block: 'start'
            });
        }
    });
});

// ---------------------------------------------------------------------------
// Motion and scroll system. ONE requestAnimationFrame loop drives everything that follows the scroll.
//  - The only scroll listener records the target position. The loop eases a displayed position toward it
//    (lerp), and every scroll-linked value (progress line, hero depth layer, line drawing) comes from that one
//    smoothed number. Raw scroll values are never applied to styles.
//  - Reveals are choreographed by role (headings in three beats, cards rise in a wave, photos open like a frame,
//    text blocks slide in from their own side). Hidden start states exist only in html.js and only on elements
//    marked here. Every one lands three ways: the observer, the scroll check, and a timer, so nothing can stay
//    invisible; without JavaScript, or with reduced motion, everything is simply shown.
//  - Only transform and opacity are animated by this code (clip-path on photo frames is handled in CSS).
// ---------------------------------------------------------------------------
(function() {
    const reduceQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
    const wideQuery = window.matchMedia('(min-width: 901px)');
    let reduceMotion = reduceQuery.matches;
    const root = document.documentElement;
    const pending = new Set();          // reveal elements still hidden
    const draws = [];                   // elements whose line draws with the scroll
    const layers = [];                  // [element, depth]
    const tweens = [];                  // running count-ups
    let bar = null, topBtn = null, header = null;
    let vh = window.innerHeight, docH = 0;
    let targetY = window.scrollY, shownY = window.scrollY, rafId = 0;

    // Count-up for the school's own statistics ("465+", "46+"): once, and the final value is already in the page text
    function countUp(element) {
        const text = element.textContent.trim();
        const target = parseInt(text.replace(/[^\d]/g, ''), 10);
        if (isNaN(target) || reduceMotion || target === 0) return;
        const suffix = text.replace(/^[\d,\s]*/, '');
        element.textContent = '0' + suffix;
        tweens.push({ element, target, suffix, text, started: performance.now(), duration: 1400 });   // advanced by the one loop below
        request();
    }

    // reveal an element, then hand it back to normal CSS once it has settled (so hover effects work as designed)
    function show(el) {
        if (!pending.has(el)) return;
        pending.delete(el);
        el.classList.add('is-visible');
        if (el.matches('.stat-item')) { const h = el.querySelector('h3'); if (h) countUp(h); }
        const delay = parseFloat(el.style.getPropertyValue('--delay')) || 0;
        setTimeout(() => {
            el.classList.remove('reveal', 'reveal-rise', 'reveal-left', 'reveal-right', 'reveal-frame', 'is-visible');
            el.classList.add('revealed');
            el.style.removeProperty('--delay');
        }, 1400 + delay * 1000);
    }
    function showAll() { Array.from(pending).forEach(show); }
    // anything in view, or already above the viewport (fast scrolls, anchor jumps, restored positions), is shown
    function revealInView() {
        pending.forEach(el => {
            const r = el.getBoundingClientRect();
            if (r.top < vh * 0.92 || r.bottom < 0) show(el);
        });
    }

    function mark() {
        const roles = [
            ['.life-photo', 'reveal-frame'],
            ['.about-media, .admissions-intro', 'reveal-left'],
            ['.about-copy, .admissions-details', 'reveal-right'],
            ['.cta-band-inner', 'reveal-rise'],
            ['.section-header', ''],
            ['.testimonial-carousel, .quick-strip .container', 'reveal-rise']
        ];
        roles.forEach(([sel, variant]) => document.querySelectorAll(sel).forEach(el => el.classList.add('reveal', ...(variant ? [variant] : []))));
        const groups = ['.quick-grid > *', '.level-grid > *', '.why-grid > *', '.life-photo-grid > *', '.update-grid > *', '.card-grid > *', '.grid-auto > *',
            '.campus-life-grid > *', '.about-points > *', '.about-values li', '.admissions-steps li', '.admissions-docs li', '.stats-grid > *', '.campus-dir-grid > *'];
        groups.forEach(sel => document.querySelectorAll(sel).forEach(el => {
            if (!el.classList.contains('reveal-frame')) el.classList.add('reveal', 'reveal-rise');
            const kids = Array.from(el.parentElement.children);
            const i = Math.max(0, kids.indexOf(el));
            el.style.setProperty('--delay', ((i % 4) * 0.08 + Math.floor(i / 4) * 0.04).toFixed(2) + 's');   // a wave across the columns, later rows a touch later
        }));
        // anything the page marked itself gets a variant too
        document.querySelectorAll('.reveal').forEach(el => {
            if (!/reveal-(rise|left|right|frame)/.test(el.className) && !el.classList.contains('section-header')) el.classList.add('reveal-rise');
            pending.add(el);
        });
    }

    // ---- the one loop ----
    // Each frame reads first and writes after, so the browser lays the page out once, not once per element.
    let lastCheck = 0;
    function measure() { vh = window.innerHeight; docH = root.scrollHeight; }
    function tick(now) {
        rafId = 0;
        now = now || performance.now();
        const diff = targetY - shownY;
        shownY = Math.abs(diff) < 0.4 ? targetY : shownY + diff * 0.14;     // lerp: motion has weight and never jitters on trackpad steps
        const ratio = docH > vh ? Math.min(Math.max(shownY / (docH - vh), 0), 1) : 0;

        // reads
        const drawTops = draws.map(el => el.getBoundingClientRect());
        let due = null;
        if (pending.size && now - lastCheck > 160) {
            lastCheck = now;
            due = [];
            pending.forEach(el => { const r = el.getBoundingClientRect(); if (r.top < vh * 0.92 || r.bottom < 0) due.push(el); });
        }

        // writes
        if (bar) bar.style.transform = 'scaleX(' + ratio.toFixed(4) + ')';
        if (layers.length && !reduceMotion && wideQuery.matches) {
            const y = 'translate3d(0,' + Math.min(shownY * layers[0][1], 90).toFixed(1) + 'px,0)';
            layers.forEach(([el]) => { el.style.transform = y; });
        }
        draws.forEach((el, i) => {
            const r = drawTops[i];
            const p = reduceMotion ? 1 : Math.min(Math.max((vh * 0.85 - r.top) / Math.max(r.height * 0.9, 1), 0), 1);
            el.style.setProperty('--draw', p.toFixed(3));
        });
        if (tweens.length) {
            for (let i = tweens.length - 1; i >= 0; i--) {
                const tw = tweens[i];
                const t = Math.min((now - tw.started) / tw.duration, 1);
                tw.element.textContent = t < 1 ? Math.round(tw.target * (1 - Math.pow(1 - t, 3))).toLocaleString('en-US') + tw.suffix : tw.text;
                if (t >= 1) tweens.splice(i, 1);
            }
        }
        if (due) due.forEach(show);
        if (shownY !== targetY || tweens.length) rafId = requestAnimationFrame(tick);
    }
    function request() { if (!rafId) rafId = requestAnimationFrame(tick); }

    function onScroll() {                   // the ONLY scroll listener: records the target and two classes, nothing else
        targetY = window.scrollY;
        if (header) header.classList.toggle('is-scrolled', targetY > 10);
        if (topBtn) topBtn.classList.toggle('is-shown', targetY > 600);
        request();
    }

    document.addEventListener('DOMContentLoaded', function() {
        header = document.querySelector('header.site-header') || document.querySelector('header');
        bar = document.getElementById('scroll-progress');
        topBtn = document.getElementById('back-to-top');
        measure();

        // the fallbacks are registered FIRST: whatever happens below, content lands visible
        setTimeout(revealInView, 1200);
        setTimeout(() => { Array.from(pending).forEach(el => { if (el.getBoundingClientRect().top < vh * 2) show(el); }); }, 4000);
        window.addEventListener('pageshow', e => { if (e.persisted) { measure(); request(); } });
        if (reduceQuery.addEventListener) reduceQuery.addEventListener('change', e => { reduceMotion = e.matches; if (reduceMotion) { showAll(); request(); } });

        // desktop: the logo bar scrolls away and the menu bar stays; CSS reads this height
        const topbar = document.querySelector('.edu-topbar');
        const setTop = () => { if (topbar) root.style.setProperty('--topbar-h', topbar.offsetHeight + 'px'); };
        setTop();

        try { mark(); } catch (e) {
            document.querySelectorAll('.reveal').forEach(el => el.classList.remove('reveal', 'reveal-rise', 'reveal-left', 'reveal-right', 'reveal-frame'));
            pending.clear();
        }

        if (reduceMotion || !('IntersectionObserver' in window)) {
            showAll();
        } else {
            const io = new IntersectionObserver(entries => {
                entries.forEach(entry => { if (entry.isIntersecting) { show(entry.target); io.unobserve(entry.target); } });
            }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });
            pending.forEach(el => io.observe(el));
        }

        document.querySelectorAll('[data-depth]').forEach(el => layers.push([el, parseFloat(el.dataset.depth) || 0.1]));
        document.querySelectorAll('[data-draw]').forEach(el => { draws.push(el); el.style.setProperty('--draw', reduceMotion ? 1 : 0); });

        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', () => { measure(); setTop(); request(); }, { passive: true });
        if ('ResizeObserver' in window) new ResizeObserver(measure).observe(document.body);
        onScroll();
        shownY = targetY;
        tick();
        if (topBtn) topBtn.addEventListener('click', () => window.scrollTo({ top: 0, behavior: reduceMotion ? 'auto' : 'smooth' }));
    });
})();

// Testimonial Carousel (horizontal scroll-snap track + prev/next buttons)
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.testimonial-carousel').forEach(carousel => {
        const track = carousel.querySelector('.testimonial-track');
        const prevBtn = carousel.querySelector('.testimonial-nav.prev');
        const nextBtn = carousel.querySelector('.testimonial-nav.next');
        if (!track) return;

        function scrollStep() {
            const card = track.querySelector('.testimonial-card');
            return card ? card.offsetWidth + 24 : 320;
        }

        if (prevBtn) {
            prevBtn.addEventListener('click', () => {
                track.scrollBy({ left: -scrollStep(), behavior: 'smooth' });
            });
        }

        if (nextBtn) {
            nextBtn.addEventListener('click', () => {
                track.scrollBy({ left: scrollStep(), behavior: 'smooth' });
            });
        }
    });
});

// FAQ Accordion
document.addEventListener('DOMContentLoaded', function() {
    const faqItems = document.querySelectorAll('.faq-item');
    faqItems.forEach(item => {
        const question = item.querySelector('.faq-question');
        if (!question) return;
        question.addEventListener('click', function() {
            const isOpen = item.classList.contains('is-open');
            faqItems.forEach(i => i.classList.remove('is-open'));
            if (!isOpen) item.classList.add('is-open');
        });
    });
});

// Form Validation
function validateForm(formId) {
    const form = document.getElementById(formId);
    if (!form) return false;

    let isValid = true;
    let firstInvalid = null;

    // Clear any error text left over from a previous failed attempt
    form.querySelectorAll('.field-error').forEach(el => el.remove());

    function markInvalid(input, msg) {
        input.style.borderColor = '#dc3545';
        const err = document.createElement('div');
        err.className = 'field-error';
        err.style.cssText = 'color:#dc3545;font-size:13px;margin-top:6px;';
        err.textContent = msg;
        input.insertAdjacentElement('afterend', err);
        if (!firstInvalid) firstInvalid = input;
        isValid = false;
    }

    const inputs = form.querySelectorAll('input[required], select[required], textarea[required]');
    inputs.forEach(input => {
        if (!input.value.trim()) {
            markInvalid(input, 'This field is required.');
        } else {
            input.style.borderColor = '#e0e0e0';
        }
    });

    // Email validation
    const emailInputs = form.querySelectorAll('input[type="email"]');
    emailInputs.forEach(input => {
        const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        if (input.value && !emailRegex.test(input.value)) {
            markInvalid(input, 'Enter a valid email address.');
        }
    });

    // Phone validation
    const phoneInputs = form.querySelectorAll('input[type="tel"]');
    phoneInputs.forEach(input => {
        const phoneRegex = /^[0-9]{11}$/;
        if (input.value && !phoneRegex.test(input.value.replace(/[-\s]/g, ''))) {
            markInvalid(input, 'Enter an 11-digit phone number (e.g. 03001234567).');
        }
    });

    if (!isValid && firstInvalid) {
        firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
        firstInvalid.focus();
    }

    return isValid;
}

// Photo gallery (gallery.php): category filters, an accessible lightbox and click-to-play videos
function initGallery() {
    const grid = document.getElementById('galleryGrid');

    // Category filters
    const filters = document.querySelectorAll('.gallery-filter');
    filters.forEach(btn => {
        btn.addEventListener('click', () => {
            const filter = btn.dataset.filter;
            filters.forEach(b => {
                const on = b === btn;
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            grid.querySelectorAll('.gallery-item').forEach(item => {
                item.hidden = !(filter === 'all' || item.dataset.category === filter);
            });
        });
    });

    // Lightbox: steps only through the photos the current filter shows
    if (grid) {
        const box = document.createElement('div');
        box.className = 'lightbox';
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        box.setAttribute('aria-label', 'Photo viewer');
        box.hidden = true;
        box.innerHTML = `
            <button type="button" class="lightbox-close" aria-label="Close"><i class="fas fa-xmark"></i></button>
            <button type="button" class="lightbox-arrow lightbox-prev" aria-label="Previous photo"><i class="fas fa-chevron-left"></i></button>
            <figure class="lightbox-figure">
                <img alt="">
                <figcaption><span class="lightbox-caption"></span><span class="lightbox-count"></span></figcaption>
            </figure>
            <button type="button" class="lightbox-arrow lightbox-next" aria-label="Next photo"><i class="fas fa-chevron-right"></i></button>`;
        document.body.appendChild(box);

        const img = box.querySelector('img');
        const caption = box.querySelector('.lightbox-caption');
        const count = box.querySelector('.lightbox-count');
        let items = [];
        let index = 0;
        let opener = null;

        const visibleLinks = () => Array.from(grid.querySelectorAll('.gallery-item:not([hidden]) .gallery-link'));

        function show(i) {
            index = (i + items.length) % items.length;
            const link = items[index];
            img.src = link.getAttribute('href');
            img.alt = link.querySelector('img').alt;
            caption.textContent = link.dataset.caption || '';
            count.textContent = (index + 1) + ' / ' + items.length;
            // Warm the cache for the neighbours so next/previous feel instant
            [index + 1, index - 1].forEach(n => { const l = items[(n + items.length) % items.length]; if (l) { new Image().src = l.getAttribute('href'); } });
        }

        function open(link) {
            items = visibleLinks();
            opener = link;
            box.hidden = false;
            document.body.classList.add('lightbox-open');
            show(items.indexOf(link));
            box.querySelector('.lightbox-close').focus();
        }

        function close() {
            box.hidden = true;
            img.removeAttribute('src');
            document.body.classList.remove('lightbox-open');
            if (opener) { opener.focus(); }
        }

        grid.addEventListener('click', e => {
            const link = e.target.closest('.gallery-link');
            if (!link) return;
            e.preventDefault();
            open(link);
        });

        box.querySelector('.lightbox-close').addEventListener('click', close);
        box.querySelector('.lightbox-prev').addEventListener('click', () => show(index - 1));
        box.querySelector('.lightbox-next').addEventListener('click', () => show(index + 1));
        box.addEventListener('click', e => { if (e.target === box) close(); });

        document.addEventListener('keydown', e => {
            if (box.hidden) return;
            if (e.key === 'Escape') close();
            else if (e.key === 'ArrowLeft') show(index - 1);
            else if (e.key === 'ArrowRight') show(index + 1);
            else if (e.key === 'Tab') {
                // Keep keyboard focus inside the viewer
                const controls = Array.from(box.querySelectorAll('button'));
                const pos = controls.indexOf(document.activeElement);
                e.preventDefault();
                controls[(pos + (e.shiftKey ? -1 : 1) + controls.length) % controls.length].focus();
            }
        });

        // Swipe left/right on phones
        let startX = null;
        box.addEventListener('touchstart', e => { startX = e.touches[0].clientX; }, { passive: true });
        box.addEventListener('touchend', e => {
            if (startX === null) return;
            const dx = e.changedTouches[0].clientX - startX;
            if (Math.abs(dx) > 50) show(index + (dx < 0 ? 1 : -1));
            startX = null;
        });
    }

    // Videos: swap the thumbnail for the YouTube player only when pressed (privacy-friendly domain, no load cost before)
    document.querySelectorAll('.video-frame[data-youtube]').forEach(btn => {
        btn.addEventListener('click', () => {
            const iframe = document.createElement('iframe');
            iframe.src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(btn.dataset.youtube) + '?autoplay=1&rel=0';
            iframe.title = btn.getAttribute('aria-label').replace(/^Play video: /, '');
            iframe.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture';
            iframe.allowFullscreen = true;
            const holder = document.createElement('div');
            holder.className = 'video-frame is-playing';
            holder.appendChild(iframe);
            btn.replaceWith(holder);
        });
    });
}

document.addEventListener('DOMContentLoaded', initGallery);

// Contact page: the map follows the campus chosen in the tabs
document.addEventListener('DOMContentLoaded', function() {
    const tabs = Array.from(document.querySelectorAll('.map-tab'));
    const frame = document.getElementById('contactMap');
    const link = document.getElementById('contactMapLink');
    if (!tabs.length || !frame) return;
    tabs.forEach(function(tab) {
        tab.addEventListener('click', function() {
            tabs.forEach(function(t) {
                const on = t === tab;
                t.classList.toggle('is-active', on);
                t.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            frame.src = tab.dataset.src;
            frame.title = 'Map showing ' + tab.dataset.label;
            if (link) link.href = tab.dataset.link;
        });
    });
});

// Campus directory (campuses.php): live search by name, city or address, plus city filter chips
document.addEventListener('DOMContentLoaded', function() {
    const input = document.getElementById('campusSearch');
    const grid = document.getElementById('campusGrid');
    if (!input || !grid) return;
    const cards = Array.from(grid.querySelectorAll('.campus-dir-card'));
    const empty = document.getElementById('campusNoMatch');
    const chips = Array.from(document.querySelectorAll('.campus-chip'));
    let city = '';
    function apply() {
        const q = input.value.trim().toLowerCase();
        let shown = 0;
        cards.forEach(function(card) {
            const match = (q === '' || (card.dataset.search || '').indexOf(q) !== -1) && (city === '' || card.dataset.city === city);
            card.hidden = !match;
            if (match) shown++;
        });
        if (empty) empty.hidden = shown !== 0;
    }
    input.addEventListener('input', apply);
    chips.forEach(function(chip) {
        chip.addEventListener('click', function() {
            city = chip.dataset.city || '';
            chips.forEach(function(c) { const on = c === chip; c.classList.toggle('is-active', on); c.setAttribute('aria-pressed', on ? 'true' : 'false'); });
            apply();
        });
    });
});


// Forms: show a loading state on the submit button so a slow connection never invites a double submit
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('form').forEach(function(form) {
        if (form.closest('.site-nav, .lightbox') || (form.method || '').toLowerCase() !== 'post') return;
        form.addEventListener('submit', function(e) {
            if (e.defaultPrevented) return;
            const btn = form.querySelector('button[type="submit"], input[type="submit"]');
            if (!btn || btn.classList.contains('is-loading')) return;
            // Defer disabling so the button's own name/value still posts with the form
            setTimeout(function() {
                btn.classList.add('is-loading');
                btn.setAttribute('aria-busy', 'true');
                btn.style.pointerEvents = 'none';
            }, 0);
        });
    });
    // Back/forward navigation restores the page from cache: clear any stuck loading state
    window.addEventListener('pageshow', function() {
        document.querySelectorAll('.is-loading').forEach(function(b) {
            b.classList.remove('is-loading'); b.removeAttribute('aria-busy'); b.style.pointerEvents = '';
        });
    });
});
