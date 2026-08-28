# Mera Musafir — Production Provisioning Runbook (Phase 13)

**Free-tier stack** — zero monthly cost until you have revenue, then transition
to paid by re-running these steps on a bigger box + swapping DNS (the configs
are host-agnostic, so nothing else changes).

- **Backend** (Laravel API + Reverb WebSockets + MySQL + Redis) → **Oracle Cloud
  "Always Free" ARM VM**, behind Nginx + Let's Encrypt, with Supervisor daemons.
- **Frontend** (Quasar PWA) → **Cloudflare Pages** (free, CDN, free SSL).
- **Hostname** → free **DuckDNS** subdomain for the API; free `*.pages.dev` for
  the app. Buy `meramusafir.pk` later and swap it in.
- **CI/CD** → GitHub Actions (push `main` → test → SSH-deploy the API; Cloudflare
  Pages auto-builds the frontend).

All config files live in this repo (`deploy/`, `.github/`,
`*.env.production.example`, `frontend/public/_redirects`). You fill in real
values and run commands.

> `$` = your machine · `#` = on the VM (sudo). Replace the example hostnames
> (`meramusafir-api.duckdns.org`, `mera-musafir.pages.dev`) with your own.

---

## 0. Accounts (all free)

- [ ] **Oracle Cloud** account — needs a credit card for identity verification
      only; **Always Free** resources are never charged. (Pick a home region
      near you; ARM "Always Free" capacity is sometimes scarce in busy regions —
      retry or choose another region if creation fails.)
- [ ] **Cloudflare** account (for Pages).
- [ ] **DuckDNS** — log in with GitHub/Google, no card.
- [ ] **GitHub** repo access (for Actions secrets). *(Repo is already pushed.)*
- [ ] (Optional) **UptimeRobot** + **Sentry** free tiers.

---

## 1. Create the Oracle "Always Free" VM

- [ ] Oracle Cloud → **Compute → Instances → Create Instance**.
- [ ] **Image:** Canonical **Ubuntu 24.04** (aarch64/ARM).
- [ ] **Shape:** **VM.Standard.A1.Flex** (Ampere ARM) — **2 OCPU / 12 GB RAM**
      (well within Always Free: 4 OCPU / 24 GB total).
- [ ] Add your **SSH public key**.
- [ ] **Networking:** let it create a VCN + public subnet, **assign a public
      IPv4**. After creation, **reserve** the public IP (Networking → reserved
      public IPs) so it never changes → call it `VM_IP`.

### 1a. Open the firewall — BOTH layers (the classic Oracle gotcha)

Oracle blocks ports in **two** places; you must open both or nothing is
reachable.

**(A) VCN Security List** (cloud firewall) → Networking → your VCN → the public
subnet's Security List → **Add Ingress Rules**:

| Source CIDR | Protocol | Dest port |
|-------------|----------|-----------|
| `0.0.0.0/0` | TCP | `80` |
| `0.0.0.0/0` | TCP | `443` |

(22 is already allowed. 8080 stays internal — Nginx proxies it.)

**(B) The VM's own iptables** — Oracle's Ubuntu image ships a restrictive
`iptables` that blocks 80/443 even after (A). SSH in and switch to ufw:

```bash
$ ssh ubuntu@VM_IP
# sudo apt update && sudo apt install -y ufw
# sudo ufw allow OpenSSH && sudo ufw allow 80,443/tcp
# sudo ufw --force enable
# sudo iptables -F && sudo netfilter-persistent save   # clear the stock rules
```

## 2. DuckDNS hostname

- [ ] duckdns.org → create a subdomain, e.g. **`meramusafir-api`** → set its IP
      to `VM_IP`. Note the **token**.
- [ ] Your API is now `http://meramusafir-api.duckdns.org` (HTTPS after step 9).
- [ ] Keep it pointed even if the IP ever changes — on the VM, a tiny updater:
      ```bash
      # (crontab -l 2>/dev/null; echo '*/5 * * * * curl -s "https://www.duckdns.org/update?domains=meramusafir-api&token=YOUR_TOKEN&ip="') | crontab -
      ```

## 3. Install the stack (on the VM, ARM64)

```bash
# sudo add-apt-repository ppa:ondrej/php -y && sudo apt update
# sudo apt install -y php8.3-fpm php8.3-cli php8.3-mysql php8.3-redis \
#   php8.3-mbstring php8.3-xml php8.3-bcmath php8.3-curl php8.3-gd php8.3-zip \
#   nginx mysql-server redis-server supervisor git unzip \
#   certbot python3-certbot-nginx
# curl -sS https://getcomposer.org/installer | php && sudo mv composer.phar /usr/local/bin/composer
```

> Everything above has native ARM64 builds — no architecture gotchas. Node is
> **not** needed on the VM (Cloudflare builds the frontend).

## 4. MySQL database + user

```bash
# sudo mysql
#   CREATE DATABASE mera_musafir CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
#   CREATE USER 'mera'@'127.0.0.1' IDENTIFIED BY 'STRONG_DB_PASSWORD';
#   GRANT ALL PRIVILEGES ON mera_musafir.* TO 'mera'@'127.0.0.1';
#   FLUSH PRIVILEGES; EXIT;
```

## 5. Clone the repo

```bash
# sudo mkdir -p /var/www/mera-musafir && sudo chown -R ubuntu:www-data /var/www/mera-musafir
# git clone https://github.com/AmmarRiaz123/Mera-Musafir-v.git /var/www/mera-musafir
# cd /var/www/mera-musafir/backend && composer install --no-dev --optimize-autoloader
```

For unattended CI deploys, add a read-only **GitHub Deploy Key** and clone via
SSH (or keep HTTPS with a fine-grained PAT).

## 6. Backend environment

```bash
# cd /var/www/mera-musafir/backend
# cp .env.production.example .env
# nano .env       # fill REPLACE_ values; set the hostnames below
# php artisan key:generate
# php artisan migrate --force
# php artisan db:seed --class=DatabaseSeeder --force   # roles + admin + 49 destinations
# php artisan storage:link
# php artisan config:cache route:cache view:cache event:cache
# sudo chown -R ubuntu:www-data storage bootstrap/cache && sudo chmod -R ug+rwx storage bootstrap/cache
```

Set these in `.env` for the free stack:
```
APP_URL=https://meramusafir-api.duckdns.org
FRONTEND_URL=https://mera-musafir.pages.dev
REVERB_HOST=meramusafir-api.duckdns.org
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_APP_KEY=mmprodkey7x2p9q4z      # already set in Cloudflare Pages — keep it
REVERB_APP_SECRET=<invent a strong value>
```
- [ ] Set **`ADMIN_PASSWORD`** before seeding. `DatabaseSeeder` reads it for the
      `admin@meramusafir.com` account; if it's blank the seeder generates a
      strong password and prints it **once** — capture it or you'll be
      re-seeding.
- [ ] **Do NOT** run `TestDataSeeder` — it's the only demo seeder that isn't
      wired into `DatabaseSeeder`, and it would add fake trips to production.

> `DatabaseSeeder` is environment-aware: under `APP_ENV=production` it seeds
> only roles, the operator account and the 49 destinations, and skips the demo
> travellers, the two sample agencies and the seeded posts. It prints a line
> confirming it skipped them — if you don't see that line, `APP_ENV` isn't
> `production` and you are about to publish fake agencies.

## 7. Nginx

The committed conf is written for `api.meramusafir.pk`; for the free host, swap
the two `server_name` lines and the `root` path stays the same:

```bash
# sudo cp /var/www/mera-musafir/deploy/nginx/api.meramusafir.pk.conf \
#         /etc/nginx/sites-available/mera-api
# sudo sed -i 's/api\.meramusafir\.pk/meramusafir-api.duckdns.org/g' /etc/nginx/sites-available/mera-api
# sudo ln -s /etc/nginx/sites-available/mera-api /etc/nginx/sites-enabled/
# sudo rm -f /etc/nginx/sites-enabled/default
# sudo nginx -t && sudo systemctl reload nginx
```

## 8. SSL (Let's Encrypt — free)

```bash
# sudo certbot --nginx -d meramusafir-api.duckdns.org
```

## 9. Supervisor daemons (Reverb + queue)

```bash
# sudo mkdir -p /var/log/mera-musafir && sudo chown www-data:www-data /var/log/mera-musafir
# sudo cp /var/www/mera-musafir/deploy/supervisor/reverb.conf /etc/supervisor/conf.d/mera-reverb.conf
# sudo cp /var/www/mera-musafir/deploy/supervisor/queue.conf  /etc/supervisor/conf.d/mera-queue.conf
# sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl status
```

### 9a. The scheduler cron (don't skip this)

Laravel's scheduler needs one cron entry to drive it. Without it,
`bookings:expire` never runs, and a package nobody happens to browse keeps
holding seats for approved bookings that were never paid for — it can "sell
out" at a number nobody can explain.

```bash
# (crontab -l 2>/dev/null; echo '* * * * * cd /var/www/mera-musafir/backend && php artisan schedule:run >> /dev/null 2>&1') | crontab -
```

Confirm it's registered: `php artisan schedule:list` should show
`bookings:expire` running hourly.

### 9b. Web Push keys

```bash
# cd /var/www/mera-musafir/backend && php artisan webpush:vapid
```

Put the two keys in `.env` (`VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY`), then
re-run `php artisan config:cache`. Generate them **once** — rotating orphans
every device that has already subscribed. Delivery rides the queue worker from
step 9, so if `mera-queue` isn't running, notifications reach the bell but never
a closed phone. Full detail: `deploy/MOBILE.md`.

## 10. Smoke-test

```bash
$ curl -i https://meramusafir-api.duckdns.org/up                       # → 200
$ curl -s https://meramusafir-api.duckdns.org/api/v1/agencies | head   # → JSON
```

## 11. Frontend on Cloudflare Pages

- [ ] Cloudflare dashboard → **Workers & Pages → Create → Pages → Connect to
      Git** → pick the repo.
- [ ] **Build settings:**
      - Framework preset: **None**
      - Build command: **`quasar build -m pwa`**
      - Build output directory: **`dist/pwa`**
      - **Root directory (Advanced):** `frontend`
- [ ] **Environment variables** (Production) — from
      `frontend/.env.production.example`:
      ```
      VITE_API_URL=https://meramusafir-api.duckdns.org
      VITE_REVERB_APP_KEY=<same as backend REVERB_APP_KEY>
      VITE_REVERB_HOST=meramusafir-api.duckdns.org
      VITE_REVERB_PORT=443
      VITE_REVERB_SCHEME=wss
      ```
- [ ] Deploy → the app is live at `https://mera-musafir.pages.dev`
      (rename the project to control the subdomain). SPA routing is handled by
      the committed `frontend/public/_redirects`.

## 12. GitHub Actions secrets (auto-deploy the API)

Repo → Settings → Secrets and variables → Actions:

| Secret | Value |
|--------|-------|
| `SSH_HOST` | `VM_IP` |
| `SSH_USER` | `ubuntu` |
| `SSH_KEY`  | private key matching the VM's `~ubuntu/.ssh/authorized_keys` |
| `SSH_PORT` | `22` (optional) |

- [ ] Give `ubuntu` passwordless sudo (via `visudo`) for the exact
      `supervisorctl restart` / `systemctl reload php8.3-fpm` lines in
      `deploy/deploy.sh`, so unattended deploys work.
- [ ] Push to `main` → watch **Actions → Deploy** run tests, SSH in, deploy.
      Cloudflare Pages rebuilds the frontend on the same push.

## 13. CORS

Set `CORS_ALLOWED_ORIGINS` in `.env` to your Pages URL (comma-separated if you
have more than one origin). Unset, it defaults to `*`, which works but answers
every site on the internet. Auth is Bearer-token only with no cookies, so this
is defence in depth rather than a hole — but there's no reason to leave it open.

## 14. Monitoring (optional, free)

- [ ] **UptimeRobot:** monitor `/up` on the API and the Pages URL.
- [ ] **Sentry:** `composer require sentry/sentry-laravel`, set
      `SENTRY_LARAVEL_DSN` in `.env`.

---

## Go-live checklist

- [ ] Pages URL loads; register + login works.
- [ ] Real-time works (open a DM in two browsers → live delivery) — proves
      Reverb/wss through Nginx and that both Oracle firewalls are open.
- [ ] Image upload displays (proves `storage:link` + Nginx `/storage`).
- [ ] `APP_DEBUG=false`; no stack traces leak.
- [ ] Admin password is yours, not the generated one you forgot to write down.
- [ ] **No fake data live:** `/#/agencies` shows no "Hunza Explorers" or
      "Karakoram Adventures", and no `test1@test.com`-style accounts exist.
- [ ] `crontab -l` shows the `schedule:run` line, and `php artisan schedule:list`
      shows `bookings:expire`.
- [ ] `CORS_ALLOWED_ORIGINS` is set to the Pages origin.
- [ ] Kill Reverb for a moment and confirm the app still works (posting, joining,
      booking all succeed; only live delivery degrades to the 45s poll). This is
      what Phase 12 fixed — worth proving on the real box.
- [ ] `systemctl status certbot.timer` active (auto-renew).
- [ ] Push to `main` deploys end-to-end, no manual steps.

## Transition to paid later (when you have revenue)

Because every config is host-agnostic, moving to a paid box is mechanical:
1. Buy `meramusafir.pk` (PKNIC) and a droplet (DigitalOcean/Hetzner).
2. Re-run steps 3–10 on the new box.
3. Repoint DNS: `api.meramusafir.pk` → new IP; add `app.meramusafir.pk` as a
   custom domain in Cloudflare Pages.
4. Update the two `.env` files' hostnames + the GitHub `SSH_HOST` secret + the
   Pages env vars. Done — no code changes.

## Known launch gaps (product, not infra)

- **Payments** expose only "Test payment" — real JazzCash / EasyPaisa / Stripe
  need merchant credentials before taking money.
- **GIF / Music** need free Giphy / Jamendo keys.
- **Uploads** are on the VM's local disk (fine free-tier; move to Cloudflare R2 —
  also has a free tier — via the `AWS_*` block when you scale).

## Troubleshooting

- **Nothing reachable on 80/443:** you opened only one of the two Oracle
  firewalls (step 1a) — check the VCN Security List **and** `ufw status` /
  iptables on the VM.
- **WebSockets not live:** `supervisorctl status` shows `mera-reverb` RUNNING;
  the Nginx `/(app|apps)/` proxy block is present; frontend `VITE_REVERB_*`
  match backend `REVERB_*`.
- **500 on every request:** `config:cache` ran before `.env` was filled →
  `php artisan config:clear` then re-cache.
