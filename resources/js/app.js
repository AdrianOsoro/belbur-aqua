import './rules';
import './offline-readings';
import './tariff-simulator';
import './bill-calculator';

/**
 * Shrink a meter photo in the browser before it is uploaded over mobile data: at most 1600 px on the
 * long side, JPEG at 80% (a 4–8 MB phone photo becomes about 300 KB and the dial stays readable).
 * Small files, and anything the browser cannot draw, are returned unchanged.
 */
window.belburShrinkPhoto = async function (file, maxSide = 1600, quality = 0.8) {
    if (!file || !file.type.startsWith('image/') || file.size < 600 * 1024 || typeof createImageBitmap !== 'function') {
        return file;
    }
    const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    const scale = Math.min(1, maxSide / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(bitmap.width * scale);
    canvas.height = Math.round(bitmap.height * scale);
    canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();
    const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
    if (!blob || blob.size >= file.size) {
        return file;
    }

    return new File([blob], (file.name.replace(/\.[^.]+$/, '') || 'meter') + '.jpg', { type: 'image/jpeg' });
};

/**
 * When a dialog opens, put keyboard focus inside it: the first field, or the first button (in a
 * confirmation that is "Go back", the safe choice). Focus otherwise stayed on the page behind, so
 * Tab and screen readers started from the wrong place.
 */
const belburControl = 'input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), a[href]';
const belburFocusDialog = (dialog) => {
    // Its heading is its name for a screen reader ("dialog" alone says nothing about what is being asked).
    const heading = dialog.querySelector('[data-flux-heading], h1, h2, h3');
    if (heading && !dialog.hasAttribute('aria-label') && !dialog.hasAttribute('aria-labelledby')) {
        heading.id ||= 'dialog-' + Math.random().toString(36).slice(2, 9);
        dialog.setAttribute('aria-labelledby', heading.id);
    }
    // Flux first focuses a wrapper inside the dialog, and Livewire may redraw it a moment later, dropping
    // focus back onto the page: so try for a short while, until a real field or button has it.
    const attempt = (left) => {
        if (!dialog.open) {
            return;
        }
        const active = document.activeElement;
        // Flux's own focus lands on a wrapper (a div with a tabindex), which is not somewhere to type.
        if (!(dialog.contains(active) && active.matches(belburControl))) {
            const target = dialog.querySelector('[autofocus]')
                ?? dialog.querySelector('input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled])')
                ?? dialog.querySelector('button:not([disabled]), a[href]');
            target?.focus({ preventScroll: true });
        }
        if (left > 0) {
            setTimeout(() => attempt(left - 1), 100);
        }
    };
    requestAnimationFrame(() => attempt(5));
};

new MutationObserver((mutations) => {
    for (const mutation of mutations) {
        if (mutation.target instanceof HTMLDialogElement && mutation.target.open) {
            belburFocusDialog(mutation.target);
        }
    }
}).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['open'] });

/**
 * Livewire disables a form while it is sent and enables it again when the reply arrives. With no signal
 * no reply ever arrives, so the Save button stayed disabled for good and the agent had to reload and type
 * the reading again. A form sent offline (or cut off by the signal dropping) is enabled again shortly
 * after, and when the signal returns, so "press save again" works. Saving twice is refused by the server.
 */
const belburPendingForms = new Map();
const belburRestoreForm = (form) => {
    (belburPendingForms.get(form) ?? []).forEach((el) => {
        el.disabled = false;
        el.readOnly = false;
    });
    belburPendingForms.delete(form);
};
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('wire:submit')) {
        return;
    }
    // Captured before Livewire disables them, so only what was enabled is enabled again.
    belburPendingForms.set(form, [...form.querySelectorAll('button, input, select, textarea')].filter((el) => !el.disabled && !el.readOnly));
    if (!navigator.onLine) {
        setTimeout(() => belburRestoreForm(form), 1500);
    }
}, true);
window.addEventListener('offline', () => belburPendingForms.forEach((_, form) => setTimeout(() => belburRestoreForm(form), 1500)));
window.addEventListener('online', () => belburPendingForms.forEach((_, form) => belburRestoreForm(form)));
document.addEventListener('livewire:init', () => {
    // Any reply that arrived, success or error: Livewire has enabled the form itself. Forgetting it only on
    // success kept a failed save's form here, and going online later enabled controls disabled since.
    window.Livewire?.hook?.('commit', ({ component, respond }) => respond(() => belburPendingForms.forEach((_, form) => {
        if (component.el?.contains(form)) {
            belburPendingForms.delete(form);
        }
    })));
});
// Forms that navigating away removed from the page have nothing left to enable.
document.addEventListener('livewire:navigated', () => belburPendingForms.forEach((_, form) => {
    if (!form.isConnected) {
        belburPendingForms.delete(form);
    }
}));

/*
 * The meter register's cells for a typed reading (x-ui.meter-register live="…"). Mirrors the Blade component:
 * at least five whole digits, padded with dimmed zeros; fraction digits without trailing zeros; both widths
 * stretched to match alignWith, so two registers line up digit for digit. Anything that is not a plain
 * number gives no cells.
 */
window.belburRegister = function (value, alignWith = null, decimals = 0) {
    const split = (reading) => {
        const text = String(reading ?? '').replace(/,/g, '').trim();
        if (!/^\d*\.?\d*$/.test(text) || text === '' || text === '.') return null;
        const [whole = '', fraction = ''] = text.split('.');
        return [whole.replace(/^0+(?=\d)/, '') || '0', fraction.slice(0, 4).replace(/0+$/, '')];
    };
    const mine = split(value);
    if (mine === null) return { cells: [], text: '' };
    const other = split(alignWith);
    const wholeWidth = Math.max(5, mine[0].length, other ? other[0].length : 0);
    const fractionWidth = Math.max(decimals, mine[1].length, other ? other[1].length : 0);
    const padding = wholeWidth - mine[0].length;
    const cells = mine[0].padStart(wholeWidth, '0').split('').map((digit, index) => ({ digit, pad: index < padding }));
    if (fractionWidth > 0) {
        cells.push({ point: true });
        mine[1].padEnd(fractionWidth, '0').split('').forEach((digit) => cells.push({ digit, fraction: true }));
    }
    return { cells, text: mine[0] + (mine[1] ? '.' + mine[1] : '') };
};

/*
 * A table wider than the screen scrolls sideways in its wrapper; keyboard users can only scroll it if the
 * wrapper can take focus (WCAG 2.1.1; axe flagged the statement tab, 16 Nov 2026). Only wrappers that really
 * overflow become a tab stop, named after the table's caption, so narrow tables add no extra stops.
 */
function belburScrollRegions() {
    const wrappers = document.querySelectorAll('.overflow-x-auto, .ba-tablewrap');
    if (wrappers.length === 0) return;
    wrappers.forEach((wrapper) => {
        const ours = wrapper.dataset.scrollRegion === '1';
        // A tab strip or anything with its own role, or with buttons and links inside, is already reachable;
        // a wrapper inside one that is already a region would be a second stop for the same table.
        if (!ours && (wrapper.hasAttribute('role') || wrapper.parentElement?.closest('[data-scroll-region="1"]')
            || wrapper.querySelector('a[href], button, input, select, textarea, [tabindex]'))) {
            return;
        }
        const overflows = wrapper.scrollWidth > wrapper.clientWidth + 1;
        if (overflows && !ours) {
            const caption = wrapper.querySelector('caption')?.textContent?.trim();
            wrapper.setAttribute('tabindex', '0');
            wrapper.setAttribute('role', 'region');
            wrapper.setAttribute('aria-label', (caption || 'Table') + ' (scrolls sideways)');
            wrapper.dataset.scrollRegion = '1';
        } else if (!overflows && ours) {
            ['tabindex', 'role', 'aria-label'].forEach((name) => wrapper.removeAttribute(name));
            delete wrapper.dataset.scrollRegion;
        }
    });
}
let belburScrollTimer;
const belburScheduleScrollRegions = () => { clearTimeout(belburScrollTimer); belburScrollTimer = setTimeout(belburScrollRegions, 150); };
document.addEventListener('DOMContentLoaded', belburScrollRegions);
document.addEventListener('livewire:navigated', belburScheduleScrollRegions);
window.addEventListener('resize', belburScheduleScrollRegions);
// After each Livewire update: its morph puts the server's attributes back, which drops the tabindex added here
// even when no child changes (a MutationObserver on child nodes alone missed that), so check again.
document.addEventListener('livewire:init', () => {
    window.Livewire.hook('morphed', belburScheduleScrollRegions);
});

// The phone menu (a checkbox in the admin shell) closes with Escape, and focus goes back to its button.
document.addEventListener('keydown', (event) => {
    const toggle = document.getElementById('ba-sidebar-toggle');
    if (event.key === 'Escape' && toggle?.checked) {
        toggle.checked = false;
        toggle.focus();
    }
});

// A chart's tooltip opens beside its month; near the edge of a phone it ran off the screen. Once shown, it is
// moved sideways by just as much as it overhangs.
window.keepTipOnScreen = (tip) => requestAnimationFrame(() => {
    tip.style.transform = '';
    const { left, right } = tip.getBoundingClientRect();
    const overhang = Math.max(0, right - (document.documentElement.clientWidth - 8)) || Math.min(0, left - 8);
    if (overhang) tip.style.transform = `translateX(${-overhang}px)`;
});

// The same for a tip that is a popover, drawn above the page so no table or card can cut it off: over the element it
// is in, or under it when there is no room above.
window.openTip = (tip) => requestAnimationFrame(() => {
    if (! tip.isConnected || tip.style.display === 'none') return;
    tip.showPopover?.();
    const at = tip.parentElement.getBoundingClientRect();
    const { width, height } = tip.getBoundingClientRect();
    const left = at.left + at.width / 2 - width / 2;
    tip.style.left = `${Math.max(8, Math.min(left, document.documentElement.clientWidth - width - 8))}px`;
    tip.style.top = `${at.top - height - 4 >= 8 ? at.top - height - 4 : at.bottom + 4}px`;
});

/*
 * A request that failed used to say nothing (no signal) or open the server's bare error page over the screen. Said in
 * words instead; the message stays until closed. Pressing again is safe: saving the same thing twice is refused.
 */
const belburFailures = {
    403: 'You do not have access to this.',
    404: 'That is no longer there. Reload the page.',
    413: 'That file is too big.',
    419: 'This page was open too long. Reload it, then try again.',
    429: 'Too many tries. Wait a minute, then try again.',
    503: 'The app is being updated. Try again in a minute.',
};
document.addEventListener('livewire:init', () => {
    let lastSaid = 0;
    const say = (message) => {
        // A page that refreshes itself would repeat it for every try.
        if (Date.now() - lastSaid > 4000) {
            window.baToast?.(message, 'error');
        }
        lastSaid = Date.now();
    };
    window.Livewire?.interceptRequest?.(({ onError, onFailure }) => {
        onFailure(() => say('No reply from the server. Check the signal, then press again.'));
        onError(({ response, preventDefault }) => {
            if (!window.baToast) {
                return;
            }
            preventDefault();
            say(belburFailures[response.status] ?? 'That did not work. Try again. If it happens again, check whether it was saved.');
        });
    });

    // After a refused form, straight to the first field to put right (on a phone it can be off the screen).
    let form = null;
    document.addEventListener('submit', (event) => { form = event.target; }, true);
    window.Livewire?.hook?.('commit', ({ succeed }) => succeed(() => {
        if (!form) {
            return;
        }
        const sent = form;
        form = null;
        setTimeout(() => {
            const wrong = sent.isConnected && [...sent.querySelectorAll('input, select, textarea')].find((el) => el.getClientRects().length > 0
                && (el.matches('[aria-invalid="true"], [data-invalid]') || el.closest('[data-flux-field]')?.querySelector(':scope > [data-flux-error]:not(.hidden)')));
            if (wrong && !document.querySelector('dialog[open]:not(:has([aria-invalid="true"]))')) {
                wrong.focus();
            }
        }, 60);
    }));
});
