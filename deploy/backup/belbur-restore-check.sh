#!/usr/bin/env bash
# Weekly proof that the backups work: download the newest database backup from S3, verify its checksum,
# restore it into a scratch database, check that customers, bills, payments and readings are all there,
# then delete the scratch database and report to the app's Backups page.
#
# Runs as root from /etc/cron.d/belbur-backup (database steps run as the `postgres` user). Never touches
# the live database except to count rows. Settings: /etc/belbur-backup.env. See DEPLOYMENT.md §8.
set -Eeuo pipefail
umask 077

CONFIG=${BELBUR_BACKUP_CONFIG:-/etc/belbur-backup.env}
# shellcheck source=/dev/null
source "$CONFIG"
: "${BACKUP_BUCKET:?set BACKUP_BUCKET in $CONFIG}" "${DB_NAME:?set DB_NAME in $CONFIG}"
SCRATCH_DB=belbur_restore_check
# Rows the live database had this long before the backup started must all be in the backup.
# (A transaction still open when the dump began may commit just after, so recent rows are left out.)
MARGIN_MINUTES=10
TABLES=(customers connections bills payments meter_readings)

started=$(date -u +%FT%TZ)
step="starting"
work=""

as_postgres() { runuser -u postgres -- "$@"; }
# UTC session: the app writes created_at in UTC, and some columns are timestamps without a time zone.
sql() { as_postgres env PGTZ=UTC psql -XAtq -v ON_ERROR_STOP=1 -d "$1" -c "$2"; }

report() { # status location detail
    [ -n "${BACKUP_REPORT_URL:-}" ] || return 0
    jq -n --arg status "$1" --arg location "$2" --arg detail "$3" --arg started "$started" \
        '{kind: "RESTORE_CHECK", status: $status, source: "belbur-restore-check.sh", started_at: $started,
          finished_at: (now | todate), location: (if $location == "" then null else $location end), detail: $detail}' \
        | curl -fsS --max-time 30 -H 'Content-Type: application/json' -H 'Accept: application/json' \
            --data-binary @- -K <(printf 'url = "%s"\n' "$BACKUP_REPORT_URL") >/dev/null \
        || logger -t belbur-backup "could not report to the app"
}

cleanup() {
    as_postgres dropdb --if-exists "$SCRATCH_DB" >/dev/null 2>&1 || true
    [ -n "$work" ] && rm -rf "$work"
}
fail() {
    logger -t belbur-backup "restore check FAILED while $step (exit $1)"
    echo "$(date -u +%FT%TZ) restore check FAILED while $step (exit $1)" >&2
    report FAILED "${key:+s3://$BACKUP_BUCKET/$key}" "Failed while $step (exit $1). See /var/log/belbur-backup.log on the server."
}
trap cleanup EXIT
trap 'fail $?' ERR

step="finding the newest backup in S3"
key=$(aws s3 ls "s3://$BACKUP_BUCKET/db/" --recursive | awk '{print $4}' | grep -E '/belbur-[0-9]{8}T[0-9]{6}Z\.dump$' | sort | tail -n 1 || true)
[ -n "$key" ]
taken=$(basename "$key" .dump | sed -E 's/^belbur-([0-9]{4})([0-9]{2})([0-9]{2})T([0-9]{2})([0-9]{2})([0-9]{2})Z$/\1-\2-\3T\4:\5:\6Z/')

step="downloading $key"
work=$(mktemp -d /var/tmp/belbur-restore.XXXXXX)
aws s3 cp "s3://$BACKUP_BUCKET/$key" "$work/backup.dump" --only-show-errors
aws s3 cp "s3://$BACKUP_BUCKET/$key.sha256" "$work/backup.dump.sha256" --only-show-errors

step="verifying the checksum"
(cd "$work" && echo "$(awk '{print $1}' backup.dump.sha256)  backup.dump" | sha256sum -c --quiet)
chown -R postgres "$work"

step="restoring into the scratch database $SCRATCH_DB"
as_postgres dropdb --if-exists "$SCRATCH_DB"
as_postgres createdb "$SCRATCH_DB"
as_postgres pg_restore --no-owner --no-privileges --exit-on-error -d "$SCRATCH_DB" "$work/backup.dump"

step="comparing the restored data with the live database"
summary=()
for table in "${TABLES[@]}"; do
    restored=$(sql "$SCRATCH_DB" "SELECT COUNT(*) FROM $table")
    expected=$(sql "$DB_NAME" "SELECT COUNT(*) FROM $table WHERE created_at <= TIMESTAMPTZ '$taken' - INTERVAL '$MARGIN_MINUTES minutes'")
    if [ "$restored" -lt "$expected" ]; then
        step="comparing $table: the backup has $restored rows but the live database had $expected before it was taken"
        false
    fi
    summary+=("$restored $table")
done
latest_payment=$(sql "$SCRATCH_DB" "SELECT COALESCE(TO_CHAR((MAX(created_at) AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Nairobi', 'DD Mon HH24:MI'), 'none') FROM payments")

trap - ERR
detail="Restored $(basename "$key") (taken $taken): $(IFS=,; echo "${summary[*]}" | sed 's/,/, /g'). Newest payment: $latest_payment."
echo "$(date -u +%FT%TZ) restore check OK: $detail"
report OK "s3://$BACKUP_BUCKET/$key" "$detail"
