const CACHE_NAME = 'devangi-student-v12';
const ASSETS_TO_CACHE = [
  '/public/student/assets/css/student.css',
  '/public/student/install.js',
  '/public/student/assets/logo.png',
  '/public/student/assets/icon-192.png?v=9',
  '/public/student/assets/icon-512.png?v=9',
  '/public/student/manifest.json?v=10'
];

const LOADING_SHELL_HTML = `<!DOCTYPE html>
<html lang="gu">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Devangi Student</title>
<style>
  html, body {
    margin: 0; padding: 0; height: 100%;
    background: linear-gradient(155deg, #070d1f 0%, #0f172a 48%, #1e3a8a 100%);
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    color: #fff; text-align: center;
  }
  .logo-box {
    width: 104px; height: 104px; border-radius: 50%;
    background: #fff; padding: 6px;
    box-shadow: 0 12px 30px rgba(0,0,0,0.35);
    display: flex; align-items: center; justify-content: center;
    margin-bottom: 18px; position: relative;
  }
  .logo-box::after {
    content: ""; position: absolute; inset: -7px; border-radius: 50%;
    border: 3px solid rgba(255,255,255,0.18);
    border-top-color: #60a5fa;
    animation: spin 0.85s linear infinite;
  }
  .logo-box img { width: 100%; height: 100%; object-fit: contain; border-radius: 50%; }
  .title { font-size: 1.25rem; font-weight: 800; letter-spacing: -0.2px; }
  .sub { font-size: 0.82rem; color: rgba(255,255,255,0.72); margin-top: 4px; }
  .pill {
    margin-top: 18px; padding: 6px 14px; border-radius: 999px;
    background: rgba(255,255,255,0.12); font-size: 0.78rem; font-weight: 600;
  }
  @keyframes spin { to { transform: rotate(360deg); } }
</style>
</head>
<body>
  <div class="logo-box"><img src="/public/student/assets/logo.png" alt="Devangi Student"></div>
  <div class="title">Devangi Student</div>
  <div class="sub">Devangi Sewing Classes</div>
  <div class="pill" id="dsShellMsg">લોડ થઈ રહ્યું છે...</div>
  <script>
    (function() {
      fetch(window.location.href, {
        credentials: 'same-origin',
        redirect: 'follow',
        headers: { 'X-DS-Bypass-SW': '1' }
      }).then(function(res) {
        if (res.url && res.url !== window.location.href) {
          try { history.replaceState(null, '', res.url); } catch (e) {}
        }
        return res.text();
      }).then(function(html) {
        document.open();
        document.write(html);
        document.close();
      }).catch(function() {
        var el = document.getElementById('dsShellMsg');
        if (el) el.innerHTML = 'ઇન્ટરનેટ કનેક્શન નથી • <a href="" style="color:#93c5fd;">ફરી પ્રયાસ કરો</a>';
      });
    })();
  </script>
</body>
</html>`;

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

  // Navigation requests: show instant Loading Screen if server takes > 120ms (no black screen!)
  if (e.request.mode === 'navigate' && e.request.headers.get('X-DS-Bypass-SW') !== '1') {
    e.respondWith((async () => {
      const netPromise = fetch(e.request).catch(() => null);
      const timerPromise = new Promise((resolve) => setTimeout(() => resolve('TIMEOUT'), 120));
      const winner = await Promise.race([netPromise, timerPromise]);
      if (winner && winner !== 'TIMEOUT') {
        return winner;
      }
      return new Response(LOADING_SHELL_HTML, {
        headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' }
      });
    })());
    return;
  }

  // Network-First for other requests with cache fallback when offline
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
