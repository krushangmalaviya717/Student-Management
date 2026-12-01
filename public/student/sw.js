const CACHE_NAME = 'devangi-student-v10';
const ASSETS_TO_CACHE = [
  '/public/student/login.php',
  '/public/student/dashboard.php',
  '/public/student/assets/css/student.css',
  '/public/student/assets/logo.png',
  '/public/student/assets/icon-192.png?v=9',
  '/public/student/assets/icon-512.png?v=9',
  '/public/student/manifest.json'
];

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
