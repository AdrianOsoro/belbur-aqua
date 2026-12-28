#!/usr/bin/env bash
# Deploy a release of Belbur Aqua on the server (DEPLOYMENT.md §9). Run as the belbur user:
#
#   /var/www/belbur-aqua/deploy/deploy.sh            # the latest main
#   /var/www/belbur-aqua/deploy/deploy.sh v1.4.0     # a tag or commit
#
# It stops at the first failure and leaves the site in maintenance mode, printing how to roll back.
# The belbur user needs to stop and start the queue worker; add with `sudo visudo -f /etc/sudoers.d/belbur`:
#   belbur ALL=(root) NOPASSWD: /usr/bin/supervisorctl stop belbur-queue, /usr/bin/supervisorctl start belbur-queue
set -Eeuo pipefail

APP_DIR=${APP_DIR:-/var/www/belbur-aqua}
BACKUP_SCRIPT=${BACKUP_SCRIPT:-/opt/belbur-backup/belbur-backup.sh}
TARGET=${1:-origin/main}

cd "$APP_DIR"
say() { printf '\n==> %s\n' "$*"; }

if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    echo "The checkout has local changes; deploy only from a clean checkout." >&2
    git status --short >&2
    exit 1
fi

# One deploy at a time.
exec 9> .deploy.lock
flock -n 9 || { echo "Another deploy is running." >&2; exit 1; }

# The release that last finished deploying, not merely what is checked out: a deploy that failed half way has moved
# the checkout already, and running it again said "Nothing to deploy" with the site still down.
[ -s .deployed-release ] || git rev-parse HEAD > .deployed-release
PREVIOUS=$(cat .deployed-release)
git fetch --tags --quiet origin
RELEASE=$(git rev-parse --verify "$TARGET^{commit}")
if [ "$RELEASE" = "$PREVIOUS" ] && [ "$(git rev-parse HEAD)" = "$RELEASE" ] && [ ! -e storage/framework/down ]; then
    echo "Already on $TARGET ($RELEASE). Nothing to deploy."
    exit 0
fi
echo "$PREVIOUS" > .previous-release

DOWN=0
WORKER_STOPPED=0
MIGRATED=0
on_error() {
    local line=$1
    {
        echo
        echo "!! Deploy failed at line $line. The site is $([ "$DOWN" = 1 ] && echo 'still in maintenance mode' || echo 'unchanged')."
        echo "   To go back to the previous release ($PREVIOUS):"
        echo "     git checkout --detach $PREVIOUS"
        echo "     composer install --no-dev --optimize-autoloader --no-interaction && npm ci && npm run build"
        echo "     php artisan optimize"
        echo "   If a migration already ran, restore the backup taken just before it (DEPLOYMENT.md §8)."
        [ "$WORKER_STOPPED" = 1 ] && echo "     sudo supervisorctl start belbur-queue"
        echo "     php artisan up"
    } >&2
}
trap 'on_error $LINENO' ERR

say "Maintenance mode (callbacks get 503 and are retried by the provider)"
php artisan down --retry=60
DOWN=1

say "Stopping the queue worker (waits for a running import to finish)"
sudo -n /usr/bin/supervisorctl stop belbur-queue
WORKER_STOPPED=1

say "Checking out $TARGET ($RELEASE)"
git checkout --quiet --detach "$RELEASE"

say "Dependencies and assets"
composer install --no-dev --optimize-autoloader --no-interaction
npm ci
npm run build

# Captured first: if the database cannot be reached this fails the deploy instead of skipping migrations.
PENDING=$(php artisan migrate:status --pending --no-ansi)
if grep -q 'Pending' <<< "$PENDING"; then
    say "Migrations pending: backing up the database first"
    if [ -x "$BACKUP_SCRIPT" ]; then
        "$BACKUP_SCRIPT"
    else
        echo "No backup script at $BACKUP_SCRIPT; refusing to migrate without a backup." >&2
        false
    fi
    MIGRATED=1
    php artisan migrate --force
fi

say "Caches"
php artisan optimize
# Both hold every secret (database password, API keys, APP_KEY): readable by the app, nobody else.
chmod 640 .env bootstrap/cache/config.php

say "Starting the queue worker and leaving maintenance mode"
sudo -n /usr/bin/supervisorctl start belbur-queue
WORKER_STOPPED=0
php artisan up
DOWN=0

say "Health check"
URL=$(grep -E '^APP_URL=' .env | tail -n 1 | cut -d= -f2- | tr -d "\"' ")
if ! curl -fsS --max-time 20 "$URL/up" > /dev/null; then
    echo "!! $URL/up is failing after the deploy. Check storage/logs and Administration → System health." >&2
    echo "   Roll back with: $0 $PREVIOUS" >&2
    [ "$MIGRATED" = 0 ] || echo "   The database was changed by this release and that does not undo it: check that $PREVIOUS works with the new tables first, or restore the backup taken just before (DEPLOYMENT.md §8), losing what was recorded since." >&2
    exit 1
fi

trap - ERR
echo "$RELEASE" > .deployed-release
echo
echo "Deployed $RELEASE (previous: $PREVIOUS). Now run the checks in DEPLOYMENT.md §10."
