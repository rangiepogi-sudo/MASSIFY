'use strict';
const CACHE_NAME = 'massify-offline-v5';
const APP_SHELL = [
  './offline-scan.html',
  './offline-card.html',
  './assets/offline-scan.css',
  './assets/offline-scan.js',
  './assets/vendor/html5-qrcode.min.js',
  './assets/offline-card.js',
  './assets/massify-logo.svg',
  './manifest.webmanifest'
];
self.addEventListener('install', event => {
  event.waitUntil(caches.open(CACHE_NAME).then(cache => cache.addAll(APP_SHELL)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', event => {
  event.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(key => key.startsWith('massify-offline-') && key !== CACHE_NAME).map(key => caches.delete(key)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', event => {
  const request = event.request;
  if (request.method !== 'GET' || new URL(request.url).origin !== self.location.origin) return;
  const url = new URL(request.url);
  if (url.pathname.endsWith('/offline-scan.html') || url.pathname.endsWith('/offline-card.html') || /\/assets\/(offline-scan\.(css|js)|offline-card\.js|vendor\/html5-qrcode\.min\.js)$/.test(url.pathname) || url.pathname.endsWith('/manifest.webmanifest') || url.pathname.endsWith('/assets/massify-logo.svg')) {
    event.respondWith(caches.match(request).then(cached => cached || fetch(request).then(response => {
      if (response.ok) caches.open(CACHE_NAME).then(cache => cache.put(request, response.clone()));
      return response;
    })));
  }
});
