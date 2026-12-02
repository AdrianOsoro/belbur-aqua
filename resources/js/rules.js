/*
 * The billing and reading rules as WebAssembly (belbur-rules in belbur-aqua-rust; the built files are kept in
 * resources/wasm/belbur-rules, see its VERSION). Loaded once, while the page has signal, so the reading screen
 * can ask the high-use question with none: the same code, and the same sentence, as the server's tools.
 *
 * window.belburRulesReady resolves to the rules, or to null if they could not be loaded (then readings kept
 * on the phone are checked by the server instead, which holds a high one for the office).
 */
import { loadBelburRules } from '../wasm/belbur-rules/belbur-rules.js';
import wasmUrl from '../wasm/belbur-rules/belbur_rules.wasm?url';

window.belburRulesReady = loadBelburRules(wasmUrl).catch((error) => {
    console.warn('The reading rules could not be loaded:', error);
    return null;
});
