# Mera Musafir — Mobile

How this app reaches a phone, why it's done this way, and what to do when you
want it in the Play Store.

---

## The shape of it

There is one codebase. It is served three ways, in ascending order of cost:

| Rung | What it is | Cost | Status |
|---|---|---|---|
| **1. PWA** | The Quasar build with a manifest and a service worker. Installable from the browser, runs full-screen, works offline, receives push. | £0 | **Done** |
| **2. TWA** | The same PWA, wrapped as a Play Store `.aab`. Chrome renders it; there is no second codebase. | $25 once, an afternoon | Ready — steps below |
| **3. Capacitor** | A real native shell around the same `src/`. | Days + per-release store review | Not done, deliberately |

Rung 3 is deferred on purpose. It buys nothing this app needs today, and it
would cost real work on the revenue path: `CheckoutPage.vue` hands the browser
to JazzCash's hosted page with `window.location.href`, which is free in a TWA
and needs an in-app browser plus a deep-link return under Capacitor. Because
Quasar's Capacitor mode reuses `src/` unchanged, deferring costs nothing later.

Switch to Capacitor when one of these is true, not before:

1. iOS matters (web push on iOS needs a home-screen install and is unreliable).
2. The SOS feature from the master plan becomes real — background location is
   not something a web app can do.
3. Users report missed notifications that Web Push can't explain.

---

## Notifications

Three delivery channels, all fed by the single `NotificationService::push()`:

| Channel | Reaches | Needs |
|---|---|---|
| Reverb socket | An open app, instantly | `reverb:start` running |
| 45-second poll | An open app, always | nothing |
| **Web Push** | **A closed app, on the lock screen** | VAPID keys + a queue worker |

Web Push is what makes the difference between an install people keep and one
they forget. It works in the browser PWA and identically inside a TWA.

### Turning it on

```bash
cd backend
php artisan webpush:vapid          # run ONCE, ever
```

Put the two keys in `.env`:

```
VAPID_SUBJECT=mailto:hello@meramusafir.pk
VAPID_PUBLIC_KEY=...
VAPID_PRIVATE_KEY=...
```

Nothing goes in the frontend build — the app fetches the public key from
`GET /api/v1/push/key` at runtime, so keys can change without a rebuild.

**Never rotate these casually.** Every device that has subscribed holds a
subscription signed against the old key; rotating orphans all of them and every
user has to re-enable notifications.

**A queue worker must be running.** Delivery is a queued job (`SendPushNotification`)
so a slow push service can't add latency to a booking. Production runs one under
supervisor already (`deploy/supervisor/queue.conf`). Locally:

```bash
php artisan queue:work
```

Without a worker, notifications still appear in the bell — they just never reach
a closed phone.

### How a user turns it on

Profile → Privacy Settings → **Notifications on this device**. It is per-device
on purpose: someone may want alerts on their phone but not on a shared desktop.
The prompt only ever fires from that toggle — never on page load, because a
permission prompt a user dismisses is one Chrome won't let you ask for again.

---

## Shipping the TWA

### 1. Register the Play account as an *organisation*

New **personal** developer accounts must run a closed test with 12 testers
opted in for 14 continuous days before production access is granted.
Organisation accounts are exempt. If you're registering the business anyway for
the JazzCash merchant account, use it here.

*(Play policies move — confirm before you pay the $25.)*

### 2. Generate the wrapper

```bash
npm install -g @bubblewrap/cli
bubblewrap init --manifest=https://mera-musafir.pages.dev/manifest.json
bubblewrap build
```

Answer the prompts with:

- **Package name:** `pk.meramusafir.app` (must match `assetlinks.json`)
- **Host:** your Pages domain
- **Start URL:** `/#/`

`bubblewrap build` produces `app-release-bundle.aab` and a signing key. **Back
that key up somewhere you won't lose it** — losing it means you can never update
the listing and have to publish a new app.

### 3. Prove you own the site

Print your signing fingerprint:

```bash
keytool -list -v -keystore android.keystore -alias android | grep SHA256
```

Put it in `frontend/public/.well-known/assetlinks.json`, replacing
`REPLACE_WITH_YOUR_SHA256_SIGNING_FINGERPRINT`, then redeploy the frontend.
Verify it's live:

```bash
curl https://mera-musafir.pages.dev/.well-known/assetlinks.json
```

Without this, the app opens with a browser URL bar across the top and looks like
a website in a box — which is the one thing a TWA must not look like.

### 4. Upload

Play Console → new app → upload the `.aab`. You'll also need a privacy policy
URL and the Data Safety form completed (declare: account data, messages,
photos, approximate location if you add it).

---

## The Play Billing question

Worth understanding **before** you list, because it applies to a TWA exactly as
it does to a native app.

- **Booking payments are fine.** Travel is a service consumed in the real world,
  which Google exempts from Play Billing. JazzCash stays as-is.
- **Agency tier subscriptions are the grey area.** PKR 2,999/mo unlocking
  in-app features (analytics, more package posts) reads as digital content, and
  Google can claim a cut of it.

The standard mitigation is what Spotify and Netflix do: don't expose the upgrade
flow inside the Android app. Agencies subscribe on the web. In practice that
means hiding the "Plan & billing" upgrade CTA when the app is running inside the
TWA — detectable via `document.referrer.startsWith('android-app://')`.

Not implemented, because it shouldn't be until you've decided to list.

---

## Checklist before you publish

- [ ] `php artisan webpush:vapid` run, keys in production `.env`
- [ ] Queue worker running (`supervisorctl status mera-queue`)
- [ ] Push tested on a real Android phone with the app **closed**
- [ ] `assetlinks.json` live with the real fingerprint, and the URL bar is gone
- [ ] Signing keystore backed up somewhere you'd still have it in a year
- [ ] Privacy policy URL live
- [ ] Decided what to do about agency subscriptions in-app
