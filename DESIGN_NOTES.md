# Design notes

The interface follows two rule sets: **ui-ux-pro-max** (product and UX patterns) and **ai-design-skills** (visual rules that keep UI from looking machine generated). Everything below lives in `source-react/src/index.css` unless stated.

## Pattern
An app shell: fixed sidebar navigation on the left, a page header, then tables and panels. On screens under 1024px the sidebar becomes a full height, keyboard-accessible menu panel. On phones, data tables switch to labelled cards so each cadet, platoon, schedule, or attendance row is readable without horizontal scrolling. Add and edit forms open in a side panel only when needed.

## Type
- Geist for all interface text. Geist Mono only for student IDs, times and counts.
- Weights 400, 500, 600 only. No italics.
- Named styles on the Tailwind scale: `heading-4/5/6`, `title-2/3/4`, `body-3/5/6`, `caption-4/5`.
- Sentence case everywhere. No hyphens or dashes in copy, no exclamation marks.
- Fonts load from Google Fonts in `index.html`. For a fully offline machine, install Geist and Geist Mono on that computer or self host the font files.

## Tokens
- Spacing: `--s-0` to `--s-900` (0, 2, 4, 8, 12, 16, 24, 32, 40, 48, 64, 80, 96 px). Do not write other spacing values.
- Radius: Tailwind values only (`--r-sm` 2, `--r` 4, `--r-md` 6, `--r-lg` 8, `--r-xl` 12).
- Brand colours come from the two unit seals: Army green `#0A5840` and deep field `#06372A` (Philippine Army seal), ADSSU ring yellow `#FAF70D`, torch navy `#0B2563` and seal red `#A4161A` (ADSSU ROTC seal). Yellow is used only on dark surfaces (active menu underline, unit motto, dark mode focus ring). On light surfaces the focus ring is deep gold `#8A6A00`.
- The sidebar and login panel use the same dark green in light and dark mode (`--side-*` tokens). Dark mode page and panel backgrounds are green tinted neutrals defined in `index.css`.
- Status colours: present green, late amber, absent red, each with a soft fill used only for notices.

## Login
The login panel shows both seals, the unit motto from the ADSSU seal, and a faint brick field that echoes the brick wall behind the seal. Seal files: `adssu-rotc-logo.webp`, `ph-army-seal.webp`.

## Rules that keep it from looking generated
- No icon in a coloured square, no pill badges, no gradients, no shadows on content, no left border callouts.
- Summary numbers sit in one bordered strip, not four identical cards.
- Status is always an icon plus a word (`Status.jsx`). Colour is never the only signal.
- Empty states say what is missing and give the next step (`Empty.jsx`). Loading uses skeletons, not the word "Loading".
- Messages are calm and specific (`Notice.jsx`). Errors use `role="alert"`.
- Icons are Phosphor (regular, fill for the active item), inlined in `Icon.jsx`. No icon font and no network request.
- Motion uses `cubic-bezier(0.22, 1, 0.36, 1)`, animates transform and opacity only, and is switched off for `prefers-reduced-motion`.

## ID card
The printed card artwork is in `idcard.css` and the export templates inside `IDCardModal.jsx`. They match the physical card (6.18 cm by 12.01 cm) and use the Black Ops One stencil font. They are deliberately separate from the app theme.

## Build
```
cd source-react
npm ci
npm run build
```
This writes the new interface into `../rotc/`. Until you build, `../rotc/` still serves the previous interface.
