/*
 * Loads receipt_verify.wasm (crates/receipt-verify) and checks receipt codes: JSON in, JSON out, through the
 * module's own memory (see src/wasm.rs). No generated glue: this file is all of it. Nothing is fetched to check a
 * code: once the module is loaded, it works offline.
 *
 *   const checker = await loadReceiptVerify('/build/receipt_verify.wasm');
 *   checker.verify('https://…/verify#1~iplRyzIx~R-00001~1500.00~2026-12-03~10234~CASH~…', ['iplRyzIx…']);
 *   // → { status: 'genuine', genuine: true, facts: { receipt: 'R-00001', amount: '1500.00', … },
 *   //     message: 'Genuine receipt: KES 1,500.00 paid 3 Dec 2026 (cash), receipt R-00001 for customer 10234.' }
 */
export async function loadReceiptVerify(source) {
    const bytes = source instanceof ArrayBuffer || ArrayBuffer.isView(source) ? source : await (await fetch(source)).arrayBuffer();
    const { instance } = await WebAssembly.instantiate(bytes, {});
    return receiptVerify(instance.exports);
}

export function receiptVerify(exports) {
    const encoder = new TextEncoder();
    const decoder = new TextDecoder();
    const call = (name, request) => {
        const input = encoder.encode(JSON.stringify(request));
        const at = exports.alloc(input.length);
        new Uint8Array(exports.memory.buffer, at, input.length).set(input);
        const packed = BigInt.asUintN(64, exports[name](at, input.length));
        const [answerAt, answerLength] = [Number(packed >> 32n), Number(packed & 0xffffffffn)];
        // Read before giving memory back: the module's memory may grow (and move) on the next call.
        const answer = decoder.decode(new Uint8Array(exports.memory.buffer, answerAt, answerLength).slice());
        exports.dealloc(at, input.length);
        exports.dealloc(answerAt, answerLength);
        return JSON.parse(answer);
    };
    return {
        /** (link or code, [public key, …]) → { status: genuine|altered|unknown_key|unreadable, genuine, facts|null, message } or { error } */
        verify: (code, keys) => call('verify_receipt', { code: String(code), keys }),
        /** For tests: the module's memory size, in 64 KiB pages. */
        _memoryPages: () => exports.memory.buffer.byteLength / 65536,
    };
}
