importScripts('/sw-core.js');

(function () {
  'use strict';

  const CACHE_NAME = 'swaapin-cache-android-v2';
  const EXTRA_PRECACHE = [
    '/src/js/pwa/pwa-android.js',
    '/src/img/fav_icon/site-android.webmanifest',
  ];

  self.SwaapinSWCore.registerCoreLifecycle(CACHE_NAME, {
    extraPrecacheUrls: EXTRA_PRECACHE,

    onInstall: function (cacheName, event) {
      console.debug('[SW-Android] installing cache=', cacheName);
    },

    onActivate: function (cacheName, event) {
      console.debug('[SW-Android] activated cache=', cacheName);
    },

    onMessage: function (event, cacheName) {
      if (event.data?.type === 'ANDROID_BADGE') {
        // reserved for future badge sync
      }
    },
  });
})();
