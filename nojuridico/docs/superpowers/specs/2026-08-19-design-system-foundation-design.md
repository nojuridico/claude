# Design system foundation — frontend/ (Empresa + Admin)

Status: approved by user (2026-08-19), ready for implementation planning.

## Context

`nojuridico/frontend` (React 19 + Vite 6) is the real app users see —
mounted via `index.tsx`, split into `src/Admin` (31 pages) and
`src/Empresa` (43 pages), each with its own layout shell
(`AdminLayout.tsx`, `EmpresaLayout.tsx`). The root-level `App.tsx` and
`views/` directory are dead legacy prototype code, not mounted by
`index.tsx`, and are out of scope for this work.

User feedback: the current UI looks amateurish and AI-generated —
too many colors, no consistent type/spacing scale, no retractable
sidebar. They want a sober, professional look (references: dark-rail
SaaS dashboards, dense KPI cards, neutral data tables) built with
shadcn/ui-style components, sourced partly from the 21st.dev
component catalog (its MCP server is connected in this environment).

Root cause of the "AI slop" look, confirmed by reading the code:
- `index.html` loads Tailwind via the CDN script
  (`cdn.tailwindcss.com`) with an inline config that literally
  redirects `purple`/`violet`/`fuchsia`/`indigo` Tailwind color
  scales to orange shades — a patch job, not a real palette.
- `index.html` also loads React itself via an esm.sh import map,
  duplicating the npm-installed React already in `package.json` —
  vestige of AI-scaffolded boilerplate.
- There is no CSS file anywhere in `frontend/` — zero design tokens,
  zero shared component primitives. Every page hand-rolls its own
  Tailwind utility soup.

This is too large to design and implement as one unit (74 real pages
across two shells). It is split into three phases, of which this spec
covers only the first:

1. **Design system foundation** (this spec) — tooling, tokens, base
   component kit, no real pages touched.
2. **Navigation shell** — retractable sidebar + header for both
   `AdminLayout` and `EmpresaLayout`, built on phase 1's foundation.
3. **Page-by-page migration** — roll the foundation out across all 74
   pages, batched by module.

## Goals (this phase)

- Replace the Tailwind CDN hack with a real build (Tailwind v4 native
  Vite plugin).
- Remove the redundant React import map/CDN load from `index.html`.
- Install and configure shadcn/ui (`neutral` base) for this project.
- Define design tokens: sober neutral palette + one muted-orange
  accent, Inter typography with a documented scale, a 4px-based
  spacing/density scale, light **and** dark CSS variables (dark mode
  *tokens* only — no toggle UI yet, that's phase 2).
- Pull in a small set of components adapted from the 21st.dev catalog
  to seed the kit, on top of shadcn CLI primitives.
- Prove the foundation visually via an isolated, non-production route
  before phase 2/3 touch any real page.

## Non-goals (explicitly out of scope here)

- Touching `AdminLayout.tsx` / `EmpresaLayout.tsx` or any of the 74
  real pages under `src/Admin/pages` or `src/Empresa/pages`.
- The retractable sidebar itself (phase 2).
- Dark mode *toggle* / persistence (tokens are defined now, the
  switch UI comes later).
- Touching `site/` (already has its own real Tailwind + shadcn setup)
  or the dead `App.tsx`/`views/` prototype.

## Approach

Chosen: **Tailwind v4 (native Vite plugin) + shadcn/ui CLI (`neutral`
base) + selected 21st.dev blocks adapted as source**, over two
rejected alternatives (Tailwind v3 classic — fights the CLI's current
default for no benefit; a non-Tailwind component library like
Mantine/Chakra — contradicts the explicit shadcn/21st.dev ask). See
prior chat discussion for full trade-off writeup.

### 1. Tooling migration

- Remove from `frontend/index.html`:
  - `<script src="https://cdn.tailwindcss.com"></script>` and its
    inline `tailwind.config = {...}` block.
  - The `<script type="importmap">` block that loads
    `react`/`react-dom`/etc. from esm.sh, and the
    `@react-refresh`/`@vite/client` inline bootstrap scripts (Vite's
    own plugin injects what's needed at dev time; these are
    leftover/duplicated).
- Add `tailwindcss` + `@tailwindcss/vite` as devDependencies; wire the
  Vite plugin into `vite.config.ts` alongside the existing `react()`
  plugin.
- Create `src/styles/globals.css` as the single Tailwind entry
  (`@import "tailwindcss";` + `@theme`/`:root` token blocks — see
  below), imported once from `index.tsx`.
- Run `npx shadcn@latest init`, base color `neutral`, TypeScript,
  pointing at the Vite/React setup. This generates `components.json`
  and wires `src/lib/utils.ts` (the `cn()` helper).
- Repoint the existing (currently unused — verified via repo-wide
  grep, no file imports `@/...` today) `@/*` tsconfig/vite path alias
  from project-root to `./src/*`, matching shadcn's convention. New
  code goes under `src/`; nothing existing breaks since the alias has
  zero current consumers.

### 2. Design tokens

CSS variables in `src/styles/globals.css`, shadcn-convention names
(`--background`, `--foreground`, `--card`, `--primary`,
`--primary-foreground`, `--muted`, `--muted-foreground`, `--border`,
`--ring`, `--destructive`, etc.), defined for both `:root` (light) and
`.dark` (dark).

- **Color**: neutral gray/black/white scale as the base (shadcn
  `neutral` preset) for backgrounds, borders, text, chrome. One accent
  — a muted/burnt orange (darker, lower-chroma than the current
  `#FE8330`) — reserved for primary actions, links, and focus rings.
  Semantic colors (success/warning/destructive/info) stay separate
  from the accent, used only for status badges/pills, not decoration.
- **Typography**: Inter (Google Fonts, `display=swap`), set as
  `--font-sans`. One documented type scale (e.g. `xs/sm/base/lg/xl/
  2xl/3xl` mapped to specific size+line-height pairs) — pages in
  phase 3 must draw from this scale rather than inventing sizes.
- **Spacing/density**: 4px-based spacing scale (Tailwind's default
  already is this) plus a short written convention for the recurring
  cases — page padding, card padding, gap between stat tiles, table
  row height — so phase 3 has a single source of truth instead of
  each page picking its own numbers (this is the "escala/zoom"
  inconsistency the user flagged).

### 3. Component kit

Via `shadcn` CLI (official primitives, unmodified):
`button`, `input`, `select`, `dialog`, `dropdown-menu`, `table`,
`tabs`, `tooltip`, `sheet`, `avatar`, `separator`, `skeleton`.

Adapted from the 21st.dev catalog (fetched via `mcp__21st__get_component`
during implementation, not during this design step) as a starting
point, then restyled to the tokens above:

| Purpose | Candidate | id | author |
|---|---|---|---|
| Collapsible sidebar nav (base for phase 2) | Sidebar Nav Group | 24865 | felipemenezes098 |
| Data table w/ sort+filter+pagination+row actions | Complex Data Table | 22177 | felipemenezes098 |
| Dashboard KPI tile | KPI Card | 6537 | nayan_radadiya6 |
| Status pill | Status Badge | 521 | serafimcloud |

(21st.dev's own theme catalog had nothing usable for "neutral
professional dashboard" — confirmed via search — so the palette is
hand-defined per the tokens above rather than imported wholesale.)

### 4. Visual proof route

A dev-only route, e.g. `/dev/design-system` (guarded so it's not
reachable/linked in production — simplest: only registered when
`import.meta.env.DEV`), rendering the token palette, type scale, and
every component from the kit together on one page. This is how we
validate the direction before phase 2/3 touch real screens, and it is
deleted once phase 3 is complete and the real pages are the living
proof.

## Testing / validation

- `npm run build` must succeed (no missing Tailwind classes, no
  broken imports from the `index.html` cleanup).
- Manually load `/dev/design-system` in the running dev server and
  visually compare against the reference screenshots for tone
  (neutral, low-color, dense-but-legible).
- Spot-check that `/login`, `/empresa`, `/admin` still render at all
  post-migration (they're unstyled/using old ad-hoc classes until
  phase 3, but must not be broken/blank — this phase must not regress
  anything currently working).
- `console --errors` clean on the above routes (no Tailwind runtime
  warnings, no missing-module errors from the import map removal).

## Risks

- React 19 + Radix UI (shadcn's underlying primitives) peer-dependency
  warnings are possible; resolve with `--legacy-peer-deps` or explicit
  overrides in `package.json` if `npm install` refuses, rather than
  downgrading React.
- Removing the import map means anything that assumed those globals
  (e.g. `window.React`) breaks — grep for `window.React`/global usage
  before deleting, fix any stray consumers.
