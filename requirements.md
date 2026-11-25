# requirements.md - National Education System website upgrade

Source: the owner's request, "OmniForge skill ko use karke is website ko responsive aur professional banao" (2026-11-24).

## Goal
Raise the existing public website (PHP, 20 public pages) and its admin panel to the OmniForge premium UI/UX standard
without changing what it does: same pages, forms, routes, admin features, data and behaviour.

## Audience
- Parents and students in Rawalpindi / Muzaffargarh, mostly on mid-range Android phones, deciding where to enrol or looking for a campus, a notice or a result.
- School staff and campus administrators using the admin panel on laptops.

## Key tasks the UI must make easy
1. Find the nearest campus, its address, phone and directions.
2. Apply / send an admission inquiry and track it.
3. Read notices, news, events, results and datesheets.
4. Contact a campus.

## Acceptance criteria
- No horizontal page scroll at 320 / 390 / 768 / 1440 px on any public page; tap targets >= 24 px (44 px primary).
- Content fully readable with JavaScript off, with reveals failing, and with reduced motion on.
- One motion system, one scroll loop, transform/opacity only, all values from tokens.
- design-intelligence self-critique >= 64/80, hard categories 10/10, architecture-leak score 0.
- Zero behaviour regression: every form, route, admin screen and test suite that passed before still passes.
- Brand kept as supplied by the owner: official logo unmodified, navy #001C3E / cyan #00B4FF / gold #E1A10B, Poppins + Inter.

## Out of scope
Changing features, content, data, routes or database; inventing text, numbers, photos or testimonials (Real Content Rule).
