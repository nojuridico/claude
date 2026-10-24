# Design System Foundation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the Tailwind-via-CDN hack in `frontend/` with a real Tailwind v4 build, install shadcn/ui, define sober design tokens (light+dark), and seed a starter component kit (shadcn CLI primitives + 4 blocks adapted from 21st.dev) — proven on an isolated dev-only route, with zero visual change to any of the 74 real Admin/Empresa pages.

**Architecture:** Tailwind v4's native Vite plugin replaces the CDN `<script>`. All of the *old* CDN config's custom theme (colors `primary`/`secondary`/`accent`/`ink`/`paper`/`paper-soft`, the purple→orange/violet→orange/fuchsia→orange/indigo→orange redirects, and the `display`/`script` font families) is ported **verbatim** into the new build so none of the 74 pages change appearance. The *new* shadcn-convention tokens (`background`, `foreground`, `card`, `muted`, `secondary`, `destructive`, `border`, etc.) are defined fresh at `:root`/`.dark` since nothing in the codebase currently uses those class names. Two names collide between old and new conventions — `primary` and `accent` — so their new, sober values live in a separate `.ds` (design-system) scope class instead of `:root`, leaving the unscoped/global values exactly as they are today. Only content inside `.ds` (the new proof page, and later phases when they explicitly opt in) sees the new palette.

**Tech Stack:** Vite 6, React 19, Tailwind CSS v4 (`@tailwindcss/vite`), shadcn/ui CLI (`neutral` base, CSS variables mode), 21st.dev MCP for 4 seed components, TanStack Table (pulled in by the data-table block).

**Spec:** `docs/superpowers/specs/2026-08-19-design-system-foundation-design.md`

## Global Constraints

- Repo root for all commands below: `/Users/hyago/Documents/nojuridico/nojuridico`. All file paths are relative to this root unless stated otherwise.
- Scope is `frontend/` only. Do not touch `site/`, `backend/`, or the dead `frontend/App.tsx` / `frontend/views/` prototype.
- Do not touch `frontend/src/Admin/**`, `frontend/src/Empresa/**`, `frontend/src/LandingPage.tsx`, `frontend/src/UnifiedLoginPage.tsx`, or any other currently-mounted page/layout. Every task in this plan only adds new files or edits `index.html` / `index.tsx` / `vite.config.ts` / `tsconfig.json` / adds new files under `frontend/src/components`, `frontend/src/styles`, `frontend/src/lib`.
- After every task, run `npm run build` (inside `frontend/`) and confirm it exits 0 before moving to the next task.
- No unit test framework exists in `frontend/` today (confirmed: no test script in `package.json`, no vitest/jest config) — do not introduce one as a side effect of this work. Verification is: build succeeds, dev server renders the routes listed in each task with a clean `console --errors`, manual visual check where noted. This matches the spec's own "Testing / validation" section.
- Base URL for the dev server is `http://localhost:3000` (falls back to next free port — check the `npm run dev` output, e.g. it was `3001` last time this ran).
- Node/npm are already available in this environment (confirmed: Node v24.13.1, npm 11.8.0). `npx` is used for one-off CLI tools (shadcn) so nothing extra needs global install.

---

### Task 1: Tailwind v4 build + legacy token preservation

**Files:**
- Modify: `frontend/index.html`
- Modify: `frontend/vite.config.ts`
- Create: `frontend/src/styles/globals.css`
- Modify: `frontend/index.tsx`
- Modify: `frontend/package.json` (via npm install, not hand-edited)

**Interfaces:**
- Produces: `frontend/src/styles/globals.css` — the single Tailwind entry point, imported once from `index.tsx`. Later tasks (2, 3) append to this file; do not create a second CSS entry point.

- [ ] **Step 1: Install Tailwind v4 and its Vite plugin**

```bash
cd frontend
npm install tailwindcss @tailwindcss/vite
```

- [ ] **Step 2: Wire the Tailwind Vite plugin**

Edit `frontend/vite.config.ts`. Current content:

```ts
import path from 'path';
import { defineConfig, loadEnv } from 'vite';
import react from '@vitejs/plugin-react';

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, '.', '');
    return {
      server: {
        port: 3000,
        host: '0.0.0.0',
        proxy: {
          '/storage': {
            target: env.VITE_BACKEND_ORIGIN || 'http://localhost:8001',
            changeOrigin: true,
          },
        },
      },
      plugins: [react()],
      define: {
        'process.env.API_KEY': JSON.stringify(env.GEMINI_API_KEY),
        'process.env.GEMINI_API_KEY': JSON.stringify(env.GEMINI_API_KEY)
      },
      resolve: {
        alias: {
          '@': path.resolve(__dirname, '.'),
        }
      }
    };
});
```

Replace it with:

```ts
import path from 'path';
import { defineConfig, loadEnv } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, '.', '');
    return {
      server: {
        port: 3000,
        host: '0.0.0.0',
        proxy: {
          '/storage': {
            target: env.VITE_BACKEND_ORIGIN || 'http://localhost:8001',
            changeOrigin: true,
          },
        },
      },
      plugins: [react(), tailwindcss()],
      define: {
        'process.env.API_KEY': JSON.stringify(env.GEMINI_API_KEY),
        'process.env.GEMINI_API_KEY': JSON.stringify(env.GEMINI_API_KEY)
      },
      resolve: {
        alias: {
          '@': path.resolve(__dirname, './src'),
        }
      }
    };
});
```

(The `@` alias now points at `./src` instead of the project root — confirmed via repo-wide grep that no file currently imports through `@/...`, so this is a no-op for existing code and sets up the convention shadcn's CLI expects in Task 2.)

- [ ] **Step 3: Create `frontend/src/styles/globals.css` with the legacy theme ported 1:1**

This preserves every custom Tailwind color/font the CDN config declared, so none of the 74 real pages change appearance. Values are copied verbatim from the `tailwind.config` block currently inline in `frontend/index.html` (lines 13-52).

```css
@import "tailwindcss";

@theme {
  /* --- legacy theme, ported verbatim from the old CDN config so existing
     pages (49 files use bg-primary/border-primary/ring-primary, 11 use
     bg-accent/text-accent/border-accent, 45 use purple/violet/fuchsia/indigo
     classes) render identically until their dedicated Phase 3 migration --- */
  --color-primary: #0A05A1;
  --color-secondary: #FFFFFF;
  --color-accent: #FE8330;
  --color-ink: #18130f;
  --color-paper: #f5eee8;
  --color-paper-soft: #fbf6f1;

  --color-purple-50: #fff7ed;
  --color-purple-100: #ffedd5;
  --color-purple-200: #fed7aa;
  --color-purple-300: #fdba74;
  --color-purple-400: #fb923c;
  --color-purple-500: #f97316;
  --color-purple-600: #ea580c;
  --color-purple-700: #c2410c;
  --color-purple-800: #9a3412;
  --color-purple-900: #7c2d12;

  --color-violet-50: #fff7ed;
  --color-violet-100: #ffedd5;
  --color-violet-200: #fed7aa;
  --color-violet-300: #fdba74;
  --color-violet-400: #fb923c;
  --color-violet-500: #f97316;
  --color-violet-600: #ea580c;
  --color-violet-700: #c2410c;
  --color-violet-800: #9a3412;
  --color-violet-900: #7c2d12;

  --color-fuchsia-50: #fff7ed;
  --color-fuchsia-100: #ffedd5;
  --color-fuchsia-200: #fed7aa;
  --color-fuchsia-300: #fdba74;
  --color-fuchsia-400: #fb923c;
  --color-fuchsia-500: #f97316;
  --color-fuchsia-600: #ea580c;
  --color-fuchsia-700: #c2410c;
  --color-fuchsia-800: #9a3412;
  --color-fuchsia-900: #7c2d12;

  --color-indigo-50: #fff7ed;
  --color-indigo-100: #ffedd5;
  --color-indigo-200: #fed7aa;
  --color-indigo-300: #fdba74;
  --color-indigo-400: #fb923c;
  --color-indigo-500: #f97316;
  --color-indigo-600: #ea580c;
  --color-indigo-700: #c2410c;
  --color-indigo-800: #9a3412;
  --color-indigo-900: #7c2d12;

  --font-display: "Funnel Display", system-ui, sans-serif;
  --font-script: "Fraunces", Georgia, serif;
}
```

Note: `frontend/index.html`'s hand-written `<style>` block (the `.nj-*`, `.admin-panel`, `.empresa-panel` rules, lines 55-411) stays exactly where it is — do not move or edit it in this task. It depends on the legacy `--color-primary`/`--color-accent` utilities defined above and on raw `--nj-*` CSS vars declared inside that same `<style>` block, both of which remain intact.

- [ ] **Step 4: Import the new stylesheet and remove the CDN/import-map tags from `index.html`**

In `frontend/index.tsx`, add as the first line:

```tsx
import './src/styles/globals.css';
```

In `frontend/index.html`, remove these three things (keep everything else, including the big `<style>` block and the Funnel Display/Fraunces `<link>`):

1. Lines 10-52 — the `<script src="https://cdn.tailwindcss.com"></script>` tag and the entire inline `<script>tailwind.config = {...}</script>` block that follows it.
2. Lines 412-428 — the `<script type="importmap">...</script>` block (React/lucide-react/recharts/etc. loaded from esm.sh — redundant with the npm-installed versions already in `package.json`).
3. Line 429 — `<link rel="stylesheet" href="/index.css">` (dangling reference; no such file exists anywhere in the repo, confirmed via repo-wide search).

Leave the `<script src="https://cdnjs.cloudflare.com/ajax/libs/dompurify/3.0.6/purify.min.js"></script>` tag (line 11) in place — DOMPurify is a real runtime dependency used for sanitization, unrelated to this migration.

- [ ] **Step 5: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0, no Tailwind/PostCSS errors, no "module not found" errors from the removed import map.

- [ ] **Step 6: Verify existing pages are visually unchanged**

```bash
cd frontend
npm run dev
```

Open (in a browser or via the `run` skill's chromium-cli pattern if available) `/`, `/login`, `/empresa`, `/admin` against the running backend (`php artisan serve` on port 8000, per the earlier session). Confirm:
- Each route renders its layout (sidebar/header/content), not a blank page.
- Colors/spacing look the same as before this task (any accent color is still the original bright orange/blue — the sober palette lands in Task 3, scoped to `.ds`, and doesn't apply here).
- No new console errors.

- [ ] **Step 7: Commit**

```bash
git add frontend/index.html frontend/index.tsx frontend/vite.config.ts frontend/package.json frontend/package-lock.json frontend/src/styles/globals.css
git commit -m "$(cat <<'EOF'
build: replace Tailwind CDN with real Tailwind v4 build

Removes the cdn.tailwindcss.com script tag and the esm.sh React
import map from index.html, replacing them with a proper
@tailwindcss/vite build. The old CDN config's custom theme (colors,
font families) is ported 1:1 into the new @theme block so none of
the existing pages change appearance.
EOF
)"
```

---

### Task 2: shadcn/ui init + base primitives

**Files:**
- Create: `frontend/components.json`
- Create: `frontend/src/lib/utils.ts`
- Create: `frontend/src/components/ui/button.tsx`, `input.tsx`, `select.tsx`, `dialog.tsx`, `dropdown-menu.tsx`, `table.tsx`, `tabs.tsx`, `tooltip.tsx`, `sheet.tsx`, `avatar.tsx`, `separator.tsx`, `skeleton.tsx`, `card.tsx`, `badge.tsx`
- Modify: `frontend/tsconfig.json`
- Modify: `frontend/package.json` (via npm install, not hand-edited)

**Interfaces:**
- Consumes: `frontend/src/styles/globals.css` (from Task 1) — the CLI appends its own token block to this file (see Step 2 note).
- Produces: `frontend/src/lib/utils.ts` exporting `cn(...inputs: ClassValue[]): string` — every component in Tasks 4-6 imports this for conditional className merging.

- [ ] **Step 1: Update the `@/*` path alias to point at `src/`**

Edit `frontend/tsconfig.json`, change:

```json
    "paths": {
      "@/*": [
        "./*"
      ]
    },
```

to:

```json
    "paths": {
      "@/*": [
        "./src/*"
      ]
    },
```

(Matches the `vite.config.ts` alias already updated in Task 1 Step 2.)

- [ ] **Step 2: Run shadcn init**

```bash
cd frontend
npx shadcn@latest init -d
```

`-d` accepts the CLI's defaults non-interactively. After it finishes, open the generated `frontend/components.json` and confirm/edit it to match exactly:

```json
{
  "$schema": "https://ui.shadcn.com/schema.json",
  "style": "new-york",
  "rsc": false,
  "tsx": true,
  "tailwind": {
    "config": "",
    "css": "src/styles/globals.css",
    "baseColor": "neutral",
    "cssVariables": true,
    "prefix": ""
  },
  "aliases": {
    "components": "@/components",
    "utils": "@/lib/utils",
    "ui": "@/components/ui",
    "lib": "@/lib",
    "hooks": "@/hooks"
  },
  "iconLibrary": "lucide"
}
```

The CLI will have appended its own `@theme inline { ... }` / `:root { ... }` / `.dark { ... }` token block to `frontend/src/styles/globals.css`, below the `@theme { ... }` block from Task 1. Leave that generated block as-is for now — Task 3 edits it to add the sober `.ds`-scoped values and the new semantic tokens (success/warning/info).

- [ ] **Step 3: Add the base primitives**

```bash
cd frontend
npx shadcn@latest add button input select dialog dropdown-menu table tabs tooltip sheet avatar separator skeleton card badge --yes
```

This creates the 14 files listed above under `frontend/src/components/ui/`, and installs whatever Radix/CVA/etc. packages each one needs (into `frontend/package.json` automatically — do not hand-edit dependencies here).

- [ ] **Step 4: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0. If it fails on a peer-dependency conflict (React 19 + Radix), re-run the failing `npm install` step with `--legacy-peer-deps` rather than downgrading React — note in the commit message if this was needed.

- [ ] **Step 5: Commit**

```bash
git add frontend/components.json frontend/tsconfig.json frontend/src/lib/utils.ts frontend/src/components/ui frontend/src/styles/globals.css frontend/package.json frontend/package-lock.json
git commit -m "$(cat <<'EOF'
feat: install shadcn/ui base primitives

Initializes shadcn/ui (neutral base, CSS variables mode) and adds the
14 primitives the new component kit builds on: button, input, select,
dialog, dropdown-menu, table, tabs, tooltip, sheet, avatar, separator,
skeleton, card, badge.
EOF
)"
```

---

### Task 3: Sober design tokens (`.ds` scope) + typography/spacing guide

**Files:**
- Modify: `frontend/src/styles/globals.css`
- Modify: `frontend/index.html` (add Inter font link)
- Create: `docs/design-system-guide.md`

**Interfaces:**
- Consumes: the `@theme inline` / `:root` / `.dark` block shadcn's CLI generated in Task 2.
- Produces: the `.ds` class — any subtree wrapped in `<div className="ds">` (or `"ds dark"` for the dark variant) renders with the new sober palette and Inter typography. Task 6's proof page is the first consumer.

- [ ] **Step 1: Add the Inter font link**

In `frontend/index.html`, next to the existing Funnel Display/Fraunces `<link rel="stylesheet" ...>` tag, add:

```html
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
```

- [ ] **Step 2: Add the new semantic tokens and the `.ds` scope**

Append to `frontend/src/styles/globals.css` (after the shadcn-generated block from Task 2):

```css
@theme inline {
  --color-success: var(--success);
  --color-success-foreground: var(--success-foreground);
  --color-warning: var(--warning);
  --color-warning-foreground: var(--warning-foreground);
  --color-info: var(--info);
  --color-info-foreground: var(--info-foreground);
  --font-sans-ds: var(--font-sans-ds-value);
}

:root {
  --success: #16a34a;
  --success-foreground: #ffffff;
  --warning: #ca8a04;
  --warning-foreground: #ffffff;
  --info: #2563eb;
  --info-foreground: #ffffff;
  --font-sans-ds-value: 'Inter', ui-sans-serif, system-ui, -apple-system, sans-serif;
}

.dark {
  --success: #22c55e;
  --success-foreground: #052e13;
  --warning: #eab308;
  --warning-foreground: #2b1d02;
  --info: #3b82f6;
  --info-foreground: #05173a;
}

/*
 * Design-system scope. `primary` and `accent` collide with the legacy
 * brand tokens ported in Task 1 (49 files use bg-primary/border-primary,
 * 11 use bg-accent/text-accent, expecting the OLD blue/bright-orange
 * values) — so the new, sober values are scoped to `.ds` instead of
 * :root, and only apply to subtrees that explicitly opt in.
 */
.ds {
  --primary: #c2540c;
  --primary-foreground: #ffffff;
  --accent: #f4f4f5;
  --accent-foreground: #18181b;
  --ring: #c2540c;
}

.dark .ds {
  --primary: #e2762a;
  --primary-foreground: #1a0f00;
  --accent: #27272a;
  --accent-foreground: #fafafa;
  --ring: #e2762a;
}

.ds,
.ds * {
  font-family: var(--font-sans-ds-value);
}
```

(`--primary`/`--accent`/`--ring` here are the *runtime* CSS custom properties shadcn's `@theme inline` block from Task 2 already maps `--color-primary`/`--color-accent`/`--color-ring` to — i.e. `bg-primary` etc. resolve through them. Overriding the custom property inside `.ds` is enough; no change needed to the shadcn-generated `@theme inline` block itself.)

- [ ] **Step 3: Write the spacing/typography guide**

Create `docs/design-system-guide.md`:

```markdown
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

Base `--radius: 0.5rem` (8px), shadcn derives `sm`/`md`/`lg` from it via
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
```

- [ ] **Step 4: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0.

- [ ] **Step 5: Commit**

```bash
git add frontend/index.html frontend/src/styles/globals.css docs/design-system-guide.md
git commit -m "$(cat <<'EOF'
feat: sober design tokens scoped to .ds, spacing/typography guide

Adds success/warning/info semantic tokens globally, and scopes the new
sober primary/accent values to a .ds class so they don't collide with
the legacy brand colors 60 existing files still depend on. Documents
the type scale and spacing conventions phase 3 will apply page-wide.
EOF
)"
```

---

### Task 4: Adapt 21st.dev sidebar nav group + status badge

**Files:**
- Create: `frontend/src/components/ui/sidebar-nav-group.tsx`
- Create: `frontend/src/components/ui/status-badge.tsx`

**Interfaces:**
- Consumes: `cn()` from `frontend/src/lib/utils.ts` (Task 2); `Badge` primitive from `frontend/src/components/ui/badge.tsx` (Task 2) if `status-badge.tsx` builds on it.
- Produces: `SidebarNavGroup` component (collapsible nav group — exact prop names come from whatever 21st.dev returns; document them in this file's own top-of-file comment once fetched) and `StatusBadge` component. Task 6 imports both by these file paths.

- [ ] **Step 1: Fetch the sidebar nav group source**

Call `mcp__21st__get_component` with `id: 24865` (Sidebar Nav Group, by felipemenezes098). The result includes the component source, a demo/usage example, the install command, and registry dependencies.

- [ ] **Step 2: Adapt and save**

Save the component source to `frontend/src/components/ui/sidebar-nav-group.tsx`, adapting it:
- Replace any import path from the demo (e.g. `@/registry/...`) with our real paths: `@/lib/utils` for `cn`, `@/components/ui/*` for any shadcn primitive it depends on (button, separator, tooltip — whichever it actually uses).
- Replace any hardcoded hex colors or Tailwind color classes (e.g. `bg-zinc-900`, `text-blue-500`) with our token-backed classes: `bg-background`, `bg-muted`, `text-muted-foreground`, `bg-accent` (hover), `text-accent-foreground`, `border-border`, `text-primary`/`bg-primary` for the active-item indicator.
- If the demo used `lucide-react` icons, keep those imports as-is (already an installed dependency).
- Run whatever install command `get_component` returned for any registry dependency not already installed (e.g. if it needs a Radix package not pulled in by Task 2's primitives).

- [ ] **Step 3: Fetch the status badge source**

Call `mcp__21st__get_component` with `id: 521` (Status Badge, by serafimcloud).

- [ ] **Step 4: Adapt and save**

Save to `frontend/src/components/ui/status-badge.tsx`, same adaptation rules as Step 2: real import paths, token-backed classes. Map its variant colors to our semantic tokens: success→`bg-success`/`text-success-foreground`, warning→`bg-warning`/`text-warning-foreground`, destructive→`bg-destructive`/`text-destructive-foreground`, neutral/default→`bg-muted`/`text-muted-foreground`, info→`bg-info`/`text-info-foreground`.

- [ ] **Step 5: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0. If `get_component` returned `structuredContent.locked=true` or `found=false` for either id (paywall/not-found on the free tier), stop and report this to the user instead of guessing at a substitute — do not fabricate a component under that ID's name.

- [ ] **Step 6: Commit**

```bash
git add frontend/src/components/ui/sidebar-nav-group.tsx frontend/src/components/ui/status-badge.tsx frontend/package.json frontend/package-lock.json
git commit -m "$(cat <<'EOF'
feat: add sidebar nav group + status badge components

Adapted from 21st.dev (ids 24865, 521), restyled to the .ds token
scope from Task 3 instead of their original hardcoded colors.
EOF
)"
```

---

### Task 5: Adapt 21st.dev KPI card + complex data table

**Files:**
- Create: `frontend/src/components/ui/kpi-card.tsx`
- Create: `frontend/src/components/ui/data-table.tsx`

**Interfaces:**
- Consumes: `cn()` from `frontend/src/lib/utils.ts`; `Card`/`Table`/`Badge` primitives from Task 2.
- Produces: `KpiCard` and `DataTable` components, same file-path-as-interface convention as Task 4. Task 6 imports both.

- [ ] **Step 1: Fetch the KPI card source**

Call `mcp__21st__get_component` with `id: 6537` (KPI Card, by nayan_radadiya6).

- [ ] **Step 2: Adapt and save**

Save to `frontend/src/components/ui/kpi-card.tsx`. Same adaptation rules as Task 4: real `@/...` import paths, token-backed classes (`bg-card`, `text-card-foreground`, `text-muted-foreground` for the label, `text-primary` or a semantic token for the trend indicator depending on what it represents). Card padding should follow the guide from Task 3 (`p-4` for this compact tile use case, per `docs/design-system-guide.md`).

- [ ] **Step 3: Fetch the data table source**

Call `mcp__21st__get_component` with `id: 22177` (Complex Data Table, by felipemenezes098).

- [ ] **Step 4: Install its dependency and adapt**

Run whatever install command `get_component` returned (expect `@tanstack/react-table`, given this is a TanStack-based table per the survey; confirm from the tool's actual output rather than assuming the package name/version). Save the adapted source to `frontend/src/components/ui/data-table.tsx`, same token-backed-class adaptation as before (row hover → `hover:bg-muted`, header → `bg-muted/50` or `border-border` per what the source actually does, selected-row → `bg-accent`). Follow the table row height convention from `docs/design-system-guide.md` (`py-3` cells).

- [ ] **Step 5: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0. Same "stop and report, don't fabricate" rule as Task 4 Step 5 if either id is locked/not-found.

- [ ] **Step 6: Commit**

```bash
git add frontend/src/components/ui/kpi-card.tsx frontend/src/components/ui/data-table.tsx frontend/package.json frontend/package-lock.json
git commit -m "$(cat <<'EOF'
feat: add KPI card + complex data table components

Adapted from 21st.dev (ids 6537, 22177), restyled to the .ds token
scope from Task 3 instead of their original hardcoded colors.
EOF
)"
```

---

### Task 6: `/dev/design-system` proof page

**Files:**
- Create: `frontend/src/DesignSystemPage.tsx`
- Modify: `frontend/index.tsx`

**Interfaces:**
- Consumes: every component from Tasks 2, 4, 5 (`Button`, `Input`, `Select`, `Dialog`, `DropdownMenu`, `Table`, `Tabs`, `Tooltip`, `Sheet`, `Avatar`, `Separator`, `Skeleton`, `Card`, `Badge`, `SidebarNavGroup`, `StatusBadge`, `KpiCard`, `DataTable`).

- [ ] **Step 1: Write the proof page**

Create `frontend/src/DesignSystemPage.tsx`:

```tsx
import React from 'react';
import { Button } from './components/ui/button';
import { Input } from './components/ui/input';
import { Card, CardContent, CardHeader, CardTitle } from './components/ui/card';
import { Badge } from './components/ui/badge';
import { Separator } from './components/ui/separator';
import { Avatar, AvatarFallback } from './components/ui/avatar';
import { Skeleton } from './components/ui/skeleton';
import {
  Tabs,
  TabsContent,
  TabsList,
  TabsTrigger,
} from './components/ui/tabs';
import { StatusBadge } from './components/ui/status-badge';
import { KpiCard } from './components/ui/kpi-card';
import { SidebarNavGroup } from './components/ui/sidebar-nav-group';
import { DataTable } from './components/ui/data-table';

const TYPE_SCALE = [
  ['text-xs', '12px / 16px'],
  ['text-sm', '14px / 20px'],
  ['text-base', '16px / 24px'],
  ['text-lg', '18px / 28px'],
  ['text-xl', '20px / 28px'],
  ['text-2xl', '24px / 32px'],
  ['text-3xl', '30px / 36px'],
] as const;

const SWATCHES = [
  ['background', 'bg-background border border-border'],
  ['foreground', 'bg-foreground'],
  ['card', 'bg-card border border-border'],
  ['primary', 'bg-primary'],
  ['secondary', 'bg-secondary border border-border'],
  ['muted', 'bg-muted'],
  ['accent', 'bg-accent border border-border'],
  ['destructive', 'bg-destructive'],
  ['success', 'bg-success'],
  ['warning', 'bg-warning'],
  ['info', 'bg-info'],
] as const;

const DesignSystemPage: React.FC = () => {
  return (
    <div className="ds min-h-screen bg-background text-foreground p-6 space-y-6">
      <div>
        <h1 className="text-2xl font-semibold">Design system — prova visual</h1>
        <p className="text-sm text-muted-foreground">
          Rota de desenvolvimento apenas ({'`'}import.meta.env.DEV{'`'}). Não faz parte do app real.
        </p>
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Paleta</CardTitle>
        </CardHeader>
        <CardContent className="grid grid-cols-2 sm:grid-cols-4 gap-4">
          {SWATCHES.map(([name, cls]) => (
            <div key={name} className="space-y-2">
              <div className={`h-12 rounded-md ${cls}`} />
              <div className="text-xs text-muted-foreground">{name}</div>
            </div>
          ))}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Tipografia</CardTitle>
        </CardHeader>
        <CardContent className="space-y-2">
          {TYPE_SCALE.map(([cls, spec]) => (
            <div key={cls} className={cls}>
              {cls} — {spec} — O rato roeu a roupa do rei de Roma
            </div>
          ))}
        </CardContent>
      </Card>

      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <KpiCard label="Documentos" value="20" hint="17 internos · 3 externos" />
        <KpiCard label="Aguardando assinatura" value="13" hint="Aguarda assinatura" />
        <KpiCard label="Riscos" value="2" hint="Risco declarado" />
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Componentes</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="flex flex-wrap items-center gap-3">
            <Button>Primário</Button>
            <Button variant="secondary">Secundário</Button>
            <Button variant="outline">Outline</Button>
            <Button variant="ghost">Ghost</Button>
            <Button variant="destructive">Destrutivo</Button>
          </div>
          <div className="flex flex-wrap items-center gap-3">
            <Badge>Default</Badge>
            <StatusBadge status="success">Assinado</StatusBadge>
            <StatusBadge status="warning">Em revisão</StatusBadge>
            <StatusBadge status="destructive">Vencido</StatusBadge>
          </div>
          <Input placeholder="Buscar por título, parte ou metadados..." className="max-w-sm" />
          <div className="flex items-center gap-3">
            <Avatar>
              <AvatarFallback>GN</AvatarFallback>
            </Avatar>
            <Separator orientation="vertical" className="h-8" />
            <Skeleton className="h-8 w-32" />
          </div>
          <Tabs defaultValue="a">
            <TabsList>
              <TabsTrigger value="a">Aba A</TabsTrigger>
              <TabsTrigger value="b">Aba B</TabsTrigger>
            </TabsList>
            <TabsContent value="a">Conteúdo A</TabsContent>
            <TabsContent value="b">Conteúdo B</TabsContent>
          </Tabs>
        </CardContent>
      </Card>

      <div className="grid grid-cols-1 lg:grid-cols-[240px_1fr] gap-4">
        <Card className="p-2">
          <SidebarNavGroup
            label="Central Jurídica"
            items={[
              { label: 'Dashboard', href: '#' },
              { label: 'Documentos', href: '#' },
              { label: 'Partes', href: '#' },
            ]}
          />
        </Card>
        <Card>
          <CardContent className="pt-6">
            <DataTable
              columns={[
                { accessorKey: 'nome', header: 'Documento' },
                { accessorKey: 'status', header: 'Status' },
              ]}
              data={[
                { nome: 'Termo de Confidencialidade', status: 'Em execução' },
                { nome: 'Contrato de Prestação de Serviços', status: 'Finalizado' },
              ]}
            />
          </CardContent>
        </Card>
      </div>
    </div>
  );
};

export default DesignSystemPage;
```

If any imported component's actual prop names differ from what's used above (they were only fixed once fetched in Tasks 4-5), adjust this file's usage to match — the component files are the source of truth for their own prop signatures, not this page.

- [ ] **Step 2: Register the dev-only route**

In `frontend/index.tsx`, add the import and a branch guarded by `import.meta.env.DEV`, placed before the final `LandingPage` fallback:

```tsx
import DesignSystemPage from './src/DesignSystemPage';
```

```tsx
  if (import.meta.env.DEV && path.startsWith('/dev/design-system')) {
    return <DesignSystemPage />;
  }
```

- [ ] **Step 3: Verify in the browser**

```bash
cd frontend
npm run dev
```

Load `/dev/design-system`. Confirm:
- Neutral background/cards, sober burnt-orange primary buttons/focus rings, legible type scale, all listed components render without throwing.
- `console --errors` (or equivalent) is clean.
- Visually compare against the two reference screenshots from the original request — same register: dense, low-color, professional.

- [ ] **Step 4: Verify production build still excludes/includes the route correctly**

```bash
cd frontend
npm run build
npm run preview
```

Confirm `/dev/design-system` in the preview build behaves per `import.meta.env.DEV` (Vite sets this `false` in production builds — the route should NOT render `DesignSystemPage`, and should fall through to whatever the next branch in `index.tsx` handles, i.e. `LandingPage`). This is the guard the spec calls for ("not reachable/linked in production").

- [ ] **Step 5: Commit**

```bash
git add frontend/src/DesignSystemPage.tsx frontend/index.tsx
git commit -m "$(cat <<'EOF'
feat: add /dev/design-system visual proof page

Dev-only route (gated on import.meta.env.DEV) rendering every token
and component from the new design system foundation together, so the
direction can be validated before phase 2 (navigation shell) and
phase 3 (page-by-page migration) touch any real screen.
EOF
)"
```

## Self-review notes

- **Spec coverage:** tooling migration (Task 1), tokens light+dark (Tasks 1 & 3), component kit shadcn+21st.dev (Tasks 2, 4, 5), visual proof route (Task 6) — all four spec goals have a task. Non-goals (real pages, sidebar, dark mode toggle) are respected — nothing in this plan edits `src/Admin`, `src/Empresa`, or adds a dark-mode switch UI.
- **New finding beyond the spec, disclosed here:** the spec didn't anticipate that `primary` and `accent` are actively used Tailwind class names across 49 and 11 files respectively (with the OLD blue/bright-orange meaning) — a direct collision with shadcn's own convention for those same names. Resolved via the `.ds` scope (Task 3) so old pages are provably unaffected rather than silently shifting color app-wide.
- **Type consistency:** `cn()` (Task 2) is the one utility every later component imports — consistent path (`@/lib/utils`) used throughout. `.ds` is the one scope class every new-kit consumer (Task 6) wraps itself in — consistent name used throughout Tasks 3 and 6.
