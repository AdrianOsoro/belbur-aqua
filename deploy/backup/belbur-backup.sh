#!/usr/bin/env bash
# Nightly backup of the Belbur Aqua database and private files (meter photos, import uploads) to S3,
# with the last few nights also kept on the server, then a report to the app's Backups page.
#
# Runs as the `belbur` user from /etc/cron.d/belbur-backup. Settings: /etc/belbur-backup.env
# (see backup.env.example). Install and S3 setup: DEPLOYMENT.md §8.
#
# Deliberately not part of the PHP app, so backups keep running when the app is broken.
set -Eeuo pipefail
umask 077

CONFIG=${BELBUR_BACKUP_CONFIG:-/etc/belbur-backup.env}
# shellcheck source=/dev/null
source "$CONFIG"
: "${BACKUP_BUCKET:?set BACKUP_BUCKET in $CONFIG}" "${DB_NAME:?set DB_NAME in $CONFIG}" "${DB_USER:?set DB_USER in $CONFIG}"
DB_HOST=${DB_HOST:-127.0.0.1}
DB_PORT=${DB_PORT:-5432}
LOCAL_DIR=${LOCAL_DIR:-/var/backups/belbur}
KEEP_LOCAL_DAYS=${KEEP_LOCAL_DAYS:-3}
FILES_DIR=${FILES_DIR:-/var/www/belbur-aqua/storage/app/private}
APP_ENV_FILE=${APP_ENV_FILE:-/var/www/belbur-aqua/.env}

started=$(date -u +%FT%TZ)
stamp=$(date -u +%Y%m%dT%H%M%SZ)
step="starting"

# Send one report to the app. The URL holds a secret, so it is passed to curl through a config file
# descriptor rather than the command line, where other users could read it in `ps`.
report() { # status size location detail
    [ -n "${BACKUP_REPORT_URL:-}" ] || return 0
    jq -n --arg status "$1" --arg size "$2" --arg location "$3" --arg detail "$4" --arg started "$started" \
        '{kind: "BACKUP", status: $status, source: "belbur-backup.sh", started_at: $started,
          finished_at: (now | todate), size_bytes: (if $size == "" then null else ($size | tonumber) end),
          location: (if $location == "" then null else $location end), detail: (if $detail == "" then null else $detail end)}' \
        | curl -fsS --max-time 30 -H 'Content-Type: application/json' -H 'Accept: application/json' \
            --data-binary @- -K <(printf 'url = "%s"\n' "$BACKUP_REPORT_URL") >/dev/null \
        || logger -t belbur-backup "could not report to the app"
}

fail() {
    logger -t belbur-backup "backup FAILED while $step (exit $1)"
    echo "$(date -u +%FT%TZ) backup FAILED while $step (exit $1)" >&2
    report FAILED "" "" "Failed while $step (exit $1). See /var/log/belbur-backup.log on the server."
}
trap 'fail $?' ERR

mkdir -p "$LOCAL_DIR"
exec 9>"$LOCAL_DIR/.lock"
step="waiting for an earlier backup that is still running"
flock -n 9

step="checking that the app uses the database being backed up"
# After a restore into a database with another name, this went on copying the old one and reported OK.
if [ -r "$APP_ENV_FILE" ]; then
    app_db=$(sed -n 's/^DB_DATABASE=//p' "$APP_ENV_FILE" | tail -n 1 | tr -d "\"' \r")
    if [ -n "$app_db" ] && [ "$app_db" != "$DB_NAME" ]; then
        step="checking the database: the app uses $app_db but the backup is set to $DB_NAME"
        false
    fi
fi

step="dumping the database"
name="belbur-$stamp.dump"
dump="$LOCAL_DIR/$name"
pg_dump --no-password -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" -Fc -Z 6 -f "$dump.partial"
mv "$dump.partial" "$dump"

step="checking the dump can be read"
tables=$(pg_restore --list "$dump" | grep -c ' TABLE DATA ' || true)
[ "$tables" -gt 0 ]
(cd "$LOCAL_DIR" && sha256sum "$name" > "$name.sha256")
size=$(stat -c %s "$dump")

step="uploading the database backup to S3"
key="db/$(date -u +%Y/%m)/$name"
aws s3 cp "$dump" "s3://$BACKUP_BUCKET/$key" --only-show-errors
aws s3 cp "$dump.sha256" "s3://$BACKUP_BUCKET/$key.sha256" --only-show-errors

step="copying the nightly seals to S3"
# One small object a night, named by its date and root (ledger-seal): this server cannot delete or rename
# one, so a night removed or rewritten in the database later no longer matches its copy (belbur-restore-check.sh).
# list-objects-v2, not `s3 ls`, which fails when there are none yet.
seal_copies="$LOCAL_DIR/seal-copies.txt"
aws s3api list-objects-v2 --bucket "$BACKUP_BUCKET" --prefix seals/ --query 'Contents[].Key' --output text \
    | tr '\t' '\n' | LC_ALL=C sort > "$seal_copies"
psql --no-password -XAtq -v ON_ERROR_STOP=1 -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" \
    -c "SELECT 'seals/' || sealed_on || '-' || root FROM ledger_seal_days" | LC_ALL=C sort > "$seal_copies.wanted"
LC_ALL=C comm -13 "$seal_copies" "$seal_copies.wanted" > "$seal_copies.new"
while IFS= read -r seal; do
    printf '%s\n' "$seal" | aws s3 cp - "s3://$BACKUP_BUCKET/$seal" --only-show-errors
done < "$seal_copies.new"
rm -f "$seal_copies" "$seal_copies.wanted" "$seal_copies.new"

step="listing meter photos and import files with their checksums"
# The manifest says which files this backup should have, so the weekly restore check can prove they are all
# in S3 and unchanged (review item 14). Made before the upload: a file it lists is uploaded below.
manifest="$LOCAL_DIR/belbur-$stamp.files.sha256"
# Hashing every photo on every run read the whole (only growing) archive, minutes per run, and a deploy with
# migrations runs this inside maintenance mode. A file keeps its checksum while its size and modification time
# are unchanged; only new or changed files are read. (Stored files have generated names: no tabs or newlines.)
hash_cache="$LOCAL_DIR/files.hashcache"   # path<TAB>size<TAB>mtime<TAB>sha256, sorted by path
listing="$manifest.listing"
touch "$hash_cache"
(cd "$FILES_DIR" && find . -type f ! -path './livewire-tmp/*' -printf '%P\t%s\t%T@\n') | LC_ALL=C sort > "$listing"
awk -F'\t' -v new="$listing.new" -v reused="$listing.reused" '
    FILENAME == ARGV[1] { cached[$1 FS $2 FS $3] = $4; next }   # (not NR == FNR: with an empty cache, on the
                                                                 # first run, that is true for every listed file)
    ($1 FS $2 FS $3) in cached { print $0 FS cached[$1 FS $2 FS $3] > reused; next }
    { print > new }
' "$hash_cache" "$listing"
touch "$listing.new" "$listing.reused"
while IFS=$'\t' read -r path file_size mtime; do   # (not `size`: that is the dump's, reported at the end)
    printf '%s\t%s\t%s\t%s\n' "$path" "$file_size" "$mtime" "$(sha256sum -- "$FILES_DIR/$path" | cut -c1-64)"
done < "$listing.new" > "$listing.hashed"
LC_ALL=C sort "$listing.reused" "$listing.hashed" > "$hash_cache.partial"
mv "$hash_cache.partial" "$hash_cache"
awk -F'\t' '{ print $4 "  " $1 }' "$hash_cache" > "$manifest.partial"
mv "$manifest.partial" "$manifest"
rm -f "$listing" "$listing.new" "$listing.reused" "$listing.hashed"
files=$(wc -l < "$manifest" | tr -d ' ')

step="uploading meter photos and import files to S3"
# Never --delete: a file removed on the server stays in the backup.
aws s3 sync "$FILES_DIR" "s3://$BACKUP_BUCKET/files/" --exclude "livewire-tmp/*" --only-show-errors
aws s3 cp "$manifest" "s3://$BACKUP_BUCKET/${key%.dump}.files.sha256" --only-show-errors

step="removing local copies older than $KEEP_LOCAL_DAYS days"
find "$LOCAL_DIR" -maxdepth 1 -name 'belbur-*' -mtime +"$KEEP_LOCAL_DAYS" -delete

trap - ERR
echo "$(date -u +%FT%TZ) backup OK: s3://$BACKUP_BUCKET/$key ($size bytes, $tables tables)"
report OK "$size" "s3://$BACKUP_BUCKET/$key" "$tables tables; $files meter photos and import files synced, with their checksums."
