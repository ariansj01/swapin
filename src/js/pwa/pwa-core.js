(function (global) {
  'use strict';

  const P = global.SwaapinPlatform;
  if (!P) {
    console.warn('[PWA] platform-detector.js must be loaded before pwa-core.js');
    return;
  }

  const appUrl = (document.querySelector('meta[name="app-url"]')?.content || '').replace(/\/$/, '') || '';
  const STORAGE_KEYS = {
    INSTALL_DISMISSED_AT: 'swaapin_pwa_install_dismissed_at',
    INSTALL_LAST_SHOWN: 'swaapin_pwa_install_last_shown',
    INSTALL_ACCEPTED: 'swaapin_pwa_install_accepted',
    SW_UPDATED: 'swaapin_pwa_sw_updated',
    NOTIFY_HINT_SHOWN: 'swaapin_pwa_notify_hint_shown',
  };
  const DISMISS_COOLDOWN_MS = 7 * 24 * 60 * 60 * 1000;
  const NOTIFY_HINT_DELAY_MS = 15000;

  function getAppUrl() { return appUrl; }

  function getSwUrl() {
    if (P.isIos()) return `${appUrl}/sw-ios.js`;
    if (P.isAndroid()) return `${appUrl}/sw-android.js`;
    return `${appUrl}/sw.js`;
  }

  function getManifestUrl() {
    if (P.isIos()) return `${appUrl}/src/img/fav_icon/site-ios.webmanifest`;
    if (P.isAndroid()) return `${appUrl}/src/img/fav_icon/site-android.webmanifest`;
    return `${appUrl}/src/img/fav_icon/site.webmanifest`;
  }

  function registerServiceWorker() {
    if (!('serviceWorker' in navigator)) return Promise.resolve(null);
    const swUrl = getSwUrl();
    // Imported sw-core.js must participate in each update check as well.
    const regOptions = { scope: '/', updateViaCache: 'none' };
    return navigator.serviceWorker.register(swUrl, regOptions)
      .then((reg) => {
        SwaapinPWA.emit('sw:registered', { registration: reg });
        if (reg.waiting) SwaapinPWA.emit('sw:waiting', { registration: reg });
        reg.addEventListener('updatefound', () => {
          const nw = reg.installing;
          if (!nw) return;
          nw.addEventListener('statechange', () => {
            if (nw.state === 'installed' && navigator.serviceWorker.controller) {
              SwaapinPWA.emit('sw:update-ready', { registration: reg, worker: nw });
            }
          });
        });
        return reg;
      })
      .catch((err) => {
        console.warn('[PWA] SW registration failed:', err);
        return null;
      });
  }

  function ensureManifest() {
    const existing = document.querySelector('link[rel="manifest"]');
    const target = getManifestUrl();
    if (existing && existing.href.endsWith(target.replace(/^\//, ''))) return;
    if (existing) existing.remove();
    const link = document.createElement('link');
    link.rel = 'manifest';
    link.href = target;
    link.crossOrigin = 'use-credentials';
    document.head.appendChild(link);
  }

  let deferredPrompt = null;
  function captureBeforeInstallPrompt() {
    window.addEventListener('beforeinstallprompt', (e) => {
      e.preventDefault();
      deferredPrompt = e;
      SwaapinPWA.emit('install:prompt-captured', { prompt: e });
    });
    window.addEventListener('appinstalled', () => {
      try { localStorage.setItem(STORAGE_KEYS.INSTALL_ACCEPTED, '1'); } catch {}
      deferredPrompt = null;
      SwaapinPWA.emit('install:installed', {});
    });
  }

  function canShowInstallBanner() {
    if (document.querySelector('.auth-login-page')) return false;
    if (P.isStandalone()) return false;
    try {
      if (localStorage.getItem(STORAGE_KEYS.INSTALL_ACCEPTED) === '1') return false;
      const dismissed = parseInt(localStorage.getItem(STORAGE_KEYS.INSTALL_DISMISSED_AT) || '0', 10);
      if (dismissed && Date.now() - dismissed < DISMISS_COOLDOWN_MS) return false;
    } catch {}
    const support = P.getPwaInstallSupport();
    if (P.isAndroid()) return support.canPrompt && !!deferredPrompt;
    if (P.isIos()) return support.addToHomeManual && P.isSafari();
    return false;
  }

  function showInstallPrompt() {
    // اگر همین حالا به‌صورت اپ نصب/باز شده باشد، پنجرهٔ نصب معنایی ندارد.
    if (P.isStandalone()) {
      SwaapinPWA.emit('install:already-installed', { platform: P.getPlatform() });
      return Promise.resolve(false);
    }
    // ۱) اندروید: پنجرهٔ نصب بومی مرورگر (در صورت موجود بودن رویداد).
    if (P.isAndroid() && deferredPrompt) {
      return deferredPrompt.prompt().then((choice) => {
        deferredPrompt = null;
        return choice.outcome === 'accepted';
      });
    }
    // ۲) آیفون: شیت راهنمای «افزودن به صفحه اصلی» (با force تا کلیک کاربر نادیده گرفته نشود).
    if (P.isIos() && global.SwaapinPWAIos && typeof global.SwaapinPWAIos.showIosAddToHomeSheet === 'function') {
      const sheet = global.SwaapinPWAIos.showIosAddToHomeSheet({ force: true });
      if (sheet) return Promise.resolve(null);
    }
    // ۳) اندروید بدون پنجرهٔ بومی (مثلاً رویداد capture نشده): بنر نصب/راهنما.
    if (P.isAndroid() && global.SwaapinPWAAndroid && typeof global.SwaapinPWAAndroid.showInstallBanner === 'function') {
      const banner = global.SwaapinPWAAndroid.showInstallBanner({ force: true });
      if (banner) return Promise.resolve(null);
    }
    // ۴) سایر حالت‌ها (مرورگر داخلی/دسکتاپ): اعلام درخواست راهنمای دستی برای صفحهٔ میزبان.
    SwaapinPWA.emit('install:manual-instructions', { platform: P.getPlatform() });
    return Promise.resolve(false);
  }

  function dismissInstallBanner() {
    try { localStorage.setItem(STORAGE_KEYS.INSTALL_DISMISSED_AT, String(Date.now())); } catch {}
    SwaapinPWA.emit('install:dismissed', {});
  }

  function applyPlatformBadge(count) {
    if (!P.supportsBadge()) return;
    if (count > 0) navigator.setAppBadge(count).catch(() => {});
    else navigator.clearAppBadge().catch(() => {});
  }

  function clearPlatformBadge() {
    if (!P.supportsBadge()) return;
    navigator.clearAppBadge().catch(() => {});
  }

  function shouldShowNotifyHint() {
    if (document.querySelector('.auth-login-page')) return false;
    if (P.isStandalone()) return false;
    try {
      if (localStorage.getItem(STORAGE_KEYS.NOTIFY_HINT_SHOWN) === '1') return false;
      if (localStorage.getItem(STORAGE_KEYS.INSTALL_ACCEPTED) === '1') return false;
    } catch {}
    return true;
  }

  function showNotifyHint(options) {
    const opts = Object.assign({
      container: 'body',
      message: 'برای دریافت نوتیفیکیشن در این مرورگر لطفا سواَپین را از منوی مرورگر به صفحه اصلی خود اضافه کنید',
      dismissLabel: 'باشه',
    }, options || {});

    if (!shouldShowNotifyHint()) return null;
    if (document.querySelector('.pwa-notify-hint')) return null;

    const banner = document.createElement('div');
    banner.className = 'pwa-notify-hint';
    banner.setAttribute('role', 'dialog');
    banner.setAttribute('aria-live', 'polite');
    banner.innerHTML = `
      <div class="pwa-install-banner__inner">
        <img src="${appUrl}/src/img/fav_icon/web-app-manifest-192x192.png" alt="" aria-hidden="true" class="pwa-install-banner__icon">
        <div class="pwa-install-banner__body">
          <p class="pwa-install-banner__text">${opts.message}</p>
        </div>
        <div class="pwa-install-banner__actions">
          <button type="button" class="btn btn-accent btn-sm pwa-notify-hint__close">${opts.dismissLabel}</button>
        </div>
      </div>
    `;
    document.querySelector(opts.container)?.appendChild(banner);

    const close = () => {
      try { localStorage.setItem(STORAGE_KEYS.NOTIFY_HINT_SHOWN, '1'); } catch {}
      banner.remove();
      emit('notify-hint:dismissed', {});
    };
    banner.querySelector('.pwa-notify-hint__close').addEventListener('click', close);
    emit('notify-hint:shown', {});
    return { element: banner, close };
  }

  function autoShowNotifyHint(options) {
    return setTimeout(() => {
      if (shouldShowNotifyHint()) showNotifyHint(options);
    }, NOTIFY_HINT_DELAY_MS);
  }

  const listeners = new Map();
  function on(event, handler) {
    if (!listeners.has(event)) listeners.set(event, new Set());
    listeners.get(event).add(handler);
    return () => listeners.get(event)?.delete(handler);
  }
  function emit(event, payload) {
    const set = listeners.get(event);
    if (!set) return;
    set.forEach((fn) => {
      try { fn(payload); } catch (err) { console.warn('[PWA] listener error', event, err); }
    });
  }

  function init() {
    ensureManifest();
    captureBeforeInstallPrompt();
    registerServiceWorker();
    autoShowNotifyHint();
    emit('core:init-done', { platform: P.getPlatform() });
  }

  global.SwaapinPWA = Object.freeze({
    init,
    on,
    emit,
    getAppUrl,
    getSwUrl,
    getManifestUrl,
    registerServiceWorker,
    ensureManifest,
    canShowInstallBanner,
    showInstallPrompt,
    dismissInstallBanner,
    applyPlatformBadge,
    clearPlatformBadge,
    showNotifyHint,
    autoShowNotifyHint,
    STORAGE_KEYS,
    _platform: P,
  });
})(typeof window !== 'undefined' ? window : this);
