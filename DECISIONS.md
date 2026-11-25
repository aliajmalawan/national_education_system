# DECISIONS.md

## D-001 - Repo version vs pin (2026-11-24)
The skill pins OmniForge v1.4.0; the repo as fetched (github.com/sisuppreme/ai-all-in-one-company) is VERSION 1.1.0 (changelog top entry 2026-11-21), i.e. older than the pin and under 6 months old. Rule: older/equal -> proceed. The UI/UX skills named by the protocol (design-intelligence, ui-ux-upscaler, motion, scroll-experiences, layout-responsive, ui-states, typography, design-tokens, design-system, component-library, theme-library) all exist in the 1.1.0 clone and were read from it.

## D-002 - Theme decision: deepen the school's own identity (ui-ux-upscaler section 2, path A)
- Identity worth keeping: the official National Education System logo and the owner-specified palette (navy #001C3E, cyan #00B4FF, gold #E1A10B, red #E53935, light blue #E6F4FF), Poppins headings / Inter body, tagline "We are here Because we can". The owner supplied these explicitly and approved them in earlier work.
- Therefore no library theme is adopted whole. FE-363/upscaler section 2 ("do not import a library theme on top of a live identity") is the more specific rule for an existing app and overrides the generic "pick one theme" line of the protocol (precedence: the owner's requirement ranks above design/beauty).
- Posture from design-intelligence section 1.2, institutional row: restrained palette, one accent used with intent, grotesque body, no gradients on text. Motion dial: 2 (Quiet) for inner pages, 3 (Alive) for the home page only (conversion + story for parents), 1 for forms/admin. Reasons: parents on mid-range phones, trust over spectacle (FE-322).
- Rejected alternative: adopting a library archive/instrument theme whole (e.g. #3 Redacted Archive at low intensity). Rejected because it would replace the palette and type the owner mandated and the identity parents already recognise, for no gain.

## D-003 - Motion terms deliberately absent (FE-365 in-theme reasons)
- Pinned sections: a school information site has no scene that deserves to hold still; pins would also fight reading on phones (BAN-FE-054).
- Marquee: only the existing notices ticker (real notices, pausable). No decorative marquee.
- Kinetic typography: only the hero headline (a claim worth performing); never on instructional or legal copy.
- Custom cursor: none; system cursor (FE-372).
- Page transitions across views: not added; the site is server-rendered pages and forms/auth must not get continuity effects.
- WebGL/3D: not used (no scene built from this school's own content; performance on mid-range phones).

## D-004 - Admin panel
Admin panel is dial 1 (Still): consistent tokens, state coverage, responsive tables, leak scan; no scroll choreography.

## D-005 - Docs location
Project docs live at the project root as .md files. .htaccess denies serving *.md; .cpanel.yml copies only listed folders and *.php/*.html, so they are never deployed.
