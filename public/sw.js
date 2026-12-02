/*
 * Belbur Aqua's service worker: lets a meter agent's phone open the reading screen with no signal.
 * (Phase 1, resources/js/offline-readings.js, keeps the round and the readings on the phone; this keeps the
 * page itself, so a phone that reloads or reopens the app in a dead zone still gets there.)
 *
 * Deliberately narrow:
 * - The reading screen (/readings, and / and /dashboard, which send agents there): from the network when there is
 *   signal, a copy kept each time; with none, the kept copy. Nothing else is kept as a page: no admin pages, no
 *   money, no other screens.
 * - Scripts, styles, fonts, images and the rules' WebAssembly (/build/, /livewire…/, /flux/, /images/): kept once
 *   fetched. /build/ names change whenever their contents do; the others are fetched again in the background.
 * - Never: anything but GET, other sites, data requests (/readings/offline/round is kept by the page itself).
 * - Signing out clears the kept page (the page sends "forget").
 */

const VERSION = 'v1';
const PAGES = `belbur-pages-${VERSION}`;
const ASSETS = `belbur-assets-${VERSION}`;
const OFFLINE_PAGE = '/offline.html';
const READING_SCREEN = '/readings';

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(PAGES).then((cache) => cache.add(OFFLINE_PAGE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((names) => Promise.all(names.filter((n) => n.startsWith('belbur-') && n !== PAGES && n !== ASSETS).map((n) => caches.delete(n))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('message', (event) => {
    if (event.data?.type === 'forget') {
        event.waitUntil(caches.open(PAGES).then((cache) => cache.delete(READING_SCREEN)));
    }
});

self.addEventListener('fetch', (event) => {
    const response = respond(event.request);
    if (response) {
        event.respondWith(response);
    }
});

/** Pages the reading screen is reached by: an agent's / and /dashboard lead there. */
function isReadingScreen(url) {
    return url.pathname === READING_SCREEN || url.pathname === '/' || url.pathname === '/dashboard';
}

function isAsset(url) {
    return /^\/(build|livewire[^/]*|flux|images)\//.test(url.pathname) || ['/favicon.ico', '/apple-touch-icon.png', OFFLINE_PAGE].includes(url.pathname);
}

/** How a request is answered, or null to leave it to the browser (the network, as without a service worker). */
function respond(request) {
    if (request.method !== 'GET') return null;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return null;
    if (request.mode === 'navigate' && isReadingScreen(url)) return readingScreen(request, url);
    if (request.mode === 'navigate') return null;
    if (isAsset(url)) return asset(request, url);
    return null;
}

/** From the network, keeping a copy of the reading screen; with no signal, the copy (or the offline page). */
async function readingScreen(request, url) {
    try {
        const response = await fetch(request);
        // Only the agent's reading screen itself, and only a real page: not a redirect to sign in, not an error.
        if (response.ok && !response.redirected && new URL(response.url || url.href).pathname === READING_SCREEN) {
            const cache = await caches.open(PAGES);
            await cache.put(READING_SCREEN, response.clone());
        }
        return response;
    } catch {
        const cache = await caches.open(PAGES);
        return (await cache.match(READING_SCREEN)) ?? (await cache.match(OFFLINE_PAGE)) ?? Response.error();
    }
}

/** Kept once fetched. /build/ files never change under one name; the rest are refreshed in the background. */
async function asset(request, url) {
    const cache = await caches.open(ASSETS);
    const kept = await cache.match(request);
    if (kept && url.pathname.startsWith('/build/')) return kept;
    const fresh = fetch(request).then(async (response) => {
        if (response.ok) await cache.put(request, response.clone());
        return response;
    });
    if (kept) {
        fresh.catch(() => {}); // no signal: the kept copy stands
        return kept;
    }
    return fresh;
}
