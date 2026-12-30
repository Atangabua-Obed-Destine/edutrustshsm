{{-- A portal's service worker (App\Http\Controllers\PortalAppController).
     It never keeps a page: every screen is fetched live, and only with no
     connection at all is the offline page shown. It keeps the styles, the
     scripts and the icon. Never anything under /storage (pupils' photos,
     uploads), never a write. --}}
const VERSION = @json($version);
const OFFLINE_URL = @json($offlineUrl);
const PRECACHE = @json($precache);
const PREFIX = @json('edutrust-'.$portal.'-');
const STATIC_CACHE = PREFIX + 'static-v' + VERSION;
const SHELL_CACHE = PREFIX + 'shell-v' + VERSION;

@if(! $enabled)
@verbatim
// The kill switch (PWA_ENABLED=false): throw away every file kept, and go.
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys()
      .then(function (names) { return Promise.all(names.map(function (n) { return caches.delete(n); })); })
      .then(function () { return self.registration.unregister(); })
  );
});
@endverbatim
@else
@verbatim
function isStaticFile(url) {
  if (/\/storage\//.test(url.pathname)) { return false; }
  return /\/build\//.test(url.pathname)
      || /\/app-icon-\d+\.png$/.test(url.pathname)
      || /\.(css|js|woff2?|ttf|eot)$/i.test(url.pathname);
}

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(SHELL_CACHE)
      .then(function (cache) { return cache.addAll(PRECACHE); })
      .then(function () { return self.skipWaiting(); })
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (names) {
      return Promise.all(names.map(function (name) {
        // Only this portal's own, from an older version.
        if (name.indexOf(PREFIX) === 0 && name !== STATIC_CACHE && name !== SHELL_CACHE) { return caches.delete(name); }
        return null;
      }));
    }).then(function () { return self.clients.claim(); })
  );
});

self.addEventListener('fetch', function (event) {
  var request = event.request;
  if (request.method !== 'GET') { return; }
  var url = new URL(request.url);
  if (url.origin !== self.location.origin) { return; }

  // A screen: always live. Only with no connection at all, the offline page.
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request).catch(function () {
        return caches.match(OFFLINE_URL).then(function (page) {
          return page || new Response('', { status: 504, statusText: 'Offline' });
        });
      })
    );
    return;
  }

  // A style, script or the icon: from the network, kept for when there is none.
  if (isStaticFile(url)) {
    event.respondWith(
      fetch(request).then(function (response) {
        if (response && response.ok && response.type === 'basic') {
          var copy = response.clone();
          caches.open(STATIC_CACHE).then(function (cache) { cache.put(request, copy); });
        }
        return response;
      }).catch(function () { return caches.match(request); })
    );
  }
});
@endverbatim
@endif
