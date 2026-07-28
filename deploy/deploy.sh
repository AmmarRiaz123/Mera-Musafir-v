#!/usr/bin/env bash
# Mera Musafir — backend deploy (run on the VPS by the GitHub Actions workflow).
#
# Pulls the latest main, installs deps, migrates, rebuilds caches, and restarts
# the app processes. Keeps the maintenance window to a few seconds. For true
# zero-downtime later, move to atomic release directories (Deployer/Envoyer).
set -euo pipefail

APP_DIR="/var/www/mera-musafir/backend"
BRANCH="${1:-main}"

cd "$APP_DIR"

echo "▶ Deploying $BRANCH …"

# Short maintenance window; --render keeps a friendly page, --retry lets health
# checks back off. The secret lets you preview the site while it's down.
php artisan down --render="errors::503" --retry=15 || true

git fetch --all --prune
git reset --hard "origin/${BRANCH}"

composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction

php artisan migrate --force

# Rebuild all caches for production performance.
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan storage:link || true

# Restart workers so they pick up new code (queue workers must be restarted).
php artisan queue:restart
sudo supervisorctl restart mera-reverb mera-queue || true

# Reload PHP-FPM (graceful).
sudo systemctl reload php8.3-fpm || true

php artisan up
echo "✅ Deploy complete."
