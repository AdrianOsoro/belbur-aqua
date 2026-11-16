# ADR-0001: Keep screens consistent with a small UI kit and a design-rules test

**Status:** Accepted, and built on 16 November 2026 (see "As built" at the end)
**Date:** 16 November 2026
**Deciders:** The owner (administrator and developer)

## Context

The app has about 100 Blade views (roughly 19,000 lines), most of them Livewire single-file components. The shared kit has three parts:

- Six `x-ui` components: `notice`, `money`, `confirm`, `page-header`, `status-badge` and `tariff-gaps`.
- Flux.
- About 1,800 lines of `ba-*` rules in `resources/css/admin.css`.

Nothing written down says when to use which part. There is no CLAUDE.md or AGENTS.md, and nothing checks that the rules are followed.

Most code is written by AI agents (Claude, Codex) working in parallel in one tree. An agent copies whatever pattern sits nearest in the file it is editing, so drift spreads. The design review on 16 November 2026 found:

- **Errors:** shown in four or five styles. There were about 16 hand-built red boxes, and red text without `role="alert"`.
- **Tables:** four ways of building them, and about 20 that scrolled sideways on a phone instead of stacking (`ba-table-stack`).
- **Confirmations:** three styles. Actions that moved money used the browser's `confirm()` or had no check. One of them, "Supply restored", texted customers without saying so.
- **Money:** formatted three ways, including `number_format((float) …)`, against the project's no-floats rule.
- **Dark mode:** 112 `dark:` classes, although the app is forced light.
- **Small parts:** stat tiles three ways, empty states five ways, two toast systems. One of the toast systems (`Flux::toast`) rendered nowhere, so "Profile updated" never showed.
- **Two layouts:** the meter agent's layout does not load `admin.css`, so `ba-empty` was unstyled on the agent's phone.

Commits `ede0b4b`, `e5ee8ba`, `2a5243f` and `7e3d535` fixed most of this. Still left: 4 hand-built red boxes, 5 tables without the shared class, 9 `wire:confirm` uses (mostly sending texts), 23 `dark:` classes in starter-kit files the review didn't cover, and one money value formatted through a float. Without a guard, the same drift will come back at the same rate.

Constraints:

- One developer. The kit must be cheap to keep up.
- CI already runs Pest, Pint, PHPStan (including the components) and Playwright on every pull request.
- There is no design tool and no designer. The code is the design system.
- Go-live is about four weeks away, so a large migration is out.

## Decision

Make three changes together:

1. **Write the rules down** in a short "Building screens" guide that both Claude and Codex read. It gives one pattern per job:

   | Job | Use |
   |-----|-----|
   | Error, warning or result about the page | `x-ui.notice` with a variant |
   | Field error | `flux:error`, or nothing, because labelled Flux inputs already print their own |
   | Confirm money, a delete or customer texts | `x-ui.confirm` |
   | Amount | `x-ui.money` |
   | Status | `x-ui.status-badge` |
   | List of rows | `ba-table ba-table-stack` with `data-label` |
   | Date | `j M Y` |
   | Quantity | `Decimal::quantity` |

2. **Fill the gaps in the kit** with the parts the review found built several ways:
   - `x-ui.stat` for number tiles, optionally a filter button with `aria-pressed`.
   - `x-ui.empty` for empty states with a one-line hint.
   - The table, stack and empty rules move from `admin.css` to `app.css`, so they work in both layouts.

   Tables stay as markup with conventions, not a component. Each cell needs its own `data-label` and actions, and a wrapper would hide that and make it harder to read.

3. **Add a design-rules test**, `tests/Unit/DesignRulesTest.php`, that scans `resources/views`. It works like the existing `ArchitectureTest`: a failure means a change crossed a line, so look before relaxing it.
   - **Banned outright** (each is at zero today, checked on 16 November):
     - `Flux::toast`
     - the browser's own `confirm(` in markup (`onclick`, Alpine)
     - `ba-` classes from `admin.css` in agent screens (`meter-readings/*` and the agent layout), until point 2 moves them
   - **Ratcheted:** counts may only go down, from a baseline written in the test.
     - `dark:` classes: baseline 23, all in the passkey components and the two-factor setup modal from the starter kit
     - `number_format((float)` (money through floats): baseline 1, the disconnection threshold in `⚡disconnections`. Plain `number_format($count)` for whole numbers is fine and isn't counted.
     - hand-built `bg-red-50` boxes outside `components/ui`: baseline 4
     - `<table` without `ba-table` outside `documents/`: baseline 5
     - `wire:confirm`: baseline 9

     When one is fixed, the baseline in the test goes down with it.

## Options considered

### Option A: write the conventions down only

| Dimension | Assessment |
|-----------|------------|
| Complexity | Low |
| Cost | One page; a few minutes to keep current |
| Scalability | Poor: it depends on every agent reading it, and on every session |
| Team familiarity | High: plain text |

**Pros:** Fast. It also explains *why*, which a test can't.
**Cons:** Nothing enforces it. The drift above happened partly because patterns were copied from neighbouring files, and a document doesn't change what's in the neighbouring file.

### Option B: more shared components, without enforcement

| Dimension | Assessment |
|-----------|------------|
| Complexity | Medium |
| Cost | Two or three small components, and moving CSS between files |
| Scalability | Good for the parts covered; nothing for the rest |
| Team familiarity | High: same style as the existing `x-ui` components |

**Pros:** The right way becomes the easy way. One place to fix a style.
**Cons:** Components exist only if people use them. `x-ui.notice` already existed (124 uses) and 16 hand-built red boxes appeared anyway.

### Option C: a design-rules test in CI, alone

| Dimension | Assessment |
|-----------|------------|
| Complexity | Low: plain-text scans in Pest |
| Cost | About one file. A false positive costs an allowlist entry. |
| Scalability | Good: catches every agent on every pull request |
| Team familiarity | High: same shape as `ArchitectureTest` and the existing view-scanning tests |

**Pros:** Catches drift before merge, whoever wrote it. A ratchet allows the leftovers without hiding new cases.
**Cons:** Text scans are rough. They catch "`wire:confirm` was used", not "this action moves money", and they can't judge layout or contrast. Without components it only says no, never how.

### Option D: adopt a bigger design system (Flux Pro tables, or a component catalogue page)

| Dimension | Assessment |
|-----------|------------|
| Complexity | High |
| Cost | A licence, plus rewriting about 40 tables and the forms |
| Scalability | Good in the long run |
| Team familiarity | Low |

**Pros:** Richer ready-made parts (sorting, pagination, responsive tables).
**Cons:** A large migration four weeks before go-live. Every screen would need checking again, and the stacked-card behaviour on phones already exists and works.

## Trade-off analysis

A, B and C each fail alone, in different ways. Documentation without a check gets skipped. Components without a check get bypassed, as `x-ui.notice` shows. A check without components says no without saying how. Together they are cheap: one page, two components, one CSS move and one test file. Each covers the others' weak point. The doc explains the reason, the components make the right thing easy, and the test stops the wrong thing from being merged.

D answers a question nobody is asking yet. Today's problem is inconsistency, not missing features. Look at it again after go-live if real table needs appear (sorting, column choice).

The ratchet is the important detail in C. A strict ban would force the 42 remaining cases to be fixed first, delaying the guard. With no baseline, the guard never gets switched on. A ratchet guards from day one and records the debt as numbers in the test.

## Consequences

**Easier**
- New screens follow the kit by default. Agents see a failing test with a message pointing to the right component, rather than relying on whatever is nearby.
- A style change happens in one place: a notice, a stat tile, the table stacking.
- The agent's phone layout gets the same empty states and stacked tables as admin screens.

**Harder**
- A deliberate exception needs an allowlist entry with a reason. The printed documents in `documents/` are already excluded, because they have their own print CSS.
- Moving the `ba-table*` and `ba-empty` rules into `app.css` makes the agent's CSS slightly larger (a few hundred bytes gzipped).

**To revisit**
- The `wire:confirm` baseline of 9 is mostly sending texts. These cannot be recalled, so they should move to `x-ui.confirm` and the baseline should reach 0. That is a separate follow-up.
- Contrast (`text-zinc-400` on content) and tap sizes can't be checked reliably by a text scan. Leave them to review, or to a Playwright and axe check later.
- Revisit D after go-live.

## Action items

1. [ ] Write the "Building screens" table above into a guide that both agents read.
2. [ ] Move `ba-table`, `ba-table-stack`, `ba-table-actions` and `ba-empty` from `admin.css` to `app.css`. Check both layouts at phone width.
3. [ ] Add `x-ui.stat` and `x-ui.empty`. Switch the three tile styles (jobs, plant, data health, system health, backups, water statistics) and the five empty-state styles over to them.
4. [ ] Add `tests/Unit/DesignRulesTest.php` with the bans and ratchets above. Every failure message names the component to use instead.
5. [ ] Follow-up: move the 9 `wire:confirm` text sends to `x-ui.confirm`, and lower the ratchet to 0.
6. [ ] Follow-up: fix the last 4 red boxes, 5 tables, 23 `dark:` classes and the one float, lowering each ratchet as they go.

## As built (16 November 2026)

- **Tokens:** every brand, surface and meaning colour is defined once in `@theme` (`resources/css/app.css`), and `admin.css`'s `--ba-*` variables became aliases of those tokens. Views use `text-accent`, `bg-accent-soft`, `text-ink`, `bg-canvas`, `border-line` and so on instead of `teal-600`/`teal-700`, hex values or `var(--ba-…)`.
  - Card radius: 12px.
  - Hover lift: only clickable cards.
  - Minimum text size: 12px.
  - Unused `ba-*` classes deleted.
- **Point 2 changed:** the table and empty-state CSS was not moved into `app.css`. Those rules are partly scoped under `.ba-admin`, so moving them meant rewriting every admin table's styling for screens that don't need it. Instead:
  - The new `x-ui.stat` and `x-ui.empty` are written in plain Tailwind, so they work in every layout.
  - The design-rules test forbids admin-only `ba-*` classes on the meter agent's screens.
- **Components:** `x-ui.stat` covers number tiles, filter tiles (`:pressed`) and the dashboard's headline tiles (`size="lg"`, `footer` slot). `x-ui.empty` covers empty states.
- **Rules file:** the "Building screens" rules are in `.ai/guidelines/building-screens.md`, which is tracked. Laravel Boost merges files in that folder into the `AGENTS.md` and `CLAUDE.md` it generates. Those two files are git-ignored per developer, so locally each is a short pointer to the guide.
- **Test:** `tests/Unit/DesignRulesTest.php` enforces the bans. It also enforces two ratchets: hand-made red boxes, and tables without `ba-table`.

