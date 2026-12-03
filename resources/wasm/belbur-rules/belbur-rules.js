/*
 * Loads belbur_rules.wasm (crates/belbur-rules) and calls its rules: JSON in, JSON out, through the module's
 * own memory (see src/wasm.rs). No generated glue: this file is all of it.
 *
 *   const rules = await loadBelburRules('/build/belbur_rules.wasm');
 *   rules.checkReading({ reading: '80', previous_reading: '20.0000', usual_use: '10.0000', months: 1 });
 *   // → { high_use: 'That is 60.00 m³ since the previous reading (20.00), …' }
 */
export async function loadBelburRules(source) {
    const bytes = source instanceof ArrayBuffer || ArrayBuffer.isView(source) ? source : await (await fetch(source)).arrayBuffer();
    const { instance } = await WebAssembly.instantiate(bytes, {});
    return belburRules(instance.exports);
}

export function belburRules(exports) {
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
        /** { reading, previous_reading, usual_use|null, months } → { error? , high_use? } */
        checkReading: (request) => call('check_reading', request),
        /** { bills: [{ period, previous, current, months, charged }], brackets: [{ min, max|null, rate }], standing_fee } → totals, counts, by month, biggest changes */
        simulateTariff: (request) => call('simulate_tariff', request),
        /** { brackets, standing_fee, band_mode?, minimum_charge?, levies?, early_discount_percent?, water | previous + current, months? } → every line of the bill */
        quoteBill: (request) => call('quote_bill', request),
        /** For tests: the module's memory size, in 64 KiB pages. */
        _memoryPages: () => exports.memory.buffer.byteLength / 65536,
    };
}
