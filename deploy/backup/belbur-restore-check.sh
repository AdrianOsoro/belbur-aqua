#!/usr/bin/env bash
# Weekly proof that the backups work: download the newest database backup from S3, verify its checksum,
# restore it into a scratch database, check that customers, bills, payments and readings are all there, that
# its money adds up, that the newest meter photos it refers to are in the file backup, and that every file in the
# backup's manifest is in S3 (a sample downloaded and checked against its checksum), then delete the scratch
# database and report to the app's Backups page.
#
# Runs as root from /etc/cron.d/belbur-backup. Never touches the live database except to count rows.
# Settings: /etc/belbur-backup.env. See DEPLOYMENT.md §8.
#
# The downloaded dump is not trusted: the checksum sits in the same bucket, so anyone able to write there
# could replace both. It is therefore restored, and its rows counted, by a separate login with no special
# rights (RESTORE_USER, a system account and a database role of the same name, created here if missing).
# A superuser restore would let a doctored dump run commands on the server (COPY ... TO PROGRAM).
set -Eeuo pipefail
umask 077

CONFIG=${BELBUR_BACKUP_CONFIG:-/etc/belbur-backup.env}
# shellcheck source=/dev/null
source "$CONFIG"
: "${BACKUP_BUCKET:?set BACKUP_BUCKET in $CONFIG}" "${DB_NAME:?set DB_NAME in $CONFIG}"
SCRATCH_DB=belbur_restore_check
RESTORE_USER=belbur_restore
# ledger-seal, copied here by root (DEPLOYMENT.md §8), and the seals known not to match for a good reason (the
# database was restored from a backup): "YYYY-MM-DD <root>" a line.
SEAL_CHECKER=/opt/belbur-backup/ledger-seal
SEALS_ACCEPTED=/etc/belbur-seals-accepted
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
# The scratch database is only ever read as the unprivileged user: a doctored dump could hide code in a view.
as_restorer() { runuser -u "$RESTORE_USER" -- "$@"; }
scratch_sql() { as_restorer env PGTZ=UTC psql -XAtq -v ON_ERROR_STOP=1 -d "$SCRATCH_DB" -c "$1"; }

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

step="preparing the unprivileged restore login $RESTORE_USER"
id -u "$RESTORE_USER" >/dev/null 2>&1 || useradd --system --no-create-home --shell /usr/sbin/nologin "$RESTORE_USER"
if [ "$(sql postgres "SELECT 1 FROM pg_roles WHERE rolname = '$RESTORE_USER'")" != "1" ]; then
    sql postgres "CREATE ROLE $RESTORE_USER LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS"
fi
# Never let it keep (or be given) more than a plain login.
sql postgres "ALTER ROLE $RESTORE_USER NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS"
chown -R "$RESTORE_USER" "$work"

step="restoring into the scratch database $SCRATCH_DB"
as_postgres dropdb --if-exists "$SCRATCH_DB"
as_postgres createdb --owner="$RESTORE_USER" "$SCRATCH_DB"
# pg_trgm and btree_gist are "trusted" extensions, so the database owner may create them. plpgsql is built
# in and owned by the superuser: its entries are left out, or a non-superuser restore stops on them.
as_restorer pg_restore -l "$work/backup.dump" | grep -vE ' (EXTENSION|COMMENT) - (EXTENSION )?plpgsql' >"$work/restore.list"
chown "$RESTORE_USER" "$work/restore.list"   # written by root under umask 077; pg_restore reads it as that user
as_restorer pg_restore --no-owner --no-privileges --exit-on-error -L "$work/restore.list" -d "$SCRATCH_DB" "$work/backup.dump"

step="comparing the restored data with the live database"
summary=()
for table in "${TABLES[@]}"; do
    restored=$(scratch_sql "SELECT COUNT(*) FROM $table")
    expected=$(sql "$DB_NAME" "SELECT COUNT(*) FROM $table WHERE created_at <= TIMESTAMPTZ '$taken' - INTERVAL '$MARGIN_MINUTES minutes'")
    if [ "$restored" -lt "$expected" ]; then
        step="comparing $table: the backup has $restored rows but the live database had $expected before it was taken"
        false
    fi
    summary+=("$restored $table")
done
latest_payment=$(scratch_sql "SELECT COALESCE(TO_CHAR((MAX(created_at) AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Nairobi', 'DD Mon HH24:MI'), 'none') FROM payments")

# The money adds up in the restored copy (review item 14): no payment allocated beyond its amount, no bill beyond
# its charges. Counts only: a doctored dump cannot make these run anything.
step="checking the restored money adds up"
over_paid=$(scratch_sql "SELECT COUNT(*) FROM (SELECT p.id FROM payments p JOIN payment_allocations a ON a.payment_id = p.id GROUP BY p.id, p.amount HAVING SUM(a.amount) > p.amount) x")
over_billed=$(scratch_sql "SELECT COUNT(*) FROM (SELECT b.id FROM bills b JOIN payment_allocations a ON a.bill_id = b.id GROUP BY b.id, b.total_charges HAVING SUM(a.amount) > b.total_charges) x")
if [ "$over_paid" != "0" ] || [ "$over_billed" != "0" ]; then
    step="checking the restored money: $over_paid payments allocated beyond their amount, $over_billed bills beyond their charges"
    false
fi

# The files the database points to are in the backup too: the newest meter photos recorded before the backup.
# Paths come from the (untrusted) dump, so only plain ones are used, and always as one quoted argument.
step="checking meter photos are in the file backup"
photos_checked=0
while IFS= read -r photo; do
    [[ "$photo" =~ ^[A-Za-z0-9/_.-]+$ && "$photo" != *..* ]] || continue
    if ! aws s3 ls "s3://$BACKUP_BUCKET/files/reading-photos/$photo" >/dev/null 2>&1; then
        step="checking meter photos: reading-photos/$photo is in the database backup but not in s3://$BACKUP_BUCKET/files/"
        false
    fi
    photos_checked=$((photos_checked + 1))
done < <(scratch_sql "SELECT photo_path FROM meter_readings WHERE photo_path IS NOT NULL AND created_at <= TIMESTAMPTZ '$taken' - INTERVAL '$MARGIN_MINUTES minutes' ORDER BY created_at DESC LIMIT 20")

# Every file the backup's manifest lists is in S3, and a random sample of them is downloaded and must match its
# checksum. The manifest is as untrusted as the dump: only plain paths are used, each as one quoted argument.
step="downloading the file manifest ${key%.dump}.files.sha256"
aws s3 cp "s3://$BACKUP_BUCKET/${key%.dump}.files.sha256" "$work/files.sha256" --only-show-errors
step="checking every file in the manifest is in the file backup"
cut -c67- "$work/files.sha256" | LC_ALL=C sort > "$work/expected.txt"
aws s3 ls "s3://$BACKUP_BUCKET/files/" --recursive | sed -E 's|^[0-9-]+ [0-9:]+ +[0-9]+ files/||' | LC_ALL=C sort > "$work/stored.txt"
missing=$(LC_ALL=C comm -23 "$work/expected.txt" "$work/stored.txt" | wc -l | tr -d ' ')
if [ "$missing" != "0" ]; then
    step="checking files: $missing listed in the manifest are missing from s3://$BACKUP_BUCKET/files/, first $(LC_ALL=C comm -23 "$work/expected.txt" "$work/stored.txt" | head -n 1)"
    false
fi
files_listed=$(wc -l < "$work/expected.txt" | tr -d ' ')
step="downloading a sample of files and checking their checksums"
files_hashed=0
while read -r hash path; do
    [[ "$hash" =~ ^[0-9a-f]{64}$ && "$path" =~ ^[A-Za-z0-9/_.-]+$ && "$path" != *..* ]] || continue
    aws s3 cp "s3://$BACKUP_BUCKET/files/$path" "$work/sample" --only-show-errors
    if [ "$(sha256sum < "$work/sample" | cut -c1-64)" != "$hash" ]; then
        step="checking files: $path in s3://$BACKUP_BUCKET/files/ does not match its checksum"
        false
    fi
    files_hashed=$((files_hashed + 1))
done < <(shuf -n 20 "$work/files.sha256")

# The nightly seals of the money records against the copies the backups made of them, which this server cannot
# delete: a night removed from the live database, or rewritten in it, no longer matches (ledger-seal verify). Run
# from a root-owned copy and as the unprivileged login: the app's own bin/ can be changed by the app's user.
seals="Nightly seals not checked: $SEAL_CHECKER is not installed."
if [ -x "$SEAL_CHECKER" ]; then
    step="checking the nightly seals of the money records"
    sql "$DB_NAME" "SELECT json_build_object('format', 1, 'days', COALESCE(json_agg(json_build_object('sealed_on', sealed_on, 'root', root, 'changes', changes) ORDER BY sealed_on), '[]'::json)) FROM ledger_seal_days" > "$work/nights.json"
    aws s3api list-objects-v2 --bucket "$BACKUP_BUCKET" --prefix seals/ --query 'Contents[].Key' --output text | tr '\t' '\n' > "$work/seals.txt"
    sed -nE 's|^seals/([0-9]{4}-[0-9]{2}-[0-9]{2})-([0-9a-f]{64})$|\1 \2|p' "$work/seals.txt" > "$work/copies.txt"
    cat "$SEALS_ACCEPTED" > "$work/accepted.txt" 2>/dev/null || : > "$work/accepted.txt"
    chown "$RESTORE_USER" "$work/nights.json" "$work/copies.txt" "$work/accepted.txt"
    if ! seals=$(as_restorer "$SEAL_CHECKER" verify "$work/nights.json" "$work/copies.txt" "$work/accepted.txt" 2>&1); then
        step="checking the nightly seals of the money records: $(head -c 800 <<< "$seals" | tr '\n' ' ')"
        false
    fi
fi

trap - ERR
counts=$(IFS=,; echo "${summary[*]}")
detail="Restored $(basename "$key") (taken $taken): ${counts//,/, }. Newest payment: $latest_payment. Money adds up; $photos_checked newest meter photos found in the file backup; all $files_listed files in its manifest are in S3 and $files_hashed sampled files match their checksums. $seals"
echo "$(date -u +%FT%TZ) restore check OK: $detail"
report OK "s3://$BACKUP_BUCKET/$key" "$detail"
