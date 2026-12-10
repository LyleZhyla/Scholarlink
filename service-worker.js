const CACHE_NAME = 'scholarlink-v6'; // Bumped to v6: network-first for CSS/JS so style rebuilds apply immediately

// Only cache static public assets (never dynamic .php pages, /actions/, or /uploads/)
const STATIC_ASSET_PATTERN = /\/assets\/.*\.(?:css|js|png|jpg|jpeg|gif|webp|svg|woff2?|ttf|ico)$/i;
const CODE_ASSET_PATTERN = /\/assets\/.*\.(?:css|js)$/i;

self.addEventListener('install', event => {
  self.skipWaiting();
});

self.addEventListener('fetch', event => {
  const req = event.request;
  if (req.method !== 'GET') return;

  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  // Never cache authenticated pages, API actions, or private uploaded documents
  if (req.mode === 'navigate' || !STATIC_ASSET_PATTERN.test(url.pathname)) {
    return;
  }

  // CSS & JS: network-first so rebuilt styles/scripts appear immediately, falling back to cache offline
  if (CODE_ASSET_PATTERN.test(url.pathname)) {
    event.respondWith(
      fetch(req)
        .then(response => {
          if (response && response.ok && response.type === 'basic') {
            const copy = response.clone();
            caches.open(CACHE_NAME).then(cache => cache.put(req, copy));
          }
          return response;
        })
        .catch(() => caches.match(req))
    );
    return;
  }

  // Images & fonts: cache-first with background fill
  event.respondWith(
    caches.match(req).then(cached => {
      if (cached) return cached;
      return fetch(req).then(response => {
        if (response && response.ok && response.type === 'basic') {
          const copy = response.clone();
          caches.open(CACHE_NAME).then(cache => cache.put(req, copy));
        }
        return response;
      });
    })
  );
});

// Purge old caches (including v3 caches that previously stored HTML pages)
self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(cacheNames =>
      Promise.all(
        cacheNames.map(cacheName => (cacheName !== CACHE_NAME ? caches.delete(cacheName) : null))
      )
    )
  );
  self.clients.claim();
});
