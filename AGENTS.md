# Interface implementation rules

Before changing the React interface, read `design-system/ADSSU-ROTC/MASTER.md` and `DESIGN_NOTES.md`.

## Visual direction

- Design for an ADSSU ROTC unit records and training operations system, not a generic SaaS dashboard or marketing page.
- Keep the forest green, neutral, and brass visual identity and use the ADSSU ROTC seal.
- Use Manrope for interface text. Keep Black Ops One limited to printed ID card artwork.
- Prefer flat surfaces, clear hierarchy, restrained shadows, full panel borders, and a consistent spacing rhythm.
- Do not add decorative gradients, glassmorphism, stock photography, emoji icons, invented testimonials, or fake live indicators.
- Use the shared CSS variables in `source-react/src/index.css`; do not scatter new one-off hex colors through components.

## Product and data integrity

- Work from the existing React screens and PHP API contracts.
- Do not replace real API data, attendance flows, security, or database behavior with mock/demo-only UI.
- Never invent cadet identities, attendance totals, training schedules, status values, or operational claims.
- Keep records in tables where tabular comparison is the clearest representation.

## Interaction and accessibility

- Keep visible form labels, keyboard focus, accessible names for icon-only controls, and active navigation state.
- Show loading, empty, error, disabled, and success states where the interaction needs them.
- Pair status colors with visible words or other non-color cues.
- Maintain usable touch targets and check the page at 390px, 768px, 1024px, and 1440px.
- Prevent page-level horizontal overflow; use the existing table scroll containers for wide records.
- Respect `prefers-reduced-motion`.

## Validation

- Run `node --test source-react/tests/*.test.js` from `source-react`.
- Run `php tests/attendance_flow_test.php` from the project root.
- Run `npm run build` in `source-react` before deploying the React interface into the sibling `rotc` folder.
- Run the Playwright suite when the package dependencies and browser are available.
