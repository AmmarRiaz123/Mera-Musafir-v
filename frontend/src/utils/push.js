import { api } from 'src/boot/axios'

/**
 * Web Push subscription handling.
 *
 * The socket and the 45-second poll both need the app open. This is the only
 * channel that reaches a phone with the app closed, which for a travel app is
 * the difference between a live account and a dead install.
 *
 * Everything here fails soft: push is an enhancement on top of notifications
 * that are already in the bell, so a browser that can't do it, a user who says
 * no, or a server without VAPID keys should all be quiet non-events.
 */

/** VAPID keys travel as base64url; PushManager wants raw bytes. */
function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4)
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/')
  const raw = window.atob(base64)

  return Uint8Array.from([...raw].map((c) => c.charCodeAt(0)))
}

export function isPushSupported() {
  return (
    'serviceWorker' in navigator &&
    'PushManager' in window &&
    'Notification' in window
  )
}

export function permissionState() {
  return isPushSupported() ? Notification.permission : 'unsupported'
}

/** Whether the server has VAPID configured, and the public key if so. */
export async function fetchPushConfig() {
  try {
    const { data } = await api.get('/api/v1/push/key')
    return data.data
  } catch {
    return { enabled: false, public_key: null }
  }
}

async function readyRegistration() {
  // In dev the worker is registered by register-service-worker.js; ready
  // resolves once it's actually controlling the page.
  return navigator.serviceWorker.ready
}

export async function currentSubscription() {
  if (!isPushSupported()) return null

  try {
    const registration = await readyRegistration()
    return await registration.pushManager.getSubscription()
  } catch {
    return null
  }
}

/**
 * Ask for permission (if not already answered), subscribe, and register the
 * device with the API. Returns true only if the device will now receive pushes.
 *
 * Call this from a real user gesture — a browser will refuse, and Chrome will
 * hold it against the origin, if you prompt on page load.
 */
export async function enablePush() {
  if (!isPushSupported()) return false

  const config = await fetchPushConfig()
  if (!config.enabled || !config.public_key) return false

  // A denied permission cannot be re-prompted; the user has to change it in
  // browser settings, so don't pretend otherwise.
  if (Notification.permission === 'denied') return false

  if (Notification.permission !== 'granted') {
    const result = await Notification.requestPermission()
    if (result !== 'granted') return false
  }

  try {
    const registration = await readyRegistration()

    const subscription =
      (await registration.pushManager.getSubscription()) ||
      (await registration.pushManager.subscribe({
        // Chrome requires this to be true, and it's the honest setting: every
        // push we send shows a notification.
        userVisibleOnly: true,
        applicationServerKey: urlBase64ToUint8Array(config.public_key),
      }))

    const raw = subscription.toJSON()

    await api.post('/api/v1/push/subscriptions', {
      endpoint: raw.endpoint,
      keys: raw.keys,
    })

    return true
  } catch (error) {
    console.warn('Push subscription failed', error)
    return false
  }
}

/** Unsubscribe this device, both locally and on the server. */
export async function disablePush() {
  const subscription = await currentSubscription()
  if (!subscription) return true

  try {
    await api.delete('/api/v1/push/subscriptions', {
      data: { endpoint: subscription.endpoint },
    })
  } catch {
    // Even if the server call fails, still unsubscribe locally — the user
    // asked for it to stop, and the server prunes dead endpoints anyway.
  }

  try {
    await subscription.unsubscribe()
  } catch {
    return false
  }

  return true
}

/**
 * Re-register a device that already granted permission.
 *
 * Push subscriptions can be rotated by the browser, and our row is keyed on the
 * endpoint — so on every sign-in we quietly re-post the current one rather than
 * waiting for the user to notice notifications stopped.
 */
export async function syncPushSubscription() {
  if (!isPushSupported() || Notification.permission !== 'granted') return

  const subscription = await currentSubscription()
  if (!subscription) return

  const raw = subscription.toJSON()

  try {
    await api.post('/api/v1/push/subscriptions', {
      endpoint: raw.endpoint,
      keys: raw.keys,
    })
  } catch {
    // Quiet: the bell and the poll still work.
  }
}
