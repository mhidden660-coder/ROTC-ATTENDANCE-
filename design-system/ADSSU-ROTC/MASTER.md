# ADSSU ROTC Attendance System Design System

## Design direction

An institutional operations interface for cadet administration, training schedules, and attendance recording. The system should feel like a practical unit records desk: clear, calm, ordered, and dependable. It should not resemble a generic SaaS template or a marketing landing page.

Use the ADSSU ROTC seal as the primary identity mark. Keep the existing forest green and brass language. Do not add decorative gradients, glass panels, stock photos, invented activity metrics, or ornamental dashboard widgets.

## Color tokens

Palette is taken from the ADSSU ROTC Unit seal and the Philippine Army seal. `source-react/src/index.css` is the source of truth; rows below list the main tokens only.


| Token | Light | Dark | Use |
|---|---|---|---|
| Page | `#EEF2EE` | `#08100C` | Application canvas |
| Surface | `#FFFFFF` | `#0E1812` | Panels and cards |
| Raised surface | `#FFFFFF` | `#202820` | Inputs and dialogs |
| Soft surface | `#F5F6F0` | `#1D271F` | Subtle controls and secondary content |
| Hover surface | `#E9EEE5` | `#29352B` | Hover and selected backgrounds |
| Primary text | `#1D2920` | `#EDF0E9` | Headings and body text |
| Secondary text | `#626F61` | `#A5B0A2` | Metadata and helper text |
| Border | `#DCE2D8` | `#303B32` | Panel and field boundaries |
| Strong border | `#BEC9BC` | `#526153` | Inputs and emphasized dividers |
| Forest 950 (sidebar, login) | `#06372A` | `#040A07` | Header and primary brand surface |
| Army green (primary) | `#0A5840` | `#46C28C` | Primary actions |
| Forest 700 | `#47634A` | `#49644E` | Active states and icon emphasis |
| Unit yellow / focus | `#FAF70D` on dark, `#8A6A00` on light | `#F2E63A` | Selection, focus, and small identity details |
| Success | `#287347` | `#83C99A` | Present and completed states |
| Warning | `#94600F` | `#E0BB6B` | Late and caution states |
| Error | `#A4161A` | `#F2908C` | Absent and error states |

Use the semantic CSS variables in `source-react/src/index.css`. Avoid introducing component-specific hex values when an existing token applies. The ID card print artwork is an intentional exception because its physical design has fixed print colors.

## Typography

- Main interface: Manrope, weights 400, 500, 600, and 700.
- Use tabular numerals for counts and record identifiers where useful.
- Use sentence case for screen titles and actions.
- Reserve the Black Ops One display face for the physical ROTC ID card artwork only.
- Do not use italics, ultra-bold display weights, or oversized decorative type in the admin screens.

## Layout and shape

- Desktop content width: up to 1360px.
- Page gutters: 3% to 4%, with responsive reduction on small screens.
- Spacing: use a 4px base rhythm, primarily 8, 12, 16, 18, 24, and 32px where existing layouts require it.
- Panels: 8px to 10px radius, full border, restrained shadow.
- Controls: 40px to 46px minimum height; mobile tap targets should remain at least 44px where practical.
- Prefer one unified data strip over disconnected statistic tiles. Use asymmetric content columns when one section carries more information.
- Keep tables as tables. Do not replace dense records with decorative charts or oversized cards.

## Component behavior

- Navigation marks the active view with both color and a visible underline.
- Buttons have hover, active, focus-visible, and disabled states.
- Forms keep visible labels and show errors near the relevant action or field.
- Loading views use shapes that match the eventual content layout.
- Empty states explain what is missing and provide a relevant next action when one exists.
- Attendance states always retain text labels; color is supplemental, never the only signal.
- Respect `prefers-reduced-motion` and keep transitions limited to transform, opacity, and color.
- All iconography uses the project's single stroke-based SVG icon component. Do not use emoji as interface icons.

## Responsive rules

- Main navigation may scroll horizontally on mobile, but the page itself must not overflow horizontally.
- Dashboard metrics collapse to two columns on small screens.
- Data tables use their existing horizontal scroll container rather than forcing the full page wider.
- Reflow the dashboard heading, date, and primary attendance action on narrow screens.
- Check at 390px, 768px, 1024px, and 1440px.

## Content rules

- Use actual system data only. Never invent cadet names, schedules, counts, statuses, or operational claims.
- Label derived figures with their denominator or context.
- Database status must reflect the health endpoint, not a decorative “live” label.
- Keep notices direct and specific. Explain what happened and the next useful step.
