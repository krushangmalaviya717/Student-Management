// Devangi Student PWA Installation & Update Manager v6
const DEVANGI_APP_VERSION = '2.1.0';
const DEVANGI_VERSION_KEY = 'devangi_app_seen_version';
let deferredPrompt = window.__dsDeferredPrompt || null;
let waitingWorker = null;

function showPwaInstallTriggers() {
  document.querySelectorAll('.pwa-install-trigger, #pwaInstallCard, #pwaInstallBtn').forEach(el => {
    el.style.display = '';
  });
}

if (deferredPrompt) {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', showPwaInstallTriggers, { once: true });
  } else {
    showPwaInstallTriggers();
  }
}

// Standalone mode check (is app already installed and running?)
function isRunningStandalone() {
  return window.matchMedia('(display-mode: standalone)').matches 
    || window.navigator.standalone === true 
    || document.referrer.includes('android-app://');
}

// iOS Device check
function isIosDevice() {
  const ua = window.navigator.userAgent.toLowerCase();
  return /iphone|ipad|ipod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
}

// Listen for native install prompt as early as possible
window.addEventListener('beforeinstallprompt', (e) => {
  e.preventDefault();
  deferredPrompt = e;
  console.log('PWA: Native beforeinstallprompt captured successfully!');
  
  // Show all install triggers
  document.querySelectorAll('.pwa-install-trigger, #pwaInstallCard, #pwaInstallBtn').forEach(el => {
    el.style.display = '';
  });
});

// Hide buttons if already running inside installed standalone app
function checkInstallState() {
  if (isRunningStandalone()) {
    document.documentElement.classList.add('ds-standalone');
    document.querySelectorAll('.pwa-install-trigger, #pwaInstallCard, #pwaInstallBtn').forEach(el => {
      el.style.display = 'none';
    });
  }
}
window.dsCheckInstallState = checkInstallState;

// Master Install Trigger
window.triggerPwaInstall = async function() {
  // If already running inside installed app
  if (isRunningStandalone()) {
    alert('✅ આ એપ તમારા ફોનમાં પહેલેથી જ ઇન્સ્ટોલ કરેલી છે!');
    return;
  }

  // 1. Android / Chrome: Native 1-Click Install Prompt
  if (deferredPrompt) {
    try {
      deferredPrompt.prompt();
      const choice = await deferredPrompt.userChoice;
      console.log('PWA outcome:', choice.outcome);
      if (choice.outcome === 'accepted') {
        deferredPrompt = null;
        document.querySelectorAll('.pwa-install-trigger, #pwaInstallCard, #pwaInstallBtn').forEach(el => el.style.display = 'none');
      }
      return;
    } catch (err) {
      console.warn('PWA prompt error:', err);
    }
  }

  // 2. iPhone / iPad (iOS Safari)
  if (isIosDevice()) {
    showIosModal();
    return;
  }

  // 3. Android Fallback (if native prompt is delayed or user already added)
  showAndroidModal();
};

function showIosModal() {
  const existing = document.getElementById('iosInstallModal');
  if (existing) existing.remove();

  const html = `
    <div id="iosInstallModal" style="position:fixed;inset:0;background:rgba(15,23,42,0.78);z-index:999999;display:flex;flex-direction:column;justify-content:flex-end;align-items:center;backdrop-filter:blur(6px);animation:fadeInIos 0.25s ease;">
      <div style="background:#ffffff;border-radius:28px 28px 0 0;padding:24px 20px 20px;max-width:480px;width:100%;text-align:center;box-shadow:0 -12px 35px rgba(0,0,0,0.3);box-sizing:border-box;position:relative;">
        
        <!-- Drag pill indicator -->
        <div style="width:42px;height:5px;background:#cbd5e1;border-radius:10px;margin:0 auto 16px;"></div>

        <div style="display:flex;align-items:center;justify-content:center;gap:10px;margin-bottom:6px;">
          <div style="width:40px;height:40px;background:linear-gradient(135deg, #1e3a8a, #2563eb);border-radius:12px;color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.3rem;box-shadow:0 4px 12px rgba(30,58,138,0.25);">
            ✂️
          </div>
          <h3 style="font-weight:800;color:#0f172a;margin:0;font-size:1.22rem;">iPhone માં એપ ઇન્સ્ટોલ કરો</h3>
        </div>
        <p style="font-size:0.86rem;color:#64748b;margin:0 0 16px;">હોમ સ્ક્રીન પર ઉમેરવા માટે નીચેના ૩ સરળ સ્ટેપ કરો:</p>

        <!-- Visual Safari Bottom Bar Mockup (Exact match to Safari) -->
        <div style="margin:0 0 16px;padding:12px 14px;background:#f8fafc;border-radius:18px;border:1.5px solid #e2e8f0;">
          <div style="font-size:0.82rem;color:#475569;font-weight:700;margin-bottom:12px;">
            તમારા ફોનમાં નીચે બરાબર વચ્ચે આ બટન છે 👇
          </div>
          <div style="display:flex;align-items:center;justify-content:space-around;background:#ffffff;padding:10px 14px;border-radius:14px;box-shadow:0 2px 8px rgba(0,0,0,0.06);border:1px solid #e2e8f0;">
            <span style="color:#94a3b8;font-size:1.3rem;font-weight:700;">‹</span>
            <span style="color:#94a3b8;font-size:1.3rem;font-weight:700;">›</span>
            
            <!-- Highlighted Safari Share Icon -->
            <div style="position:relative;display:flex;flex-direction:column;align-items:center;">
              <div style="position:absolute;top:-28px;background:#007aff;color:#ffffff;font-size:0.72rem;font-weight:800;padding:2px 8px;border-radius:20px;white-space:nowrap;box-shadow:0 2px 6px rgba(0,122,255,0.4);animation:bounceDown 1s infinite alternate;">
                આ દબાવો 👇
              </div>
              <div style="background:#eff6ff;padding:8px 14px;border-radius:12px;border:2.5px solid #007aff;display:inline-flex;align-items:center;box-shadow:0 0 0 4px rgba(0,122,255,0.2);">
                <svg width="22" height="26" viewBox="0 0 24 28" fill="none" stroke="#007aff" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M12 2v14M6 8l6-6 6 6"/>
                  <path d="M4 11v11a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3V11"/>
                </svg>
              </div>
            </div>

            <span style="color:#94a3b8;font-size:1.15rem;">📖</span>
            <span style="color:#94a3b8;font-size:1.15rem;">⧉</span>
          </div>
        </div>

        <!-- Steps list -->
        <div style="text-align:left;font-size:0.9rem;color:#1e293b;background:#f8fafc;padding:14px 14px;border-radius:16px;border:1px solid #e2e8f0;display:flex;flex-direction:column;gap:12px;">
          
          <div style="display:flex;align-items:center;gap:10px;">
            <span style="background:#2563eb;color:#fff;width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:0.8rem;flex-shrink:0;">1</span>
            <div style="line-height:1.4;flex:1;">
              નીચે વચ્ચે આવેલું <b>Share</b> બટન દબાવો.
            </div>
          </div>

          <div style="display:flex;align-items:center;gap:10px;">
            <span style="background:#2563eb;color:#fff;width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:0.8rem;flex-shrink:0;">2</span>
            <div style="line-height:1.4;flex:1;">
              મેનુમાં નીચે સ્ક્રોલ કરીને 
              <span style="display:inline-flex;align-items:center;gap:4px;background:#ffffff;padding:2px 8px;border-radius:6px;border:1px solid #cbd5e1;font-weight:700;color:#0f172a;margin:2px 0;">
                <span style="font-size:1.05rem;color:#2563eb;line-height:1;">⊞</span> 'Add to Home Screen'
              </span>
              પસંદ કરો.
            </div>
          </div>

          <div style="display:flex;align-items:center;gap:10px;">
            <span style="background:#2563eb;color:#fff;width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:0.8rem;flex-shrink:0;">3</span>
            <div style="line-height:1.4;flex:1;">
              ઉપર જમણી બાજુ આવેલું 
              <span style="background:#007aff;color:#fff;padding:2px 10px;border-radius:6px;font-weight:700;font-size:0.82rem;display:inline-block;">Add</span> 
              દબાવો.
            </div>
          </div>

        </div>

        <button type="button" style="width:100%;margin-top:16px;padding:13px;background:#1e3a8a;color:#fff;border:none;border-radius:14px;font-weight:800;font-size:0.98rem;cursor:pointer;box-shadow:0 4px 12px rgba(30,58,138,0.25);" onclick="document.getElementById('iosInstallModal').remove();">
          સમજાઈ ગયું (બંધ કરો)
        </button>

      </div>
    </div>

    <style>
      @keyframes fadeInIos {
        from { opacity: 0; transform: translateY(20px); }
        to { opacity: 1; transform: translateY(0); }
      }
      @keyframes bounceDown {
        from { transform: translateY(0); }
        to { transform: translateY(5px); }
      }
    </style>
  `;
  document.body.insertAdjacentHTML('beforeend', html);
}

function showAndroidModal() {
  const existing = document.getElementById('androidInstallModal');
  if (existing) existing.remove();

  const html = `
    <div id="androidInstallModal" style="position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:999999;display:flex;align-items:center;justify-content:center;padding:20px;backdrop-filter:blur(4px);">
      <div style="background:#ffffff;border-radius:20px;padding:26px 20px;max-width:380px;width:100%;text-align:center;box-shadow:0 15px 35px rgba(0,0,0,0.3);box-sizing:border-box;">
        <div style="width:56px;height:56px;border-radius:50%;background:#e0e7ff;color:#4338ca;display:flex;align-items:center;justify-content:center;margin:0 auto 14px;font-size:1.6rem;">
          📥
        </div>
        <h4 style="font-weight:700;color:#0f172a;margin-bottom:8px;font-size:1.15rem;">એપ ઇન્સ્ટોલ કરવા માટે</h4>
        <p style="font-size:0.88rem;color:#475569;margin-bottom:20px;line-height:1.5;">
          જો તમારા ફોનમાં એપ પહેલેથી ઉમેરેલી હોય તો હોમ સ્ક્રીન પર જુઓ.<br><br>
          અથવા Chrome માં ઉપર <b>૩ ટપકાં (⋮)</b> પર ક્લિક કરી <b>"Install app"</b> સિલેક્ટ કરો.
        </p>
        <button type="button" style="width:100%;padding:12px;background:#1e3a8a;color:#fff;border:none;border-radius:12px;font-weight:700;font-size:0.95rem;cursor:pointer;" onclick="document.getElementById('androidInstallModal').remove();">
          સમજાઈ ગયું (OK)
        </button>
      </div>
    </div>
  `;
  document.body.insertAdjacentHTML('beforeend', html);
}

// Ensure listeners are bound immediately
function initPwa() {
  checkInstallState();
  document.querySelectorAll('.pwa-install-trigger').forEach(btn => {
    btn.onclick = function(e) {
      e.preventDefault();
      window.triggerPwaInstall();
    };
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initPwa);
} else {
  initPwa();
}

window.addEventListener('appinstalled', () => {
  console.log('PWA: Successfully installed');
  try { localStorage.setItem(DEVANGI_VERSION_KEY, DEVANGI_APP_VERSION); } catch (e) {}
  document.querySelectorAll('.pwa-install-trigger, #pwaInstallCard, #pwaInstallBtn').forEach(el => el.style.display = 'none');
});

// Smart App Update Banner / Modal for Already-Installed Users
function showAppUpdatePrompt(forceSwUpdate) {
  if (document.getElementById('devangiUpdateSheet')) return;

  const ios = isIosDevice();
  const titleText = 'નવું અપડેટ ઉપલબ્ધ છે! ✨';
  const descHtml = ios
    ? `<p style="font-size:0.86rem;color:#475569;margin:0 0 12px;line-height:1.55;">
         <b>Devangi Student</b> નું નવું વર્ઝન (લોગો અને નામ સાથે) આવી ગયું છે.
       </p>
       <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;padding:12px 14px;text-align:left;font-size:0.82rem;color:#334155;line-height:1.6;margin-bottom:14px;">
         <div style="font-weight:700;color:#0f172a;margin-bottom:4px;">📱 iPhone માં નવો લોગો અને નામ લાવવા માટે:</div>
         <div>1. હોમ સ્ક્રીન પરથી જૂનું <b>Devangi</b> આઇકન <b>Delete</b> કરો.</div>
         <div>2. <b>Safari</b> માં આ સાઇટ ખોલીને <b>Share → Add to Home Screen</b> કરો.</div>
       </div>`
    : `<p style="font-size:0.88rem;color:#475569;margin:0 0 16px;line-height:1.55;">
         <b>Devangi Student</b> નું નવું વર્ઝન (નવો લોગો, સ્માર્ટ લોડર અને સુધારાઓ) તૈયાર છે. અપડેટ કરવા નીચેના બટન પર ક્લિક કરો.
       </p>`;

  const html = `
    <div id="devangiUpdateSheet" style="position:fixed;inset:0;background:rgba(15,23,42,0.65);z-index:999998;display:flex;align-items:flex-end;justify-content:center;padding:12px;backdrop-filter:blur(4px);">
      <div style="background:#ffffff;border-radius:24px;padding:22px 18px 18px;max-width:440px;width:100%;text-align:center;box-shadow:0 -10px 35px rgba(15,23,42,0.28);box-sizing:border-box;">
        <div style="width:64px;height:64px;border-radius:50%;background:#ffffff;border:2px solid #e2e8f0;padding:4px;margin:0 auto 10px;box-shadow:0 8px 20px rgba(15,23,42,0.12);overflow:hidden;">
          <img src="/public/student/assets/logo.png" alt="Devangi Student" style="width:100%;height:100%;object-fit:contain;border-radius:50%;">
        </div>
        <h3 style="font-weight:800;color:#0f172a;margin:0 0 6px;font-size:1.15rem;">${titleText}</h3>
        ${descHtml}
        <div style="display:flex;gap:10px;">
          <button type="button" id="dsUpdateDismissBtn" style="flex:1;padding:12px;background:#f1f5f9;color:#475569;border:none;border-radius:12px;font-weight:700;font-size:0.9rem;cursor:pointer;">
            પછીથી
          </button>
          <button type="button" id="dsUpdateNowBtn" style="flex:1.4;padding:12px;background:linear-gradient(135deg,#1e3a8a,#2563eb);color:#fff;border:none;border-radius:12px;font-weight:700;font-size:0.92rem;cursor:pointer;box-shadow:0 6px 16px rgba(30,58,138,0.28);">
            ${ios ? '🔄 રિફ્રેશ કરો' : '🚀 અપડેટ કરો (Update)'}
          </button>
        </div>
      </div>
    </div>
  `;

  document.body.insertAdjacentHTML('beforeend', html);

  document.getElementById('dsUpdateDismissBtn').onclick = function() {
    try { localStorage.setItem(DEVANGI_VERSION_KEY, DEVANGI_APP_VERSION); } catch (e) {}
    const el = document.getElementById('devangiUpdateSheet');
    if (el) el.remove();
  };

  document.getElementById('dsUpdateNowBtn').onclick = function() {
    try { localStorage.setItem(DEVANGI_VERSION_KEY, DEVANGI_APP_VERSION); } catch (e) {}
    if (waitingWorker) {
      waitingWorker.postMessage({ type: 'SKIP_WAITING' });
    }
    if ('caches' in window) {
      caches.keys().then((keys) => Promise.all(keys.map((k) => caches.delete(k)))).finally(() => {
        window.location.reload();
      });
    } else {
      window.location.reload();
    }
  };
}

function checkAppUpdatePrompt() {
  if (!isRunningStandalone()) return;
  let seen = null;
  try { seen = localStorage.getItem(DEVANGI_VERSION_KEY); } catch (e) {}
  if (seen !== DEVANGI_APP_VERSION) {
    setTimeout(() => showAppUpdatePrompt(false), 1200);
  }
}

// Register Service Worker & Watch for Updates
if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    checkAppUpdatePrompt();
    navigator.serviceWorker.register('/public/student/sw.js', { scope: '/public/student/' })
      .then((reg) => {
        console.log('PWA: Service Worker Active:', reg.scope);
        initStudentPush(reg);
        if (reg.waiting && isRunningStandalone()) {
          waitingWorker = reg.waiting;
          showAppUpdatePrompt(true);
        }
        reg.addEventListener('updatefound', () => {
          const newWorker = reg.installing;
          if (!newWorker) return;
          newWorker.addEventListener('statechange', () => {
            if (newWorker.state === 'installed' && navigator.serviceWorker.controller && isRunningStandalone()) {
              waitingWorker = newWorker;
              showAppUpdatePrompt(true);
            }
          });
        });
      })
      .catch((err) => console.warn('PWA: SW note:', err));
  });
}

function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
  const rawData = window.atob(base64);
  const outputArray = new Uint8Array(rawData.length);
  for (let i = 0; i < rawData.length; ++i) {
    outputArray[i] = rawData.charCodeAt(i);
  }
  return outputArray;
}

async function subscribeStudentDevice(reg) {
  const keyRes = await fetch('/public/student/push_subscribe.php', { credentials: 'same-origin' });
  if (!keyRes.ok) return false;
  const keyData = await keyRes.json();
  if (!keyData.success || !keyData.publicKey) return false;

  let sub = await reg.pushManager.getSubscription();
  if (!sub) {
    sub = await reg.pushManager.subscribe({
      userVisibleOnly: true,
      applicationServerKey: urlBase64ToUint8Array(keyData.publicKey),
    });
  }

  const saveRes = await fetch('/public/student/push_subscribe.php', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: 'subscribe', subscription: sub.toJSON() }),
  });
  return saveRes.ok;
}

const DEVANGI_PUSH_OPT_OUT_KEY = 'devangi_push_opt_out';

function isPushOptedOut() {
  try { return localStorage.getItem(DEVANGI_PUSH_OPT_OUT_KEY) === '1'; } catch (e) { return false; }
}

function setPushOptOut(val) {
  try {
    if (val) localStorage.setItem(DEVANGI_PUSH_OPT_OUT_KEY, '1');
    else localStorage.removeItem(DEVANGI_PUSH_OPT_OUT_KEY);
  } catch (e) {}
}

function initStudentPush(reg) {
  if (!('Notification' in window) || !('PushManager' in window)) {
    syncPushToggleUI(false, 'આ બ્રાઉઝર/ડિવાઇસમાં સપોર્ટ નથી');
    return;
  }

  const card = document.getElementById('pushNotifyCard');
  const titleEl = document.getElementById('pushNotifyTitle');
  const descEl = document.getElementById('pushNotifyDesc');
  const btnTextEl = document.getElementById('pushNotifyBtnText');
  const optedOut = isPushOptedOut();

  if (optedOut) {
    if (card) card.style.display = 'block';
    if (titleEl) titleEl.textContent = 'નોટિફિકેશન બંધ છે';
    if (descEl) descEl.textContent = 'ક્લાસની નોટિસ અને ફી અપડેટ્સ મેળવવા માટે ફરી ચાલુ કરો';
    if (btnTextEl) btnTextEl.textContent = 'નોટિફિકેશન ચાલુ કરો (Turn ON)';
    syncPushToggleUI(false, 'બંધ છે (તમે બંધ કરેલ છે)');
    return;
  }

  if (Notification.permission === 'granted') {
    if (card) card.style.display = 'none';
    subscribeStudentDevice(reg).then((ok) => {
      syncPushToggleUI(true, ok ? 'ચાલુ છે (ON)' : 'ચાલુ છે');
    }).catch(() => {});
  } else if (Notification.permission === 'default') {
    if (card) card.style.display = 'block';
    syncPushToggleUI(true, 'મંજૂરી બાકી (પ્રથમ ટૅપ પર ચાલુ થશે)');

    // Automatically request permission on the student's very first tap so they don't have to search for settings
    if (document.getElementById('pushNotifyCard') || document.querySelector('.container-app')) {
      const autoAskOnce = function() {
        document.removeEventListener('click', autoAskOnce, true);
        if (isPushOptedOut() || Notification.permission !== 'default') return;
        window.enableStudentPushNotifications();
      };
      document.addEventListener('click', autoAskOnce, { once: true, capture: true });
    }
  } else {
    if (card) card.style.display = 'block';
    if (titleEl) titleEl.textContent = 'નોટિફિકેશન બ્લોક છે';
    if (descEl) descEl.textContent = 'બ્રાઉઝર/ફોન સેટિંગ્સમાં જઈને Notifications Allow કરો';
    if (btnTextEl) btnTextEl.textContent = 'કેવી રીતે ચાલુ કરવું? (How to Enable)';
    syncPushToggleUI(false, 'ફોન સેટિંગ્સમાંથી બ્લોક કરેલ છે');
  }
}

function syncPushToggleUI(isOn, statusText) {
  const toggle = document.getElementById('studentPushToggle');
  const label = document.getElementById('studentPushStatusText');
  if (toggle) toggle.checked = !!isOn;
  if (label && statusText) label.textContent = statusText;
}

window.enableStudentPushNotifications = async function() {
  if (!('Notification' in window) || !('serviceWorker' in navigator)) return false;
  const card = document.getElementById('pushNotifyCard');
  if (Notification.permission === 'denied') {
    var stepsEl = document.getElementById('pushBlockedSteps');
    var ua = navigator.userAgent || '';
    if (stepsEl) {
      if (/iPhone|iPad|iPod/i.test(ua)) {
        stepsEl.innerHTML =
          '<div class="mb-2"><strong>1.</strong> ફોનના <strong>Settings</strong> ખોલો</div>' +
          '<div class="mb-2"><strong>2.</strong> <strong>Devangi Student</strong> (અથવા Safari) → <strong>Notifications</strong> પસંદ કરો</div>' +
          '<div><strong>3.</strong> <strong>Allow Notifications</strong> ચાલુ કરો અને અહીં Refresh દબાવો</div>';
      } else if (/Android/i.test(ua)) {
        stepsEl.innerHTML =
          '<div class="mb-2"><strong>1.</strong> ઉપર એડ્રેસ બારમાં <strong>🔒 / ⚙️ આઇકોન</strong> (અથવા App Info → Notifications) ખોલો</div>' +
          '<div class="mb-2"><strong>2.</strong> <strong>Permissions → Notifications</strong> પર ક્લિક કરો</div>' +
          '<div><strong>3.</strong> <strong>Allow</strong> ચાલુ કરીને નીચે <strong>Refresh</strong> દબાવો</div>';
      }
    }
    var modalEl = document.getElementById('pushBlockedModal');
    if (modalEl && window.bootstrap && window.bootstrap.Modal) {
      window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    } else {
      alert('નોટિફિકેશન બ્લોક છે.\n\nએડ્રેસ બાર પાસેના 🔒 / ⚙️ આઇકોન → Permissions → Notifications → Allow પસંદ કરો અને પેજ રિફ્રેશ કરો.');
    }
    return false;
  }
  try {
    setPushOptOut(false);
    const permission = await Notification.requestPermission();
    if (permission === 'granted') {
      const reg = await navigator.serviceWorker.ready;
      await subscribeStudentDevice(reg);
      syncPushToggleUI(true, 'ચાલુ છે (ON)');
      if (card) {
        card.innerHTML = '<div class="text-success fw-bold small"><i class="bi bi-check-circle-fill me-1"></i> મોબાઇલ નોટિફિકેશન ચાલુ થઈ ગયા છે!</div>';
        setTimeout(() => { card.style.display = 'none'; }, 2200);
      }
      return true;
    } else if (permission === 'denied') {
      if (card) card.style.display = 'none';
      syncPushToggleUI(false, 'ફોન સેટિંગ્સમાંથી બ્લોક કરેલ છે');
    }
  } catch (err) {
    console.warn('Push enable error:', err);
  }
  return false;
};

window.toggleStudentPushSetting = async function(enable) {
  const label = document.getElementById('studentPushStatusText');
  const toggle = document.getElementById('studentPushToggle');
  if (!('Notification' in window) || !('serviceWorker' in navigator)) {
    if (toggle) toggle.checked = false;
    return;
  }

  if (!enable) {
    setPushOptOut(true);
    if (label) label.textContent = 'બંધ થઈ રહ્યું છે...';
    try {
      const reg = await navigator.serviceWorker.ready;
      const sub = await reg.pushManager.getSubscription();
      if (sub) {
        await fetch('/public/student/push_subscribe.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ action: 'unsubscribe', subscription: sub.toJSON() }),
        });
        await sub.unsubscribe();
      }
    } catch (e) {}
    syncPushToggleUI(false, 'બંધ છે (OFF)');
  } else {
    setPushOptOut(false);
    if (label) label.textContent = 'ચાલુ થઈ રહ્યું છે...';
    const ok = await window.enableStudentPushNotifications();
    if (!ok && toggle && Notification.permission !== 'granted') {
      toggle.checked = false;
    }
  }
};
