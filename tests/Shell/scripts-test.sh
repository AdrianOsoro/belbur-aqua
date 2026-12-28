#!/usr/bin/env bash
# Runs deploy/deploy.sh and deploy/backup/belbur-backup.sh for real in a temporary folder, with stand-ins for
# everything outside it (PHP, Composer, npm, GitHub, Supervisor, PostgreSQL, S3). Needs bash, git and jq.
# The checks are written in single quotes on purpose: ok() evaluates them, so the variables only they use look unused.
# shellcheck disable=SC2016,SC2034

set -Eeuo pipefail

REPO=$(cd "$(dirname "$0")/../.." && pwd)
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT
export T HOME="$T/home" LOG="$T/log"
export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@example.com GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@example.com
export GIT_CONFIG_NOSYSTEM=1
mkdir -p "$HOME" "$T/bin" "$T/s3"
export PATH="$T/bin:$PATH"

failures=0
ok() { if eval "$2"; then echo "  ok    $1"; else echo "  FAIL  $1"; failures=$((failures + 1)); fi; }

stand_in() { { echo '#!/usr/bin/env bash'; echo "echo \"$1 \$* @\$(basename \"\$PWD\")\" >> \"\$LOG\""; cat; } > "$T/bin/$1"; chmod +x "$T/bin/$1"; }
stand_in php <<'S'
case "$2" in
    down) touch storage/framework/down ;;
    up) rm -f storage/framework/down ;;
    migrate:status) [ -z "${PENDING:-}" ] || echo "2026_01_01_x .. Pending" ;;
    optimize) echo "$(cat vendor/autoload.php)" > bootstrap/cache/config.php ;;
esac
S
stand_in composer <<'S'
[ "$1" != install ] || { mkdir -p vendor; git rev-parse HEAD > vendor/autoload.php; }
S
stand_in npm <<'S'
[ -z "${FAIL_BUILD:-}" ] || exit 1
[ "$1" != run ] || { mkdir -p public/build; git rev-parse HEAD > public/build/manifest.json; }
S
stand_in sudo <<<'exit 0'
stand_in logger <<<'exit 0'
# GitHub's answer for a commit is a file named after it; the site's own address answers unless SITE_BROKEN.
stand_in curl <<'S'
for a in "$@"; do case "$a" in
    https://api.github.com/*) c=${a#*/commits/}; c=${c%%/*}; [ -e "$T/ci/$c" ] || { echo '{"check_runs":[]}'; exit 0; }
        printf '{"check_runs":[{"conclusion":"%s"}]}\n' "$(cat "$T/ci/$c")"; exit 0 ;;
    */up) [ -z "${SITE_BROKEN:-}" ]; exit ;;
esac; done
cat > "$T/report.json"
S

echo "deploy.sh"
mkdir -p "$T/ci" "$T/src"
cd "$T/src"
git init -q -b main
mkdir -p deploy storage/framework bootstrap/cache public
cp "$REPO/deploy/deploy.sh" deploy/
touch storage/framework/.gitkeep bootstrap/cache/.gitkeep public/.gitkeep
printf '%s\n' /vendor /public/build .env .deploy.lock .deployed-release .previous-release '/bootstrap/cache/*.php' storage/framework/down > .gitignore
git add -A && git commit -qm one
git clone -q --bare "$T/src" "$T/owner/app.git"
git remote add origin "$T/owner/app.git"
git clone -q "$T/owner/app.git" "$T/app"
cat > "$T/bin/backup" <<<'#!/usr/bin/env bash
echo "backup" >> "$LOG"; [ -z "${FAIL_BACKUP:-}" ]'
chmod +x "$T/bin/backup"
export APP_DIR="$T/app" BACKUP_SCRIPT="$T/bin/backup"
cd "$T/app"
echo 'APP_URL=https://site.example' > .env
git rev-parse HEAD > .deployed-release
release() { (cd "$T/src" && echo "$1" > file && git add -A && git commit -qm "$1" && git push -q origin main && git rev-parse HEAD); }
deploy() { : > "$LOG"; "$T/src/deploy/deploy.sh" "$@" > "$T/out" 2>&1; }
line() { grep -n "$1" "$LOG" | head -n 1 | cut -d: -f1; }
first=$(git rev-parse HEAD)

two=$(release two)
code=0; deploy || code=$?
ok "refuses a release GitHub has not tested" '[ $code = 1 ] && [ "$(git rev-parse HEAD)" = "$first" ] && ! grep -q "down\|npm" "$LOG"'
echo failure > "$T/ci/$two"
code=0; deploy || code=$?
ok "refuses a release whose tests failed" '[ $code = 1 ] && grep -q "have not passed" "$T/out" && ! grep -q "down\|npm" "$LOG"'

echo success > "$T/ci/$two"
code=0; FAIL_BUILD=1 deploy || code=$?
ok "a build that fails leaves the site up and unchanged" '[ $code != 0 ] && [ "$(git rev-parse HEAD)" = "$first" ] && [ ! -e storage/framework/down ] && ! grep -q " down" "$LOG" && grep -q "unchanged" "$T/out"'

code=0; deploy || code=$?
ok "deploys a tested release" '[ $code = 0 ] && [ "$(git rev-parse HEAD)" = "$two" ] && [ "$(cat .deployed-release)" = "$two" ] && [ "$(cat .previous-release)" = "$first" ]'
ok "with that release's own dependencies, assets and caches" '[ "$(cat vendor/autoload.php public/build/manifest.json bootstrap/cache/config.php | sort -u)" = "$two" ]'
ok "building before the site goes down, and bringing it back" '[ "$(line "npm run build")" -lt "$(line "artisan down")" ] && [ ! -e storage/framework/down ]'
ok "without a backup when the database does not change" '! grep -q "^backup" "$LOG"'
code=0; deploy || code=$?
ok "does nothing the second time" '[ $code = 0 ] && grep -q "Nothing to deploy" "$T/out"'

three=$(release three)
echo success > "$T/ci/$three"
code=0; PENDING=1 FAIL_BACKUP=1 deploy || code=$?
ok "never migrates without a backup" '[ $code != 0 ] && grep -q "^backup" "$LOG" && ! grep -q "migrate --force" "$LOG" && [ -e storage/framework/down ]'
code=0; PENDING=1 deploy || code=$?
ok "finishes when run again after that, backup first" '[ $code = 0 ] && [ "$(line "^backup")" -lt "$(line "migrate --force")" ] && [ ! -e storage/framework/down ] && [ "$(cat .previous-release)" = "$two" ]'

# A merge that adds nothing of its own was tested as its branch.
merge=$(cd "$T/src" && git checkout -qb branch && echo four > file && git commit -qam four && git rev-parse HEAD > "$T/tip" && git checkout -q main && git merge -q --no-ff -m merge branch && git push -q origin main && git rev-parse HEAD)
echo success > "$T/ci/$(cat "$T/tip")"
code=0; deploy || code=$?
ok "takes a fresh merge on its branch's tests" '[ $code = 0 ] && [ "$(git rev-parse HEAD)" = "$merge" ]'

five=$(release five)
code=0; SKIP_TESTS_CHECK=1 SITE_BROKEN=1 deploy || code=$?
ok "says so when the site does not answer afterwards" '[ $code = 1 ] && [ "$(git rev-parse HEAD)" = "$five" ] && grep -q "is failing after the deploy" "$T/out"'
code=0; deploy "$merge" || code=$?
ok "goes back to an earlier release" '[ $code = 0 ] && [ "$(git rev-parse HEAD)" = "$merge" ] && [ "$(cat vendor/autoload.php)" = "$merge" ]'
code=0; echo change >> file; deploy || code=$?
ok "refuses a changed checkout" '[ $code = 1 ] && grep -q "local changes" "$T/out"'

echo "belbur-backup.sh"
stand_in pg_dump <<'S'
[ -z "${FAIL_DUMP:-}" ] || exit 1
while [ "$1" != -f ]; do shift; done; echo dump > "$2"
S
stand_in pg_restore <<<'for t in $(seq "${TABLES:-3}"); do echo "1; 0 0 TABLE DATA public t$t x"; done'
stand_in psql <<<'printf "seals/2026-01-01-aa\nseals/2026-01-02-bb\n"'
stand_in aws <<'S'
[ -z "${FAIL_S3:-}" ] || exit 1
case "$1 $2" in
    "s3 cp") to="$T/s3/${4#s3://bucket/}"; mkdir -p "$(dirname "$to")"; if [ "$3" = - ]; then cat > "$to"; else cp "$3" "$to"; fi ;;
    "s3 sync") mkdir -p "$T/s3/files"; cp -r "$3/." "$T/s3/files/" ;;
    "s3api list-objects-v2") echo seals/2026-01-01-aa ;;
esac
S
mkdir -p "$T/files/meters"
echo photo > "$T/files/meters/1.jpg"
echo 'DB_DATABASE="belbur"' > "$T/app.env"
cat > "$T/backup.env" <<C
BACKUP_BUCKET=bucket
DB_NAME=belbur
DB_USER=u
LOCAL_DIR=$T/local
FILES_DIR=$T/files
APP_ENV_FILE=$T/app.env
BACKUP_REPORT_URL=https://site.example/report
C
export BELBUR_BACKUP_CONFIG="$T/backup.env"
backup() { rm -f "$T/report.json"; "$REPO/deploy/backup/belbur-backup.sh" > "$T/out" 2>&1; }
reported() { [ "$(jq -r .status "$T/report.json")" = "$1" ]; }

code=0; backup || code=$?
ok "copies the database, files and new seals, and reports OK" '[ $code = 0 ] && reported OK && ls "$T"/s3/db/*/*/*.dump > /dev/null && [ -e "$T/s3/files/meters/1.jpg" ] && [ -e "$T/s3/seals/2026-01-02-bb" ] && [ ! -e "$T/s3/seals/2026-01-01-aa" ]'
ok "with checksums that match" '(cd "$T/files" && sha256sum --quiet -c "$T"/s3/db/*/*/*.files.sha256)'
echo changed > "$T/files/meters/1.jpg"; sleep 1.1
code=0; backup || code=$?
ok "and again, with a changed file's new checksum" '[ $code = 0 ] && (cd "$T/files" && sha256sum --quiet -c "$(find "$T/local" -name "*.files.sha256" | sort | tail -n 1)")'
code=0; FAIL_DUMP=1 backup || code=$?
ok "reports a failed dump" '[ $code != 0 ] && reported FAILED'
code=0; TABLES=0 backup || code=$?
ok "reports an empty dump" '[ $code != 0 ] && reported FAILED'
code=0; FAIL_S3=1 backup || code=$?
ok "reports a failed upload" '[ $code != 0 ] && reported FAILED'
echo 'DB_DATABASE=other' > "$T/app.env"
code=0; backup || code=$?
ok "refuses to back up a database the app does not use" '[ $code != 0 ] && reported FAILED && jq -r .detail "$T/report.json" | grep -q "the app uses other"'

[ "$failures" = 0 ] || { echo "$failures failed"; exit 1; }
echo "All passed"
