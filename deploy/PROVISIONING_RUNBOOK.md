# Mera Musafir — Production Provisioning Runbook (Phase 13)

Follow this top to bottom the first time. It stands up:

- **Backend** (Laravel API + Reverb WebSockets) on a **DigitalOcean droplet** at
  `api.meramusafir.pk`, behind Nginx + Let's Encrypt, with Supervisor daemons.
- **Frontend** (Quasar PWA) on **Vercel** at `app.meramusafir.pk`.
- **CI/CD** via GitHub Actions — push to `main` runs tests then deploys the API;
  Vercel auto-deploys the frontend.

All the config files referenced live in this repo (`deploy/`, `.github/`,
`*.env.production.example`, `frontend/vercel.json`). You only fill in real
values and run commands.

> Replace `meramusafir.pk` throughout if you use a different domain.
> Commands prefixed `$` run on your machine; `#` run on the server as root/sudo.

---

## 0. Accounts you need first

- [ ] Domain registered — `meramusafir.pk` on **PKNIC** (or any registrar).
- [ ] **DigitalOcean** account (or Hetzner — steps are identical).
- [ ] **Vercel** account, connected to your GitHub.
- [ ] **GitHub** repo access (to add Actions secrets).
- [ ] (Optional) **Sentry** + **UptimeRobot** accounts (free tiers).

---

## 1. Create the droplet

- [ ] DigitalOcean → Create Droplet → **Ubuntu 24.04 LTS**, **4 GB / 2 vCPU**
      (~$24/mo), a region near Pakistan (Bangalore/Singapore), add your **SSH
      key**.
- [ ] Note the public IP → call it `SERVER_IP`.

## 2. DNS records (at your registrar / DigitalOcean DNS)

| Type | Host | Value |
|------|------|-------|
| A    | `api` | `SERVER_IP` |
| A    | `app` | `76.76.21.21` *(Vercel — it shows the exact value when you add the domain in step 9)* |

- [ ] `api.meramusafir.pk` → droplet IP.
- [ ] `app.meramusafir.pk` → set when Vercel gives you the target in step 9.
- [ ] Wait for DNS to propagate (`dig api.meramusafir.pk` returns `SERVER_IP`).

## 3. Harden the server

```bash
# from your machine
$ ssh root@SERVER_IP

# create a deploy user with sudo
# adduser deploy && usermod -aG sudo deploy
# rsync SSH key so you can log in as deploy:
# rsync --archive --chown=deploy:deploy ~/.ssh /home/deploy/

# firewall
# ufw allow OpenSSH && ufw allow 'Nginx Full' && ufw enable
```

From here, log in as `deploy` and use `sudo`.

## 4. Install the stack

```bash
# add PHP 8.3 repo
# sudo add-apt-repository ppa:ondrej/php -y && sudo apt update

# PHP + extensions, web/db/cache/tooling
# sudo apt install -y php8.3-fpm php8.3-cli php8.3-mysql php8.3-redis \
#   php8.3-mbstring php8.3-xml php8.3-bcmath php8.3-curl php8.3-gd php8.3-zip \
#   nginx mysql-server redis-server supervisor git unzip certbot python3-certbot-nginx

# Composer
# curl -sS https://getcomposer.org/installer | php
# sudo mv composer.phar /usr/local/bin/composer
```

> Node is **not** needed on the server — the frontend builds on Vercel.

## 5. MySQL database + user

```bash
# sudo mysql
#   CREATE DATABASE mera_musafir CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
#   CREATE USER 'mera'@'127.0.0.1' IDENTIFIED BY 'STRONG_DB_PASSWORD';
#   GRANT ALL PRIVILEGES ON mera_musafir.* TO 'mera'@'127.0.0.1';
#   FLUSH PRIVILEGES; EXIT;
```

## 6. Clone the repo

```bash
# sudo mkdir -p /var/www/mera-musafir && sudo chown -R deploy:www-data /var/www/mera-musafir
# git clone https://github.com/AmmarRiaz123/Mera-Musafir-v.git /var/www/mera-musafir
# cd /var/www/mera-musafir/backend
# composer install --no-dev --optimize-autoloader
```

**Let the server pull on deploy:** add a GitHub **Deploy Key** (read-only) —
`ssh-keygen -t ed25519 -f ~/.ssh/deploy_key`, add the `.pub` under repo →
Settings → Deploy keys, and clone via SSH instead of HTTPS. (Or keep HTTPS with
a fine-grained PAT.)

## 7. Backend environment

```bash
# cd /var/www/mera-musafir/backend
# cp .env.production.example .env
# nano .env     # fill every REPLACE_ value (DB pwd, Reverb key/secret, mail…)
# php artisan key:generate
# php artisan migrate --force
# php artisan db:seed --class=DatabaseSeeder --force   # roles + destinations + base accounts
# php artisan storage:link
# php artisan config:cache route:cache view:cache event:cache
```

- [ ] **Reverb creds:** `REVERB_APP_KEY` / `REVERB_APP_SECRET` — invent strong
      values; the **frontend** `VITE_REVERB_APP_KEY` (Vercel env, step 9) must
      match `REVERB_APP_KEY`.
- [ ] **Do NOT** run the test seeders (`TestDataSeeder`, `TestUsersSeeder`,
      `AgencySeeder`) in production.
- [ ] **Change the seeded admin password** (`admin@meramusafir.com`) immediately,
      or create a fresh admin and remove the seeded one.
- [ ] File permissions: `sudo chown -R deploy:www-data storage bootstrap/cache &&
      sudo chmod -R ug+rwx storage bootstrap/cache`.

## 8. Nginx

```bash
# sudo cp /var/www/mera-musafir/deploy/nginx/api.meramusafir.pk.conf \
#         /etc/nginx/sites-available/api.meramusafir.pk
# sudo ln -s /etc/nginx/sites-available/api.meramusafir.pk /etc/nginx/sites-enabled/
# sudo rm -f /etc/nginx/sites-enabled/default
# sudo nginx -t && sudo systemctl reload nginx
```

## 9. SSL (Let's Encrypt)

```bash
# sudo certbot --nginx -d api.meramusafir.pk
```

Certbot fills in the `ssl_certificate` lines and sets up auto-renewal.

## 10. Supervisor daemons (Reverb + queue)

```bash
# sudo mkdir -p /var/log/mera-musafir && sudo chown www-data:www-data /var/log/mera-musafir
# sudo cp /var/www/mera-musafir/deploy/supervisor/reverb.conf /etc/supervisor/conf.d/mera-reverb.conf
# sudo cp /var/www/mera-musafir/deploy/supervisor/queue.conf  /etc/supervisor/conf.d/mera-queue.conf
# sudo supervisorctl reread && sudo supervisorctl update
# sudo supervisorctl status        # both should be RUNNING
```

## 11. Smoke-test the API

```bash
$ curl -i https://api.meramusafir.pk/up          # → 200
$ curl -s https://api.meramusafir.pk/api/v1/agencies | head -c 200   # → JSON
```

## 12. GitHub Actions secrets (auto-deploy)

Repo → Settings → Secrets and variables → Actions → add:

| Secret | Value |
|--------|-------|
| `SSH_HOST` | `SERVER_IP` (or `api.meramusafir.pk`) |
| `SSH_USER` | `deploy` |
| `SSH_KEY`  | private key whose public half is in the droplet's `~deploy/.ssh/authorized_keys` |
| `SSH_PORT` | `22` (optional) |

- [ ] Give `deploy` **passwordless sudo** for the exact commands in
      `deploy/deploy.sh` (supervisorctl restart, systemctl reload php8.3-fpm) via
      `visudo`, so the SSH deploy runs unattended.

## 13. Frontend on Vercel

- [ ] Vercel → **Add New Project** → import the GitHub repo.
- [ ] **Root Directory:** `frontend`. Framework preset: **Other** (the repo's
      `frontend/vercel.json` sets build = `quasar build -m pwa`, output =
      `dist/pwa`).
- [ ] **Environment Variables** (Production) — from
      `frontend/.env.production.example`:
      `VITE_API_URL=https://api.meramusafir.pk`,
      `VITE_REVERB_APP_KEY=<same as backend REVERB_APP_KEY>`,
      `VITE_REVERB_HOST=api.meramusafir.pk`, `VITE_REVERB_PORT=443`,
      `VITE_REVERB_SCHEME=wss`.
- [ ] Deploy, then **Domains → add `app.meramusafir.pk`**; Vercel shows the exact
      A/CNAME target — set it in DNS (step 2).

## 14. CORS check

The API allows all origins by default (token auth, no cookies) so the Vercel app
works out of the box. To tighten later, set `allowed_origins` in
`backend/config/cors.php` to `['https://app.meramusafir.pk']`.

## 15. Monitoring (optional but recommended)

- [ ] **Sentry:** `composer require sentry/sentry-laravel`, then set
      `SENTRY_LARAVEL_DSN` in `.env` (placeholder already in the template).
- [ ] **UptimeRobot:** monitor `https://api.meramusafir.pk/up` and
      `https://app.meramusafir.pk`.

## 16. First automated deploy

```bash
$ git checkout main && git merge phase-13-deployment && git push origin main
```

Watch **Actions** → `Deploy` should run tests, SSH in, and run `deploy.sh`.
Vercel builds the frontend in parallel. Confirm both are live.

---

## Go-live checklist

- [ ] `https://app.meramusafir.pk` loads; register + login works.
- [ ] Real-time works (open a DM in two browsers → live delivery) — confirms
      Reverb/wss through Nginx.
- [ ] Image upload shows (confirms `storage:link` + Nginx `/storage`).
- [ ] `APP_DEBUG=false` and no stack traces leak on errors.
- [ ] Admin console reachable only by an admin; **seeded admin password changed**.
- [ ] Certbot auto-renew timer active (`systemctl status certbot.timer`).
- [ ] A push to `main` deploys end-to-end with no manual steps.

## Known launch gaps (not infra — product decisions)

- **Payments** currently expose only "Test payment". Real JazzCash / EasyPaisa /
  Stripe need merchant credentials wired in before taking real money.
- **GIF / Music** shelves need free Giphy / Jamendo keys.
- **Uploads** are on local disk. Fine to launch; move to Cloudflare R2 / S3
  (set the `AWS_*` block + `FILESYSTEM_DISK=s3`) before you scale past one box.

## Troubleshooting

- **WebSockets fail (chat/notifications not live):** check `mera-reverb` is
  RUNNING (`supervisorctl status`), the Nginx `/(app|apps)/` proxy block is
  present, and the frontend `VITE_REVERB_*` match the backend `REVERB_*`.
- **500 on every request:** almost always `php artisan config:cache` run before
  `.env` was filled — re-run after editing `.env`, or `php artisan config:clear`.
- **Deploy SSH step fails on sudo:** the `deploy` user needs passwordless sudo
  for the supervisor/systemctl lines in `deploy.sh` (step 12).
