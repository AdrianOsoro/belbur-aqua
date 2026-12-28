<?php

/*
 * Design rules for the Blade views (ADR-0001, .ai/guidelines/building-screens.md). Each rule is a pattern that kept
 * coming back before this test existed: screens are mostly written by agents that copy the nearest code, so a
 * written rule alone did not hold. A failure means a change crossed a line; use the component named in the
 * message rather than relaxing the rule. Printed documents (views/documents) have their own print CSS and are
 * left out.
 */

// Ratchet baselines (see the end of the file): lower them when a use goes away, never raise them.
const DESIGN_RULE_RED_BOXES = 0;
// The two allowed plain tables: source readings' wide-screen table (a meter agent screen, which has no admin.css;
// phones get a list instead) and chart/table, the compact "show as a table" twin of every chart.
const DESIGN_RULE_PLAIN_TABLES = 2;
// Hand-written "KES " amounts: only where a component cannot go (a <select> option, a confirm button label, a toast
// string) or a sentence a test pins word for word.
const DESIGN_RULE_HANDWRITTEN_KES = 7;

/** @return array<string, string> relative path => contents, for every Blade view except printed documents */
function designRuleViews(): array
{
    static $views = null;
    if ($views !== null) {
        return $views;
    }
    $root = dirname(__DIR__, 2).'/resources/views/';
    $views = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = substr($file->getPathname(), strlen($root));
        if (str_ends_with($path, '.blade.php') && ! str_starts_with($path, 'documents/')) {
            $views[$path] = (string) file_get_contents($file->getPathname());
        }
    }
    ksort($views);

    return $views;
}

/** @return list<string> "path:line  text" for every line matching $pattern, in views $where allows */
function designRuleHits(string $pattern, ?callable $where = null): array
{
    $hits = [];
    foreach (designRuleViews() as $path => $contents) {
        if ($where !== null && ! $where($path)) {
            continue;
        }
        foreach (explode("\n", $contents) as $index => $line) {
            if (preg_match($pattern, $line) === 1) {
                $hits[] = $path.':'.($index + 1).'  '.trim(mb_substr($line, 0, 140));
            }
        }
    }

    return $hits;
}

function designRuleMessage(string $rule, array $hits): string
{
    return $rule."\n  ".implode("\n  ", $hits);
}

it('confirms money, deletes and customer texts in x-ui.confirm, never the browser pop-up', function () {
    $hits = designRuleHits('/wire:confirm|\b(?:onclick|x-on:click|@click)="[^"]*\bconfirm\(/');
    expect($hits)->toBe([], designRuleMessage('Use <x-ui.confirm>: validate, then Flux::modal(name)->show().', $hits));
});

it('shows results with the app toast, not Flux::toast, which no layout renders', function () {
    $hits = designRuleHits('/Flux::toast\(/');
    expect($hits)->toBe([], designRuleMessage("Use \$this->dispatch('toast', message: …, type: …).", $hits));
});

it('writes no dark-mode classes, since the app is forced light', function () {
    $hits = designRuleHits('/(?<![\w-])dark:[a-z\[]/');
    expect($hits)->toBe([], designRuleMessage('Remove the dark: classes (partials/force-light).', $hits));
});

it('formats money with x-ui.money or Decimal, never through floats', function () {
    $hits = designRuleHits('/number_format\(\s*\(float\)/');
    expect($hits)->toBe([], designRuleMessage('Use <x-ui.money> or App\Support\Decimal.', $hits));
});

it('uses the colour tokens, not raw teal or hex colours in classes', function () {
    $hits = designRuleHits('/(?<![\w-])(?:[a-z-]+:)*(?:text|bg|border|ring|outline|fill|stroke)-(?:teal-\d+|\[#)/');
    expect($hits)->toBe([], designRuleMessage('Use the @theme tokens: text-accent, bg-accent-soft, text-ink, border-line …', $hits));
});

it('gives every background a job: page, panel, inset or track, not a stray grey', function () {
    $hits = designRuleHits('/(?<![\w-])(?:[a-z-]+:)*bg-(?:zinc|gray|slate|neutral)-(?:50|100|200)(?![\w-])/');
    expect($hits)->toBe([], designRuleMessage('Use bg-canvas (page), bg-white (panel), bg-surface-subtle (inset, hover) or bg-surface-muted (tracks, dividers).', $hits));
});

it('keeps text at 12px or larger', function () {
    $hits = designRuleHits('/text-\[(?:[0-9]|1[01])px\]/');
    expect($hits)->toBe([], designRuleMessage('Use text-xs (12px) at the smallest.', $hits));
});

it('keeps text to the shared sizes, none larger than a headline figure', function () {
    $hits = designRuleHits('/(?<![\w-])(?:[@a-z0-9\[\]-]+:)*text-(?:[3-9]xl|\[[0-9.]+(?:px|rem|em)\])/');
    expect($hits)->toBe([], designRuleMessage('Use text-sm for text, text-xs for details, size="lg" for a section heading, text-xl or text-2xl for a figure.', $hits));
    expect(file_get_contents(dirname(__DIR__, 2).'/resources/css/admin.css'))->toMatch('/\.ba-main \{[^}]*font-size: 14px;/');
});

it('labels in sentence case, not tracked-out capitals', function () {
    $hits = designRuleHits('/class="[^"]*\\b(?:uppercase|tracking-(?:wide|wider|widest))\\b/');
    expect($hits)->toBe([], designRuleMessage('Write the label in sentence case; use font-semibold or size for emphasis.', $hits));
});

it('gives cards and rows no entrance animation (motion answers an action)', function () {
    $hits = designRuleHits('/class="[^"]*\\banimate-(?:bounce|ping)\\b/');
    expect($hits)->toBe([], designRuleMessage('Drop the decorative animation; spin and pulse are kept for loading states.', $hits));
});

it('filters lists with x-ui.segments, one style on every page', function () {
    $hits = designRuleHits('/aria-pressed=.*bg-accent text-white/',
        fn (string $path): bool => $path !== 'components/ui/segment.blade.php');
    expect($hits)->toBe([], designRuleMessage('Use <x-ui.segments> with <x-ui.segment :on="…" :count="…">.', $hits));
});

it('builds empty states with x-ui.empty', function () {
    $hits = designRuleHits('/class="[^"]*\bba-empty\b/');
    expect($hits)->toBe([], designRuleMessage('Use <x-ui.empty title="…">hint</x-ui.empty>.', $hits));
});

it('keeps admin.css classes off the meter agent screens, which do not load it', function () {
    $agent = fn (string $path): bool => str_starts_with($path, 'components/meter-readings/')
        || in_array($path, ['partials/agent-sidebar.blade.php', 'layouts/app/sidebar.blade.php'], true);
    $hits = designRuleHits('/class="[^"]*\bba-(?!tap-button\b)[a-z-]+/', $agent);
    expect($hits)->toBe([], designRuleMessage('Use plain Tailwind or the x-ui components here (ba-tap-button is fine: it is in app.css).', $hits));
});

/*
 * Ratchets: patterns with a few known, justified uses. The count may go down (then lower the number here);
 * it may not go up. Each allowed use is listed so a new one shows up by name.
 */

it('builds messages with x-ui.notice, not hand-made red boxes', function () {
    $hits = designRuleHits('/class="[^"]*\bborder-red-\d+[^"]*\bbg-red-50\b|class="[^"]*\bbg-red-50\b[^"]*\bborder-red-\d+/',
        fn (string $path): bool => ! str_starts_with($path, 'components/ui/'));
    expect(count($hits))->toBeLessThanOrEqual(DESIGN_RULE_RED_BOXES, designRuleMessage('Use <x-ui.notice variant="error">; '.count($hits).' found, '.DESIGN_RULE_RED_BOXES.' allowed.', $hits));
});

it('shows amounts with x-ui.money, not hand-written "KES " text', function () {
    $hits = designRuleHits('/KES \\{\\{|\'KES \'\\./', fn (string $path): bool => ! str_starts_with($path, 'components/ui/'));
    expect(count($hits))->toBeLessThanOrEqual(DESIGN_RULE_HANDWRITTEN_KES, designRuleMessage('Use <x-ui.money :amount="…" /> (add whole for whole shillings); '.count($hits).' found, '.DESIGN_RULE_HANDWRITTEN_KES.' allowed.', $hits));
});

it('lists rows in stacked ba-tables, so phones get cards instead of a sideways scroll', function () {
    $hits = array_values(array_filter(designRuleHits('/<table\b/'), fn (string $hit): bool => ! str_contains($hit, 'ba-table')));
    expect(count($hits))->toBeLessThanOrEqual(DESIGN_RULE_PLAIN_TABLES, designRuleMessage('Use <table class="ba-table ba-table-stack"> with data-label; '.count($hits).' found, '.DESIGN_RULE_PLAIN_TABLES.' allowed.', $hits));
});
