#!/usr/bin/env bash
# Deploy a release of Belbur Aqua on the server (DEPLOYMENT.md §9). Run as the belbur user:
#
#   /var/www/belbur-aqua/deploy/deploy.sh            # the latest main
#   /var/www/belbur-aqua/deploy/deploy.sh v1.4.0     # a tag or commit
#
# It deploys only a release whose tests passed on GitHub (SKIP_TESTS_CHECK=1 when GitHub cannot be asked), and builds
# it beside the running site first, so a build that fails changes nothing and the site is down only for the switch.
# A failure after that leaves the site in maintenance mode, printing how to roll back.
# The belbur user needs to stop and start the queue worker; add with `sudo visudo -f /etc/sudoers.d/belbur`:
#   belbur ALL=(root) NOPASSWD: /usr/bin/supervisorctl stop belbur-queue, /usr/bin/supervisorctl start belbur-queue
set -Eeuo pipefail

APP_DIR=${APP_DIR:-/var/www/belbur-aqua}
BACKUP_SCRIPT=${BACKUP_SCRIPT:-/opt/belbur-backup/belbur-backup.sh}
# Not inside the app: the stylesheet build skips folders that a .gitignore above it names.
BUILD_DIR=${BUILD_DIR:-$HOME/belbur-build}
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

say "Checking that the release passed its tests on GitHub"
tests_passed() { # commit
    curl -fsS --max-time 20 -H 'Accept: application/vnd.github+json' \
        "https://api.github.com/repos/$REPOSITORY/commits/$1/check-runs?check_name=ci" \
        | jq -e '.check_runs | length > 0 and all(.conclusion == "success")' > /dev/null
}
if [ "${SKIP_TESTS_CHECK:-0}" = 1 ]; then
    echo "Skipped (SKIP_TESTS_CHECK=1)."
else
    REPOSITORY=$(git remote get-url origin | sed -E 's#^.*[:/]([^/:]+/[^/]+)$#\1#; s#\.git$##')
    PASSED=0
    # A merge whose files are exactly those of the branch it brought in was tested as that branch.
    for commit in "$RELEASE" $(git rev-parse "$RELEASE^@"); do
        [ "$(git rev-parse "$commit^{tree}")" = "$(git rev-parse "$RELEASE^{tree}")" ] || continue
        if tests_passed "$commit"; then PASSED=1; break; fi
    done
    if [ "$PASSED" = 0 ]; then
        echo "The tests of $RELEASE have not passed on GitHub (failed, still running, or GitHub did not answer). Nothing was changed." >&2
        echo "To deploy it all the same: SKIP_TESTS_CHECK=1 $0 $TARGET" >&2
        exit 1
    fi
fi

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

say "Building the release in $BUILD_DIR (the site stays up)"
git worktree prune
if [ -e "$BUILD_DIR/.git" ]; then
    git -C "$BUILD_DIR" checkout --quiet --force --detach "$RELEASE"
else
    git worktree add --quiet --force --detach "$BUILD_DIR" "$RELEASE"
fi
(
    cd "$BUILD_DIR"
    rm -rf vendor public/build
    # Without its scripts: they start the app, which has no settings here. They run after the switch.
    composer install --no-dev --optimize-autoloader --no-interaction --no-scripts
    npm ci
    npm run build
    [ -s vendor/autoload.php ] && [ -s public/build/manifest.json ]
)

echo "$PREVIOUS" > .previous-release
say "Maintenance mode (callbacks get 503 and are retried by the provider)"
php artisan down --retry=60
DOWN=1

say "Stopping the queue worker (waits for a running import to finish)"
sudo -n /usr/bin/supervisorctl stop belbur-queue
WORKER_STOPPED=1

say "Checking out $TARGET ($RELEASE)"
git checkout --quiet --detach "$RELEASE"

say "Switching to the new dependencies and assets"
swap() { # path
    rm -rf "$1.old"
    [ ! -e "$1" ] || mv "$1" "$1.old"
    mv "$BUILD_DIR/$1" "$1"
    rm -rf "$1.old"
}
swap vendor
swap public/build
# The old release's caches name classes the new one may not have.
rm -f bootstrap/cache/{config,events,packages,routes-v7,services}.php
composer run-script --no-dev post-autoload-dump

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
