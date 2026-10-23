/**
 * Temhirt service worker.
 *
 * Caching policy is deliberately conservative: cache must never serve a
 * stale teacher dashboard or attendance roster while the network is
 * reachable. Cache only steps in when the network truly fails.
 *
 *   - HTML / navigations: network-only. On network failure, fall back to
 *     /offline.html. We never store rendered pages — they're user-scoped.
 *   - Vite build assets (/build/*): cache-first. URLs are content-hashed,
 *     so a new deploy ships new URLs and the old ones can sit in cache
 *     indefinitely without ever being wrong. This is what makes the app
 *     launch instantly when offline.
 *   - Icons / manifest / favicon: stale-while-revalidate. Tiny and rarely
 *     change.
 *   - Everything else (POST, API, auth, third-party): pass straight to
 *     the network, never touched.
 *
 * Bump CACHE_VERSION on any change to this file or the precache list to
 * force every client to drop the old caches on next activation.
 */
const CACHE_VERSION = 'v3';
const STATIC_CACHE  = `temhirt-static-${CACHE_VERSION}`;
const SHELL_CACHE   = `temhirt-shell-${CACHE_VERSION}`;

const SHELL_ASSETS = [
  '/offline.html',
  '/manifest.webmanifest',
  '/icons/icon.svg?v=2',
  '/icons/icon-maskable.svg?v=2',
  '/favicon.svg?v=2',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(SHELL_CACHE).then((cache) => cache.addAll(SHELL_ASSETS)),
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    const keys = await caches.keys();
    await Promise.all(
      keys
        .filter((k) => k !== STATIC_CACHE && k !== SHELL_CACHE)
        .map((k) => caches.delete(k)),
    );
    await self.clients.claim();
  })());
});

self.addEventListener('fetch', (event) => {
  const req = event.request;

  // Never cache non-GET. Auth POSTs, attendance saves, settings updates,
  // anything mutating goes straight through.
  if (req.method !== 'GET') return;

  const url = new URL(req.url);

  // Same-origin only. Don't proxy fonts.googleapis.com etc — let the
  // browser's own HTTP cache handle them with their own headers.
  if (url.origin !== self.location.origin) return;

  // Honour explicit no-store from the page (e.g. one-off "force fresh" reqs).
  if (req.cache === 'no-store') return;

  // Vite hashed assets: cache-first. URL == content fingerprint, so a hit
  // is by definition correct.
  if (url.pathname.startsWith('/build/')) {
    event.respondWith(cacheFirst(req, STATIC_CACHE));
    return;
  }

  // Tiny shell files: stale-while-revalidate.
  if (
    url.pathname === '/manifest.webmanifest' ||
    url.pathname === '/favicon.svg' ||
    url.pathname.startsWith('/icons/')
  ) {
    event.respondWith(staleWhileRevalidate(req, SHELL_CACHE));
    return;
  }

  // Navigations / HTML: network-only with offline fallback. We never put
  // a rendered page into the cache — the body is user-specific and could
  // leak across sessions or schools.
  if (req.mode === 'navigate' || (req.headers.get('accept') || '').includes('text/html')) {
    event.respondWith(networkWithOfflineFallback(req));
    return;
  }

  // Everything else (XHR JSON, etc): pass through, no caching.
});

async function cacheFirst(req, cacheName) {
  const cache = await caches.open(cacheName);
  const hit = await cache.match(req);
  if (hit) return hit;
  const res = await fetch(req);
  if (res.ok) cache.put(req, res.clone());
  return res;
}

async function staleWhileRevalidate(req, cacheName) {
  const cache = await caches.open(cacheName);
  const hit = await cache.match(req);
  const fetching = fetch(req).then((res) => {
    if (res.ok) cache.put(req, res.clone());
    return res;
  }).catch(() => hit);
  return hit || fetching;
}

async function networkWithOfflineFallback(req) {
  try {
    return await fetch(req);
  } catch {
    const cache = await caches.open(SHELL_CACHE);
    const offline = await cache.match('/offline.html');
    return offline || new Response('Offline', { status: 503, headers: { 'Content-Type': 'text/plain' } });
  }
}

// Allow the page to trigger an immediate update when a new SW is waiting.
self.addEventListener('message', (event) => {
  if (event.data === 'skipWaiting') self.skipWaiting();
});
