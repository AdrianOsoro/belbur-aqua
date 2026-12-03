/*
 * Entry for the public receipt check (/verify): loads the checker (receipt-verify from belbur-aqua-rust as
 * WebAssembly; the built files are kept in resources/wasm/receipt-verify, see its VERSION) and starts the page.
 */
import { loadReceiptVerify } from '../wasm/receipt-verify/receipt-verify.js';
import wasmUrl from '../wasm/receipt-verify/receipt_verify.wasm?url';
import { startReceiptCheck } from './receipt-verify-page.js';

const checkerReady = loadReceiptVerify(wasmUrl).catch((error) => {
    console.warn('The receipt checker could not be loaded:', error);
    return null;
});

const start = () => {
    const root = document.getElementById('receipt-check');
    if (root) startReceiptCheck(root, checkerReady);
};
document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();
