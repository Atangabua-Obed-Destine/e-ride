/*
 * The partner app's service worker (posinnova's sw-staff.js). Pages always come from the network;
 * only when the network is gone does the partner see the offline page. No partner data is kept.
 */
var CACHE = 'eride-partner-v4';
var OFFLINE = '/partner-offline.html'; // fetched fresh at install, never the browser's older copy

self.addEventListener('install', function (event) {
    event.waitUntil(caches.open(CACHE).then(function (cache) { return cache.add(new Request(OFFLINE, {cache: 'reload'})); }).then(function () { return self.skipWaiting(); }));
});

self.addEventListener('activate', function (event) {
    event.waitUntil(caches.keys().then(function (keys) {
        return Promise.all(keys.filter(function (k) { return k !== CACHE; }).map(function (k) { return caches.delete(k); }));
    }).then(function () { return self.clients.claim(); }));
});

self.addEventListener('fetch', function (event) {
    if (event.request.mode !== 'navigate') {
        return;
    }
    event.respondWith(fetch(event.request).catch(function () {
        return caches.match(OFFLINE);
    }));
});
