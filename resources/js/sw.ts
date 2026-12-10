/// <reference lib="webworker" />
import { ExpirationPlugin } from 'workbox-expiration';
import {
    cleanupOutdatedCaches,
    matchPrecache,
    precacheAndRoute,
} from 'workbox-precaching';
import { registerRoute } from 'workbox-routing';
import { CacheFirst, NetworkOnly } from 'workbox-strategies';
import {
    LAUNCH_URL,
    handleLaunch,
    isLaunchNavigation,
} from './pwa/launchScreen';

declare const self: ServiceWorkerGlobalScope;

const OFFLINE_HTML = `<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#7c3aed">
<title>Offline - InvoiceInk</title>
<style>body{margin:0;min-height:100vh;display:grid;place-items:center;font:16px system-ui,sans-serif;background:#f3f4f6;color:#111827;text-align:center;padding:24px}
@media(prefers-color-scheme:dark){body{background:#030712;color:#f3f4f6}}
button{margin-top:16px;padding:10px 20px;border:0;border-radius:8px;background:#7c3aed;color:#fff;font:inherit;font-weight:600}</style></head>
<body><div><h1>You're offline</h1><p>InvoiceInk needs a connection to load your invoices.</p>
<button onclick="location.reload()">Try again</button></div></body></html>`;

const offlineResponse = () =>
    new Response(OFFLINE_HTML, {
        headers: { 'Content-Type': 'text/html; charset=utf-8' },
    });

// The entry bundle and the launch screen (see below) are precached by
// vite-plugin-pwa at build time; the other
// (content-hashed, immutable) build chunks are cached the first time they load.
// Pages and data are never cached (invoices must not be stale): they always
// hit the network, and a failed navigation falls back to a small offline page.
precacheAndRoute(self.__WB_MANIFEST);
cleanupOutdatedCaches();
registerRoute(
    ({ url }) =>
        url.origin === self.location.origin &&
        url.pathname.startsWith('/build/assets/'),
    new CacheFirst({
        cacheName: 'build-assets',
        // Every deploy renames every chunk, so without a cap old builds pile up.
        plugins: [
            new ExpirationPlugin({
                maxEntries: 120,
                maxAgeSeconds: 30 * 24 * 60 * 60,
                purgeOnQuotaError: true,
            }),
        ],
    }),
);
// Launching the installed app is the one navigation that can land on a server
// that is still starting up (about eight seconds when it has scaled to zero),
// and it would otherwise open on an empty window. This route has to come before
// the general navigation one: Workbox uses the first that matches.
registerRoute(
    ({ request, url }) => isLaunchNavigation(request, url),
    ({ event, request }) =>
        handleLaunch({
            // The preload is the request the browser already started; fetching again would send two.
            network: async () =>
                (await (event as FetchEvent).preloadResponse) ?? fetch(request),
            launchScreen: async () => matchPrecache(LAUNCH_URL),
            offline: offlineResponse,
            keepAlive: (work) => event.waitUntil(work),
        }),
);
registerRoute(
    ({ request }) => request.mode === 'navigate',
    new NetworkOnly({
        plugins: [{ handlerDidError: async () => offlineResponse() }],
    }),
);

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) =>
    event.waitUntil(
        Promise.all([
            self.clients.claim(),
            // Page loads start fetching while the worker boots, not after.
            self.registration.navigationPreload?.enable(),
        ]),
    ),
);
