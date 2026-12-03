/*
 * The public receipt check (/verify, resources/views/receipts/verify.blade.php). A receipt's QR code opens this
 * page with the receipt's facts and signature after the "#"; the checker (receipt-verify, WebAssembly) says
 * whether Belbur Aqua signed exactly those facts. Everything happens here, in the browser: the part after "#" is
 * never sent to the server, and once the page and the checker have loaded no connection is needed.
 *
 * Every word from the code is put on the page as text (textContent), never as HTML: the code is whatever was
 * in the link.
 */

const HEADINGS = {
    genuine: 'Genuine receipt',
    altered: 'NOT genuine',
    unknown_key: 'Cannot confirm',
    unreadable: 'Not a receipt code',
};

/**
 * @param {HTMLElement} root  #receipt-check, with data-keys (the public keys this site accepts, JSON)
 * @param {Promise<{verify: Function}|null>} checkerReady  the loaded checker, or null if it could not load
 */
export function startReceiptCheck(root, checkerReady) {
    const keys = JSON.parse(root.dataset.keys || '[]');
    const verdict = root.querySelector('[data-verdict]');
    const form = root.querySelector('[data-form]');

    const show = (kind, heading, message, facts) => {
        verdict.className = `card verdict ${kind}`;
        verdict.replaceChildren();
        const h = document.createElement('h2');
        h.textContent = heading;
        const p = document.createElement('p');
        p.textContent = message;
        verdict.append(h, p);
        if (facts) {
            const list = document.createElement('dl');
            const rows = [
                ['Receipt', facts.receipt], ['Amount', facts.amount_display], ['Date paid', facts.paid_on_display],
                ['Customer number', facts.customer], ['Paid by', facts.method_display], ['Signed with key', facts.key_id],
            ];
            for (const [label, value] of rows) {
                const dt = document.createElement('dt');
                dt.textContent = kind === 'genuine' ? label : `${label} (as the code says)`;
                const dd = document.createElement('dd');
                dd.textContent = value;
                list.append(dt, dd);
            }
            verdict.append(list);
        }
        verdict.hidden = false;
        verdict.dataset.status = kind;
    };

    const check = async (code) => {
        if (!code.trim()) {
            verdict.hidden = true;
            return null;
        }
        const checker = await checkerReady;
        if (!checker) {
            show('broken', 'The checker could not load', 'Reload this page with a connection and try again, or ask the office to confirm the receipt.');
            return null;
        }
        const outcome = checker.verify(code, keys);
        if (outcome.error) {
            show('broken', 'This page cannot check receipts', 'Its receipt key is not set up correctly. Ask the office to confirm the receipt.');
            return outcome;
        }
        show(outcome.status, HEADINGS[outcome.status] ?? outcome.status, outcome.message, outcome.facts);
        return outcome;
    };

    // The link's own "#…" (a scanned QR code), and again if it changes without a reload.
    const fromLink = () => check(location.hash.slice(1));
    window.addEventListener('hashchange', fromLink);
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        check(form.elements.code.value);
    });

    root.receiptCheck = { check, ready: fromLink() };
    return root.receiptCheck;
}
