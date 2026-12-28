/*
 * Meter readings with no signal (OfflineReadingService on the server).
 *
 * While there is signal, the reading screen keeps a copy of the round on the phone: every meter still to read,
 * with its previous reading and usual use. With no signal the agent goes on from that copy: picks the meter,
 * types the reading, takes the photo, and the reading is kept on the phone with the time it was taken. When the
 * signal is back the readings are sent, oldest first; the server saves each one for the day it was taken, or
 * holds it for the office and says why. Each reading carries an id made here, so sending it twice (a lost
 * answer, two tabs) never saves it twice.
 *
 * Kept in IndexedDB, per user: the round (replaced on each refresh) and the queue (a reading leaves it only
 * once the server has answered; saved ones are forgotten after a day, held ones stay listed until then too).
 */

const DB_NAME = 'belbur-offline';
const ROUND_MAX_AGE_MS = 20 * 60 * 1000;
const KEEP_ANSWERED_MS = 24 * 60 * 60 * 1000;
let dbPromise = null;
function db() {
    dbPromise ??= new Promise((resolve, reject) => {
        const open = indexedDB.open(DB_NAME, 1);
        open.onupgradeneeded = () => {
            const store = open.result;
            store.createObjectStore('rounds', { keyPath: 'user' });
            store.createObjectStore('queue', { keyPath: 'uuid' }).createIndex('user', 'user');
        };
        open.onsuccess = () => resolve(open.result);
        open.onerror = () => reject(open.error);
    });
    return dbPromise;
}
async function request(storeName, mode, work) {
    const store = (await db()).transaction(storeName, mode).objectStore(storeName);
    return new Promise((resolve, reject) => {
        const req = work(store);
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
    });
}
const idb = {
    get: (store, key) => request(store, 'readonly', (s) => s.get(key)),
    put: (store, value) => request(store, 'readwrite', (s) => s.put(value)),
    delete: (store, key) => request(store, 'readwrite', (s) => s.delete(key)),
    byUser: (store, user) => request(store, 'readonly', (s) => s.index('user').getAll(user)),
};

function uuid() {
    if (crypto.randomUUID) return crypto.randomUUID();
    const b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

/** Now on the phone's clock, as 2026-11-24T16:45:00+03:00 (what the server expects). */
export function localIsoNow(date = new Date()) {
    const pad = (n) => String(Math.abs(n)).padStart(2, '0');
    const offset = -date.getTimezoneOffset();
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`
        + `${offset >= 0 ? '+' : '-'}${pad(Math.trunc(offset / 60))}:${pad(offset % 60)}`;
}

/**
 * What stops a reading being kept, or why it needs "I have checked the reading" first, for one meter of the
 * kept round. Asked of the shared rules (resources/js/rules.js, WebAssembly): the server's own rule and words.
 * Without them, { unchecked: true }: the reading is kept and the server holds it for the office if it is high.
 */
export async function checkReading(meter, value) {
    const rules = await (window.belburRulesReady ?? Promise.resolve(null));
    if (!rules) {
        return { unchecked: true };
    }
    return rules.checkReading({
        reading: String(value ?? ''),
        previous_reading: String(meter.previous_reading),
        usual_use: meter.usual_use ?? null,
        months: Math.max(1, Number(meter.months) || 1),
    });
}

/** The Alpine component behind the reading screen's "No signal" panel. */
window.belburOfflineReadings = (config) => ({
    user: config.user,
    active: false,
    online: navigator.onLine,
    round: null,
    roundProblem: null,
    queue: [],
    sending: false,
    signInNeeded: false,
    search: '',
    meter: null,
    reading: '',
    notes: '',
    photo: null,
    photoBusy: false,
    checked: false,
    problem: null,
    highUse: null,
    highUseFor: null,
    // "Did you mean 1245?" (belbur-rules' likely_swap): asked once, before keeping; the agent's answer stands.
    likelySwap: null,
    swapAnswered: null,
    swapPrompt: null,
    savedNote: null,
    showQueue: false,

    async init() {
        if (!('indexedDB' in window)) {
            this.roundProblem = 'This browser cannot keep readings without signal.';
            return;
        }
        await this.load();
        // Phase 2: keep the reading screen itself, so the app opens with no signal too (public/sw.js).
        navigator.serviceWorker?.register('/sw.js', { scope: '/' }).catch(() => {});
        // Opened with no signal (the kept copy of this page): straight to reading on the phone.
        if (!navigator.onLine && this.round) this.start();
        window.addEventListener('online', () => { this.online = true; this.refreshRound(); this.sync(); });
        window.addEventListener('offline', () => { this.online = false; this.start(); });
        document.addEventListener('visibilitychange', () => { if (!document.hidden) this.sync(); });
        setInterval(() => this.sync(), 60 * 1000);
        this.refreshRound();
        this.sync();
    },

    async load() {
        this.round = (await idb.get('rounds', this.user)) ?? null;
        const now = Date.now();
        const queue = (await idb.byUser('queue', this.user)).sort((a, b) => a.created - b.created);
        // Answered over a day ago: nothing left to do or say about it.
        for (const item of queue.filter((i) => i.answered && now - i.answered > KEEP_ANSWERED_MS)) {
            await idb.delete('queue', item.uuid);
        }
        this.queue = queue.filter((i) => !(i.answered && now - i.answered > KEEP_ANSWERED_MS));
    },

    async refreshRound(force = false) {
        if (!navigator.onLine || (!force && this.round && Date.now() - this.round.saved_at < ROUND_MAX_AGE_MS)) return;
        try {
            const response = await fetch(config.roundUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) {
                if (response.status === 401 || response.status === 419) this.signInNeeded = true;
                return;
            }
            const data = await response.json();
            this.round = { ...data, user: this.user, saved_at: Date.now() };
            await idb.put('rounds', JSON.parse(JSON.stringify(this.round)));
            this.roundProblem = null;
        } catch {
            // No signal after all: the copy already kept stays.
        }
    },

    get waiting() { return this.queue.filter((i) => i.status === 'waiting'); },
    get held() { return this.queue.filter((i) => i.status === 'held' || i.status === 'refused'); },
    get savedToday() { return this.queue.filter((i) => i.status === 'saved'); },

    /** Meters of the kept round not yet read on this phone, in walking order, matching the search. */
    get stillToRead() {
        const done = new Set(this.queue.filter((i) => i.status !== 'refused').map((i) => i.connection_id));
        const term = this.search.trim().toLowerCase();
        return (this.round?.meters ?? []).filter((m) => !done.has(m.connection_id)).filter((m) => term === ''
            || [m.customer_name, m.customer_number, m.connection_number, m.meter_number, m.address].some((v) => String(v ?? '').toLowerCase().includes(term)));
    },

    roundSavedAt() {
        return this.round ? new Date(this.round.saved_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '';
    },

    /** Switch to recording on the phone, carrying over the meter open on the screen and what was typed. */
    start() {
        if (this.active) return;
        this.active = true;
        document.documentElement.classList.add('ba-offline-active');
        const form = document.querySelector('[data-offline-connection]');
        const open = form && (this.round?.meters ?? []).find((m) => String(m.connection_id) === form.dataset.offlineConnection);
        if (open) {
            this.choose(open);
            const typed = form.querySelector('[data-reading-input] input, input[data-reading-input]');
            if (typed?.value) this.reading = typed.value;
        }
    },

    stop() {
        this.active = false;
        this.meter = null;
        document.documentElement.classList.remove('ba-offline-active');
    },

    choose(meter) {
        this.meter = meter;
        this.reading = '';
        this.notes = '';
        this.photo = null;
        this.checked = false;
        this.problem = null;
        this.highUse = null;
        this.highUseFor = null;
        this.likelySwap = null;
        this.swapAnswered = null;
        this.swapPrompt = null;
        // (Twice: the box sits inside a part that is only drawn on the next turn.)
        this.$nextTick(() => this.$nextTick(() => this.$root.querySelector('[data-offline-reading]')?.focus()));
    },

    async takePhoto(event) {
        const file = event.target.files?.[0];
        if (!file) return;
        this.photoBusy = true;
        try {
            this.photo = await window.belburShrinkPhoto(file);
        } finally {
            this.photoBusy = false;
        }
    },

    async keep() {
        if (!this.meter || this.photoBusy) return;
        const check = await checkReading(this.meter, this.reading);
        this.problem = check.error ?? null;
        this.highUse = check.high_use ?? null;
        // Two digits swapped? Asked once for this figure: the agent checks the dial, then uses the suggestion or
        // keeps their own (it is their reading). What they chose is sent with the reading.
        const typed = this.reading.trim();
        if (check.likely_swap && this.swapAnswered !== typed) {
            this.likelySwap = check.likely_swap;
            this.swapPrompt = { typed, suggested: check.likely_swap.reading };
            return;
        }
        this.likelySwap = null;
        // The tick is for the number it was asked about, not for one typed since.
        if (this.highUse && this.highUseFor !== typed) {
            this.highUseFor = typed;
            this.checked = false;
        }
        if (this.problem || (this.highUse && !this.checked)) return;

        const item = {
            uuid: uuid(),
            user: this.user,
            connection_id: this.meter.connection_id,
            installation_id: this.meter.installation_id,
            reading: this.reading.trim(),
            read_at: localIsoNow(),
            notes: this.notes.trim(),
            confirmed_high_use: Boolean(this.highUse && this.checked),
            swap_typed: this.swapPrompt?.typed ?? null,
            swap_suggested: this.swapPrompt?.suggested ?? null,
            photo: this.photo,
            customer_name: this.meter.customer_name,
            connection_number: this.meter.connection_number,
            status: 'waiting',
            message: null,
            created: Date.now(),
            answered: null,
        };
        try {
            await idb.put('queue', item);
        } catch {
            this.problem = 'This phone could not keep the reading. Write it down.';
            return;
        }
        this.queue.push(item);
        this.search = ''; // or the list shows none left, as only the customer searched for was on it
        this.savedNote = `Kept ${item.reading} m³ for ${item.customer_name} on this phone. It is sent when there is signal.`
            + (check.unchecked ? ' The phone could not check it, so the office checks it if it looks high.' : '');
        window.baToast?.(this.savedNote, 'success');
        // Straight on to the next meter, as on the screen with signal.
        const next = this.stillToRead.find((m) => !m.reread); // (one to read again needs signal)
        next ? this.choose(next) : (this.meter = null);
        this.sync();
    },

    /** "Did you mean 1245?": the agent checked the dial and the suggestion is right. */
    useSwap() {
        this.reading = this.likelySwap.reading;
        this.swapAnswered = this.reading;
        this.likelySwap = null;
        this.problem = null;
        this.keep();
    },

    /** The dial says what they typed: keep it. */
    keepTyped() {
        this.swapAnswered = this.reading.trim();
        this.likelySwap = null;
        this.keep();
    },

    /** Send what is waiting, oldest first. Stops at the first sign of no signal; tried again later. */
    async sync() {
        if (this.sending || !navigator.onLine || this.waiting.length === 0) return;
        this.sending = true;
        try {
            for (const item of [...this.waiting]) {
                const body = new FormData();
                for (const field of ['uuid', 'connection_id', 'installation_id', 'reading', 'read_at', 'notes']) body.append(field, item[field] ?? '');
                body.append('confirmed_high_use', item.confirmed_high_use ? '1' : '0');
                if (item.swap_suggested) {
                    body.append('swap_typed', item.swap_typed);
                    body.append('swap_suggested', item.swap_suggested);
                }
                if (item.photo) body.append('photo', item.photo, 'meter.jpg');
                let response;
                try {
                    response = await fetch(config.storeUrl, {
                        method: 'POST', body, credentials: 'same-origin',
                        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': config.csrf },
                    });
                } catch {
                    break; // the signal went again
                }
                if (response.status === 401 || response.status === 419) {
                    this.signInNeeded = true;
                    break;
                }
                if (response.status === 422) {
                    const data = await response.json().catch(() => ({}));
                    item.status = 'refused';
                    item.message = Object.values(data.errors ?? {}).flat().join(' ') || data.message || 'The server refused this reading.';
                } else if (response.ok) {
                    const data = await response.json();
                    item.status = data.status === 'SAVED' ? 'saved' : 'held';
                    item.message = data.message;
                } else {
                    break; // busy or failing: try again later
                }
                item.answered = Date.now();
                item.photo = null; // on the server now: no need to keep it on the phone
                await idb.put('queue', { ...item });
                this.queue = [...this.queue];
            }
        } finally {
            this.sending = false;
        }
        if (this.waiting.length === 0 && this.savedToday.length > 0) {
            // Saved meters drop off the server's list too: show the round as it now stands.
            this.refreshRound(true);
            if (!this.active) window.Livewire?.all?.().forEach((component) => component.$wire?.$refresh?.());
        }
    },
});

/*
 * Signing out: the kept copy of the reading screen (with this agent's round) and the kept round are forgotten, so
 * the next person on a shared phone does not see them. Readings not yet sent are kept: they are sent, as the agent
 * who took them, once that agent signs in again.
 */
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !/\/logout$/.test(new URL(form.action, location.href).pathname)) return;
    navigator.serviceWorker?.controller?.postMessage({ type: 'forget' });
    try {
        request('rounds', 'readwrite', (store) => store.clear()).catch(() => {});
    } catch {
        // No IndexedDB here: nothing was kept.
    }
}, true);
