const CACHE_NAME = 'devangi-student-v11';
const ASSETS_TO_CACHE = [
  '/public/student/assets/css/student.css',
  '/public/student/install.js',
  '/public/student/assets/logo.png',
  '/public/student/assets/icon-192.png?v=9',
  '/public/student/assets/icon-512.png?v=9',
  '/public/student/manifest.json?v=10'
];

function isStaticAsset(url) {
  if (url.origin === self.location.origin) {
    return (
      url.pathname.startsWith('/public/student/assets/') ||
      url.pathname === '/public/student/install.js' ||
      url.pathname === '/public/student/manifest.json' ||
      url.pathname === '/public/student/manifest.webmanifest'
    );
  }
  return (
    url.hostname === 'cdn.jsdelivr.net' ||
    url.hostname === 'fonts.googleapis.com' ||
    url.hostname === 'fonts.gstatic.com'
  );
}

self.addEventListener('install', (e) => {
  e.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      return cache.addAll(ASSETS_TO_CACHE).catch(() => {});
    })
  );
  self.skipWaiting();
});

self.addEventListener('message', (e) => {
  if (e.data && e.data.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys().then((keys) => {
      return Promise.all(
        keys.map((key) => {
          if (key !== CACHE_NAME) {
            return caches.delete(key);
          }
        })
      );
    })
  );
  self.clients.claim();
});

self.addEventListener('fetch', (e) => {
  if (e.request.method !== 'GET') return;

  const url = new URL(e.request.url);

  // Stale-While-Revalidate for static assets & CDN libraries (instant load, background refresh)
  if (isStaticAsset(url)) {
    e.respondWith(
      caches.open(CACHE_NAME).then((cache) => {
        return cache.match(e.request).then((cached) => {
          const networkFetch = fetch(e.request).then((response) => {
            if (response && response.ok) {
              cache.put(e.request, response.clone());
            }
            return response;
          }).catch(() => cached);

          return cached || networkFetch;
        });
      })
    );
    return;
  }

  // Network-First for PHP/HTML pages with cache fallback when offline
  e.respondWith(
    fetch(e.request).catch(() => {
      return caches.match(e.request);
    })
  );
});

// Web Push Notification Handler (Android & iOS PWA)
self.addEventListener('push', (e) => {
  let data = {
    title: 'Devangi Student',
    body: 'તમારા માટે નવો મેસેજ છે.',
    url: '/public/student/notices.php',
    icon: '/public/student/assets/icon-192.png?v=9',
    badge: '/public/student/assets/icon-192.png?v=9',
    tag: 'devangi-push'
  };

  if (e.data) {
    try {
      const parsed = e.data.json();
      data = Object.assign(data, parsed);
    } catch (err) {
      data.body = e.data.text() || data.body;
    }
  }

  e.waitUntil(
    self.registration.showNotification(data.title, {
      body: data.body,
      icon: data.icon,
      badge: data.badge,
      tag: data.tag,
      vibrate: [150, 80, 150],
      data: { url: data.url || '/public/student/notices.php' }
    })
  );
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const targetUrl = (e.notification.data && e.notification.data.url) || '/public/student/notices.php';

  e.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windowClients) => {
      for (const client of windowClients) {
        if (client.url.includes('/public/student/') && 'focus' in client) {
          client.navigate(targetUrl);
          return client.focus();
        }
      }
      if (clients.openWindow) {
        return clients.openWindow(targetUrl);
      }
    })
  );
});
