# Building screens

Screens are Livewire single-file components (`resources/views/components/**/⚡name.blade.php`) using Flux and
Tailwind. Use one pattern for each job. `tests/Unit/DesignRulesTest.php` fails the build on the patterns that
kept coming back. See ADR-0001.

| Job | Use | Not |
|-----|-----|-----|
| Message about the page: error, warning, result, info | `<x-ui.notice variant="error\|warning\|success\|info">`, with buttons in `<x-slot:actions>` | a hand-made `bg-red-50` box; `Flux::toast` (it renders nowhere) |
| Error on one field | Nothing: a labelled `flux:input`/`select`/`textarea` prints its own. Otherwise `<flux:error name="…" />` directly under the field. | red `flux:text`; the same error printed twice |
| Short confirmation after an action | `$this->dispatch('toast', message: …, type: 'success')` | `Flux::toast` |
| Anything that moves money, deletes, or texts customers | `<x-ui.confirm>`: validate, then `Flux::modal(name)->show()`, with the row in a `#[Locked]` property. The dialog says who, what and how much. | `wire:confirm`, `confirm()` |
| An amount | `<x-ui.money :amount="…" />` (add `balance` for owed or credit, `whole` for whole shillings in headlines and sentences) | `number_format((float) …)`, a hand-written `'KES '.` |
| A status | `<x-ui.status-badge :status="…" />`; add new codes to its map | your own coloured pill |
| A number tile, or a filter tile | `<x-ui.stat label="…" hint="…" tone="danger" :pressed="…" wire:click="…">42</x-ui.stat>` | a hand-made `rounded-xl border p-4` box |
| Filter a list by a few choices | `<x-ui.segments>` with `<x-ui.segment :on="…" :count="…" wire:click="…">` | your own pills (`flux:radio.group variant="segmented"` is for a question in a form) |
| The name a row is about, linked | `class="ba-name"` (dark, semibold, thumb-sized on phones). Other links in a row are `text-accent hover:underline` | an underlined or teal name |
| A plain `<input>` or `<select>` worked by Alpine (admin) | `class="ba-field"` with a width | your own border and padding |
| Nothing to show | `<x-ui.empty title="…">One line on what to do.</x-ui.empty>` | a bare line of grey text |
| Page title and its buttons | `<x-ui.page-header>` with the buttons in `<x-slot:actions>` | a flex row wrapped around the header |
| A list of rows (admin screens) | `<table class="ba-table ba-table-stack">` with `data-label` on every `<td>`, and row buttons inside `<td class="ba-table-actions">` | a plain table that scrolls sideways on a phone |
| Dates, water | `j M Y` (4 Oct 2026); `Decimal::quantity()` for m³ | `d M Y`; four decimal places |
| A meter reading people check against a dial | `<x-ui.meter-register :value="…" />`: navy rollers for whole m³, red for the fraction, like the meter's window. Give two readings that are compared `:align-with` each other, at the same size, so they line up digit for digit; `live="…"` follows a typed value. | plain digits beside a dial reading; registers of different sizes side by side |

Colours, size and layout:

- **Surfaces have one job each:** `bg-canvas` is the page, `bg-white` a panel or card, `bg-surface-subtle` an inset area inside a panel or a hover, `bg-surface-muted` a progress track or divider. No other greys as backgrounds (`bg-zinc-50`, `bg-zinc-100`…); the design rules test refuses them.
- **Spacing:** a page's sections are 32px apart (`space-y-8` on the page root); inside a section, 12–16px (`space-y-3`/`space-y-4`). The gap between sections is always larger than the gaps inside one, so a summary, a warning and its breakdown read as separate things.
- **Type scale:** the same on every page: page title 28px (`size="xl" level="1"`), section heading 18px (`size="lg"`), the heading of a small card in a grid 16px (the overview), all other text 14px, secondary details 12px (`text-xs`). A figure in a tile is 20px (`text-xl`), a headline figure 24px (`text-2xl`); nothing is larger. The name and the figure that matters in a row are semibold, and 16px on phones.
- **Colours are tokens:** `text-accent`, `bg-accent-soft`, `ring-accent`, `text-ink`, `bg-canvas`, `border-line` and so on, defined once in `resources/css/app.css` (`@theme`). Never write a raw `teal-600`/`teal-700` or a hex value in a view. Red, amber and green are for meaning only: red means act now. (The meter register's red fraction rollers are the meter's own colour, not an alert.)
- **Light only:** the app is forced light (`partials/force-light`), so don't write `dark:` classes.
- **Contrast:** `text-zinc-500` is the faintest colour for text people must read; `zinc-400` is for icons and decoration. Text is never smaller than 12px (`text-xs`).
- **Touch targets:** at least 44px on phones. Use `ba-tap-button`, or `ba-tap`/`ba-touch-link` (admin), or `size="sm"` instead of `xs` buttons.
- **Radius:** cards and panels are `rounded-xl`; controls and notices are `rounded-lg`.
- **Meter agent screens:** `meter-readings/*` and `layouts/app/sidebar` do not load `admin.css`. Use plain Tailwind and the `x-ui` components there, never `ba-*` classes (except `ba-tap-button`, which is in `app.css`).
- **Copy:** sentence case, plain words, and say what will happen ("Restore and text 12 customers").
- **No template tells:** no all-caps or letter-spaced labels; no fade-in on cards or rows (motion only answers an action, such as opening, saving or confirming); no hover lift on cards that do nothing.

## Checks before pushing

`vendor/bin/pint --test`, `vendor/bin/phpstan analyse`, the Livewire PHPStan step from `.github/workflows/tests.yml`,
and `php artisan test`. The test database is one shared Postgres: run one suite at a time.
