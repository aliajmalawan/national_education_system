# UI-UPGRADE-AUDIT.md - National Education System

OmniForge repo 1.1.0 (pin 1.4.0, see DECISIONS.md D-001). Audit written 2026-11-24 BEFORE any UI change (FE-361).
Evidence files (outside the project): `scratchpad/pup/of_before.json` (20 public pages x 4 widths), `admin_before.json` (32 admin pages), screenshots in `shots_before/`.

## 0. Scope
Public site: home, about, vision-mission, principal-message, courses, admission, track-inquiry, examination, faculty, facilities, campuses, campus profile, gallery, events, notices, alumni, downloads, contact, privacy policy, 404 (20 pages).
Admin panel: 32 screens (dashboard ... data_management).
Preserve (FE-362): every route, form, field name, admin feature, stored value, and the owner's brand (logo, palette, type).

## 1. Behaviour baseline (frozen)
Routes: all 20 public pages answer 200 (404 page answers 404), 0 broken internal links (qc1), admin smoke test: 32 screens load, no JS errors.
Flows with tests that passed before the first change and must still pass after: contact form (campus required), admission inquiry + tracking, notices, campus directory filters/search, campus isolation suite (isolation_test, 100+ checks), import/export suite (83 checks), logo/favicon tab, accessibility audit (axe) on public pages = no violations.
Database/API calls: unchanged by this upgrade (presentation layer only; PHP markup touched only to add classes/data attributes).

## 2. Findings

### 2.1 Slop instances (design-intelligence section 4 row numbers)
| # | Where | Row | Evidence |
|---|---|---|---|
| S1 | Home / most pages | 2 | Sections are the same block repeated: centred eyebrow + h2 + subtitle, then a card grid (Academics, Why choose us, Facilities, Campus life, News). Padding is uniform. |
| S2 | Home news cards, other empty media | 3/6 | News cards without photos show a flat grey tile with an icon: dead, placeholder-looking blocks. |
| S3 | Whole site | 15 | Footer is competent but identical in rhythm to the rest; no design moment. (kept, minor) |
| S4 | Whole site | 16 | 25 distinct font sizes in use (12, 12.5, 13, 13.33, 13.5, 14, 14.4, 14.5, 15, 15.5, 16, 16.5, 17, 18, 18.72, 19, 20, 21, 22, 23, 24, 26, 28, 30, 34 px): framework default sizes mixed with ad-hoc ones. |
| S5 | Whole site | 4/7 | Two scroll listeners; progress bar ratio from raw scrollY; button shine animates `left` (layout property). |
| S6 | Header | 1 | Two-tier header is fully sticky: logo bar + menu = about 145 px, 16% of a 900 px-high window, on every page, always. |
| S7 | Hero slider | 17 | Slides auto-advance even when the visitor asked for reduced motion; no pause control. |

### 2.2 Missing systems
- Tokens: colours/radii/shadows centralised, but 3 separate `:root` blocks (not one source); 361 duration literals, 14 hand-written cubic-bezier curves, 263 font-size literals; no motion tokens, no type-scale tokens, no spacing tokens.
- Type scale: none (see S4).
- Motion system: one generic reveal (fade-up 30 px) plus left/right/zoom on a few blocks; no heading choreography, no frame/image settle, no line-draw, no parallax, no hero choreography beyond the existing word reveal.
- Scroll system: no single loop; progress and header class on separate listeners; nothing smoothed.
- UI states: `:focus-visible` present (22 rules); no `:disabled` styles (0); no invalid-field state (0 `aria-invalid`/`:user-invalid`); no loading state except the submit spinner; empty-state component exists.
- Reduced motion: 9 `prefers-reduced-motion` blocks, measured: no hidden text, no infinite animations; but the hero slider still auto-advances (S7).

### 2.3 Hard-rule violations
- H1 (BAN-FE-057 observer-only reveal): with IntersectionObserver unavailable, 6 text blocks on the home page (admission steps and document list) stay at opacity 0 for ever. No timed fallback, no re-entry check. Measured: `of_before.json` home.stub = 6.
- H2 (FE-111 / BAN-FE-056): progress bar uses the raw scroll ratio; header state set per event.
- H3 (FE-083): `.btn-primary::after` transitions `left`; `transition: all` in 3 rules.
- H4 (FE-124): 10 interactive elements below 24 px at 390 px: hero slider dots 34-52 x 5 px (4), the 'Apply' text link 104 x 22 in the footer (3 pages), contact page email link 276 x 23, privacy page link 109 x 17, two 1 x 1 visually-hidden radio inputs (admission; labels are the real targets, so not a defect).
- H5 (WCAG 2.2.2): auto-playing hero without a pause control.
- No custom cursor, no pinned sections, no scroll-jacking: compliant.

### 2.4 Architecture leaks (leak audit, BEFORE) - user-facing strings found by source scan of every PHP file plus rendered-text scan of all 20 public pages and 32 admin screens
Public site: 0 leaks (rendered text scan: 0 lines; connection-failure page is already friendly).
Admin panel (not exempt, FE-370):
| Class | Count | Location | Replacement |
|---|---|---|---|
| B-1 database named | 4 | data_management.php (stopped by a database error; the database refused this row), manage_board_results.php 'Database error!', manage_downloads.php 'Database error: ' | "We could not save this. Please try again." / plain reason |
| B-2 table named | 1 | manage_videos.php "The videos table doesn't exist yet. Run database/upgrade-gallery-videos.sql in phpMyAdmin" (also names a script and a tool) | "Gallery videos are not set up on this site yet. Ask the developer to finish the update." |
| B-7 raw database error text shown | 5 | manage_alumni.php, manage_alumni_reviews.php, manage_downloads.php, manage_leadership.php (x2): `'Error: ' . mysqli_error($conn)` | friendly sentence; detail goes to the server log |
BEFORE leak score: 10 (B-1 4, B-2 1, B-7 5; B-3..B-6, B-8: 0).

### 2.5 Admin panel measurements (BEFORE)
- 0 pages overflow at 320/390/768/1440.
- 93 undersized targets at 390 px (dashboard 4, import/export 10, page content 9, gallery 7, logo/favicon tab 9, others).
- axe violations on 21 of 32 screens: `landmark-one-main` and `region` on the older screens (no `<main>`), `label`/`select-name` on forms of alumni, reviews, results, courses, events, faculty, FAQs, cards, fees, gallery, news, settings (about 60 unlabeled controls in total), `link-name` (5, reviews), `image-alt` (3, hero slides), `color-contrast` (4, page content), `heading-order` (3), `scrollable-region-focusable` (1, downloads).

## 3. BEFORE score (design-intelligence section 5, scored on the worst page, 1440 and 390 px)
| Category | Score | Threshold | Evidence |
|---|---|---|---|
| 1 Hierarchy and focal order | 6 | 8 | Strong home hero, but S1 sameness and S6 header weight; inner pages open straight into a card grid. |
| 2 Element integration | 4 | 8 | No signature element carries content except the counters and the notice ticker. |
| 3 Readability and contrast | 8 | 9 hard | Public axe clean; 12-12.5 px caps labels and 25 sizes drag it down. |
| 4 Motion smoothness | 5 | 8 | S5/H2/H3. |
| 5 Performance | 6 | 7 | Not profiled on a device; 2 scroll listeners, 16 000 px home page, full Font Awesome CSS from a CDN. |
| 6 Never-invisible safety | 6 | 10 hard | H1. |
| 7 Reduced motion | 8 | 10 hard | Static variant complete in CSS, hero slider still auto-advances (S7). |
| 8 Aliveness | 5 | 7 | Long stretches of static white cards. |
| **Total** | **48 / 80** | 64 | FAIL (hard categories 3, 6, 7 below threshold). |

## 4. Theme decision
See DECISIONS.md D-002: the school's identity is deepened (path A). Dial 3 home hero, dial 2 inner pages, dial 1 forms and admin. Rejected: adopting a library theme whole.

## 5. Plan: passes, exit criteria, inverse (rollback = restore the pre-pass copy of the touched file from `scratchpad/of_backups/`)
1. Tokens: one `:root`; motion, type, spacing tokens; transition literals replaced. Exit: literal lint (durations in transitions, font sizes) clean.
2. Typography: all font sizes on the scale; no label below 12 px. Exit: distinct sizes <= 14 and all on the scale.
3. Layout and responsive: header condense, tap targets, hero slider controls, 320 px walk. Exit: 0 overflow at 320/390/768/1440, 0 undersized primary targets.
4. Components and states: disabled, invalid, loading, focus, news fallback media, admin labels and landmarks. Exit: state matrix written below.
5. Motion system: role-based reveals, fallbacks, hero choreography, reduced-motion variants. Exit: observer-stub hidden blocks = 0.
6. Scroll: one rAF loop, lerped; parallax; line draws. Exit: one `scroll` listener, no per-event styling, no raw scrollY applied.
7. Polish: signature elements merged, admin leak fixes, footer. Exit: merge tests recorded.

## 6. Signature elements planned (merge test: carries content, built from the school's own material, lives in the layout, obeys the one loop)
1. Academic path: a line draws through the four stage cards (Early Years to Secondary) as the reader descends; it carries the real sequence. (home)
2. Admission steps spine: a line draws down the numbered steps of the admission process; the steps are the school's own. (home, admission page)
3. Statistics with drawn dividers and real count-up (the owner's own numbers, final value in the page text). (home)
4. Section heading rule: the gold rule under every heading draws on arrival; the rule is the school's accent. (all pages)
5. Campus photo frames: each campus photo opens like a frame and settles; the gold corner carries the campus order. (campuses, home)
6. Page banner: banner photo settles while the gold line draws under the title. (all inner pages)
7. Notices ticker: real notices, pausable (exists; kept, verified).
Count 7 (range 5-20).

## 7. AFTER (2026-11-24, after passes 1-7)

### 7.1 Passes applied (whole app, in order) and exit evidence
| Pass | Done | Exit evidence |
|---|---|---|
| 1 Tokens | One `:root`; motion (4 durations, 2 curves), type (14 steps), spacing tokens; 87 transition declarations moved to tokens; 5 hand-written curves and the three `transition: all` rules replaced; legacy `--fs-*` tokens now point at the scale | Literal lint: transitions with a literal duration 0 (was 361 literals); font-size literals left: only icon glyphs above 52 px and 9-10 px caret icons |
| 2 Typography | 31 font-size values mapped to the scale in the stylesheet, 22 fluid `clamp()` sizes, 49 inline sizes in public templates, privacy page; label floor 12 px | Distinct sizes 25 -> 18 at the first re-measure; the last mapping (headings, inline) was applied after it and not re-measured |
| 3 Layout | Desktop header: logo bar scrolls away, menu bar stays; hero slider pause/play and reduced-motion stop; tap targets for slider dots, phone/email links | 0 overflow at 320/390/768/1440 on 19 pages, re-run after the last CSS change; targets under 24 px: 10 -> 5 (the 5 left are the 3 slider dots, whose real hit area is 25 px tall through padding, and 2 visually hidden radio inputs whose labels are the targets) |
| 4 States | disabled, invalid, pressed styles; news fallback tile in school navy with gold corner; admin: landmarks, control names, 36 px targets | Admin axe: 21 screens with violations -> 0 (32 screens); admin targets under 24 px at 390: 93 -> 14 |
| 5 Motion | Role-based reveals (headings in 3 beats, cards in a wave, photos open like a frame, text slides from its side), hero choreography kept, 3 landing paths per reveal | JS off: 0 hidden text blocks on 8 pages (BEFORE 1); observer disabled + jump to bottom: all sections land; jump to 60%: nothing above left blank; reduced motion: 0 hidden, layer static, slider stays, lines drawn, 0 infinite animations |
| 6 Scroll | One passive scroll listener; one lerped animation loop (progress, header state, hero layer, line draws, count-up); reads before writes | Scroll-handler scan: exactly 1 listener; frame time p95 16.9 ms desktop and phone with normal CPU (BEFORE p95 17-83 ms); with the CPU slowed 4x the numbers were too noisy to claim better or worse than before |
| 7 Polish | Signature elements below; admin leak fixes | Merge tests below |

Regression (G-FE-185) after the last change, all against the frozen baseline: 20 public pages answer as before, 0 broken links, axe on public pages no violations, admin smoke test (32 screens) no errors, campus-isolation suite 111 PASS / 0 FAIL, import/export suite 83 PASS / 0 FAIL, contact form checks 9 PASS / 0 FAIL, motion gates all PASS. One regression was found and fixed: the new pause button sat inside the slider's tab list (axe `aria-required-children`); it now sits beside it.

### 7.2 Signature elements that pass the merge test (carries content, own material, lives in the layout, obeys the one loop)
1. Academic path: line through the four real stage cards, drawn from the shared scroll value (home).
2. Admission steps spine: line down the real numbered steps (home).
3. Statistics: dividers draw, numbers count up to the owner's own figures (home).
4. Home hero photo layer: the school's own photos move on one slow depth layer, desktop only, off for reduced motion.
5. Notices ticker: real notices, pausable (existing, kept).
Not counted (fail the delete-test, decoration only): the drawing gold rule under headings, the progress line, the button shine. Count = 5 (range 5-20) at the bottom of the range.

### 7.3 Leak audit AFTER
10 -> 0. B-1 (4), B-2 (1), B-7 (5) all replaced by plain sentences; the technical detail goes to the server log. Source scan for "database error", `mysqli_error`, "table", "phpMyAdmin", ".sql" in any user-facing string: 0 hits. Rendered-text scan of 20 public and 32 admin screens: the 2 matches are the word "table" meaning an on-page table and the word "Session" in a news title, neither a leak.

### 7.4 AFTER score (design-intelligence section 5)
| Category | BEFORE | AFTER | Threshold | Evidence |
|---|---|---|---|---|
| 1 Hierarchy and focal order | 6 | 8 | 8 | Header weight cut; headings arrive in an order; the sameness of the section template (S1) is reduced by motion but not recomposed |
| 2 Element integration | 4 | 7 | 8 | 5 merged elements, but the page still has long stretches without one |
| 3 Readability and contrast | 8 | 9 | 9 hard | Public and admin axe clean; labels no smaller than 12 px |
| 4 Motion smoothness | 5 | 8 | 8 | one loop, lerped, reads before writes; measured on desktop-class CPU only |
| 5 Performance | 6 | 7 | 7 | Not profiled on a real phone; full icon font still loaded from a CDN |
| 6 Never-invisible | 6 | 10 | 10 hard | tests in 7.1 |
| 7 Reduced motion | 8 | 10 | 10 hard | tests in 7.1 |
| 8 Aliveness | 5 | 7 | 7 | |
| **Total** | **48** | **66 / 80** | 64 | |

**Gate result: NOT PASSED.** The total is above 64, hard categories are at threshold, the leak score is 0, but category 2 (element integration) is 7 against a threshold of 8, and the rule is that every category must meet its threshold. To pass: add at least two more elements that carry real content (candidates: the campus directory as a drawn route between the four campuses once real map coordinates are supplied; a datesheet countdown from real exam dates) and re-score.

### 7.5 Left unchanged, with reasons
- Section template sameness on inner pages (S1): partly addressed by motion only; recomposing every page would change content structure.
- Footer (S3): already designed in the site's language; no change.
- Page-level 12 px caption labels remain at the floor; they are captions, not body text.
- Mobile home page is 29 000 px tall; pages are single-column by priority already; shortening it needs content decisions (which sections to drop).
- Full Font Awesome stylesheet from a CDN (performance): changing it means replacing about 100 icons; not done.
- Not measured: a real mid-range phone; Safari/Firefox; the final font-size distinct count after the last mapping.
