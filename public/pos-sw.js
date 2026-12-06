/**
 * SGMS POS service worker (scope: /app/pos).
 *
 * Lets the POS open with no internet:
 *  - the POS page: from the network when it can (and saved), else the saved copy;
 *  - its CSS / JS / fonts / product photos: saved copies first, refreshed behind;
 *  - /app/pos/* JSON calls always go to the network (pos.js handles offline).
 */
const PAGE_CACHE = 'sgms-pos-pages';
const ASSET_CACHE = 'sgms-pos-assets';
const IMAGE_CACHE = 'sgms-pos-images';
const PAGE_TIMEOUT = 8000;

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

const scopePath = () => new URL(self.registration.scope).pathname.replace(/\/$/, '');

function pageKey(href) {
  const u = new URL(href);
  const branch = u.searchParams.get('branch');
  return u.origin + u.pathname + (branch ? '?branch=' + branch : '');
}

const isImage = (url) => /\.(png|jpe?g|webp|gif|svg|avif)$/i.test(url.pathname) || url.pathname.includes('/storage/');
const isAsset = (url) => isImage(url)
  || /\.(css|js|woff2?|ttf|eot|ico|map)$/i.test(url.pathname)
  || url.pathname.includes('/livewire/livewire');

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) {
    // Product photos on another host (CDN / storage): saved copies only.
    if (request.destination === 'image') event.respondWith(asset(event, request, url));
    return;
  }

  if (request.mode === 'navigate') {
    if (url.pathname.replace(/\/$/, '') === scopePath()) event.respondWith(page(request));
    return;
  }

  if (url.pathname.startsWith(scopePath() + '/')) return; // the POS's JSON calls
  if (isAsset(url)) event.respondWith(asset(event, request, url));
});

async function page(request) {
  const key = pageKey(request.url);
  const cache = await caches.open(PAGE_CACHE);

  try {
    const response = await withTimeout(fetch(request), PAGE_TIMEOUT);
    const type = response.headers.get('content-type') || '';

    if (response.status === 200 && type.includes('text/html') && !new URL(request.url).searchParams.has('exchange')) {
      await cache.put(key, response.clone());
    }

    return response;
  } catch (e) {
    const saved = (await cache.match(key)) || (await cache.match(pageKey(self.registration.scope.replace(/\/$/, ''))));
    if (saved) return saved;

    const any = (await cache.keys())[0];
    if (any) return cache.match(any);

    return new Response(
      '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline</title>'
      + '<body style="font-family:system-ui;padding:2rem;text-align:center"><h2>No internet</h2>'
      + '<p>Open the POS once while online on this device, then it works offline too.</p></body>',
      { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } },
    );
  }
}

async function asset(event, request, url) {
  const cacheName = isImage(url) ? IMAGE_CACHE : ASSET_CACHE;
  const saved = await caches.match(request);

  const fresh = fetch(request).then(async (response) => {
    if ((response.ok && (response.type === 'basic' || response.type === 'cors')) || (response.type === 'opaque' && isImage(url))) {
      const cache = await caches.open(cacheName);
      // Drop older versions of the same file (?v=... / ?id=...).
      for (const old of await cache.keys()) {
        const o = new URL(old.url);
        if (o.pathname === url.pathname && o.search !== url.search) await cache.delete(old);
      }
      await cache.put(request, response.clone());
    }
    return response;
  }).catch(() => null);

  if (saved) {
    event.waitUntil(fresh);
    return saved;
  }

  return (await fresh) || new Response('', { status: 504 });
}

function withTimeout(promise, ms) {
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('timeout')), ms);
    promise.then((v) => { clearTimeout(timer); resolve(v); }, (e) => { clearTimeout(timer); reject(e); });
  });
}
