/*
 * The service worker.
 *
 * Picked up only because quasar.config.js > pwa > workboxMode is
 * "InjectManifest". Two jobs: Workbox precaching (the offline shell), and Web
 * Push — the only channel that reaches a phone with the app closed.
 */

import { clientsClaim } from 'workbox-core'
import { precacheAndRoute, cleanupOutdatedCaches, createHandlerBoundToURL } from 'workbox-precaching'
import { registerRoute, NavigationRoute } from 'workbox-routing'

self.skipWaiting()
clientsClaim()

// Use with precache injection
precacheAndRoute(self.__WB_MANIFEST)

cleanupOutdatedCaches()

// Non-SSR fallbacks to index.html
// Production SSR fallbacks to offline.html (except for dev)
if (process.env.PROD) {
  registerRoute(
    new NavigationRoute(
      createHandlerBoundToURL(process.env.PWA_FALLBACK_HTML),
      { denylist: [new RegExp(process.env.PWA_SERVICE_WORKER_REGEX), /workbox-(.)*\.js$/] }
    )
  )
}

/* ── Web Push ─────────────────────────────────────────────────────────── */

// The app is hash-routed, so every deep link is '/#/…'.
const APP_URL = (path) => new URL(`/#${path || '/'}`, self.location.origin).href

// Matches the badge colours the bell uses, so a pushed notification and the
// in-app one for the same event look like the same thing.
const ICON = '/icons/icon-192x192.png'
const BADGE = '/icons/icon-128x128.png'

self.addEventListener('push', (event) => {
  if (!event.data) return

  let payload
  try {
    payload = event.data.json()
  } catch {
    // A push with a non-JSON body isn't ours; show nothing rather than a
    // notification full of raw text.
    return
  }

  const title = payload.title || 'Mera Musafir'

  event.waitUntil(
    self.registration.showNotification(title, {
      body: payload.body || '',
      icon: payload.icon || ICON,
      badge: BADGE,
      // Collapse repeats of the same conversation or post into one entry
      // rather than stacking a row per message.
      tag: payload.category || 'general',
      renotify: true,
      timestamp: Date.now(),
      data: {
        link: payload.link || '/',
        id: payload.id || null,
      },
    }),
  )
})

self.addEventListener('notificationclick', (event) => {
  event.notification.close()

  const target = APP_URL(event.notification.data?.link)

  // Focus an open tab if there is one and route it, rather than opening a
  // second copy of the app on top of the one they already had.
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
      for (const client of clientList) {
        if (client.url.startsWith(self.location.origin) && 'focus' in client) {
          client.navigate(target)
          return client.focus()
        }
      }

      return self.clients.openWindow(target)
    }),
  )
})
