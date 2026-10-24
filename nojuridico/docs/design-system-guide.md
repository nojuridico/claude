# Design system guide — spacing, typography, density

Applies to any UI built with the `.ds` token scope (the new component
kit). Phase 3 (per-page migration) is what makes existing pages follow
this; until then it only governs new work.

## Typography scale

Use Tailwind's default scale, nothing else — no arbitrary
`text-[13px]`-style values:

| Class | Size / line-height | Use for |
|---|---|---|
| `text-xs` | 12px / 16px | Table meta, badge labels, timestamps |
| `text-sm` | 14px / 20px | Body text, form labels, table cells |
| `text-base` | 16px / 24px | Default body copy |
| `text-lg` | 18px / 28px | Card/section titles |
| `text-xl` | 20px / 28px | Page section headers |
| `text-2xl` | 24px / 32px | Page titles |
| `text-3xl` | 30px / 36px | Dashboard hero numbers only |

Font: Inter (`.ds` sets this automatically — see `globals.css`).

## Spacing / density scale

4px base unit (Tailwind default). Fixed conventions, don't improvise:

| Context | Value | Class |
|---|---|---|
| Page container padding (desktop) | 24px | `p-6` |
| Page container padding (mobile) | 16px | `p-4` |
| Card padding (content card) | 24px | `p-6` |
| Card padding (compact/KPI tile) | 16px | `p-4` |
| Gap between grid items (stat tiles row) | 16px | `gap-4` |
| Table cell vertical padding | 12px | `py-3` |
| Vertical rhythm between page sections | 24px | `space-y-6` |

## Border radius

Base `--radius: 0.625rem` (10px), shadcn derives `sm`/`md`/`lg` from it via
`calc()`. Don't hardcode `rounded-xl`/`rounded-2xl`/`rounded-3xl` on new
components — use `rounded-sm`/`rounded-md`/`rounded-lg` (which read from
the token) so a future radius change is a one-line edit.

## Color

- Neutral (`background`/`foreground`/`card`/`muted`/`border`/etc.) for
  structure and chrome.
- `primary` (sober burnt orange) for the one primary action per view —
  not every button.
- `success`/`warning`/`destructive`/`info` only for semantic status
  (badges, alerts) — never decoratively.

## Known Tailwind v4 differences from the old CDN build (v3)

Migrating off the Tailwind v3 CDN build (Task 1 of this plan) preserved all
custom theme *values* (colors, fonts) byte-for-byte, but Tailwind v4 itself
changed what a few utility classes *mean*, independent of any value we
control. These are framework-level behavior changes across ~110 existing
files, not bugs introduced by this migration — noted here so phase 3
migrators don't chase them as new regressions:

- `shadow-sm` now renders what v3 called `shadow` (visibly heavier/larger
  shadow). ~147 existing usages across the app are affected.
- `ring-2` (and other `ring-*` utilities) now default to `currentcolor`
  instead of v3's `blue-500` default — anywhere relying on the old default
  ring color without an explicit `ring-{color}` class will look different.
- `::placeholder` text color is now `currentcolor` at 50% opacity instead
  of v3's `gray-400` — affects placeholder text in every form input.

None of these block phase 2 or 3, but a visual pass over a representative
dashboard page and a form page is worth doing early in phase 3 to catch
anywhere the new defaults read poorly.
