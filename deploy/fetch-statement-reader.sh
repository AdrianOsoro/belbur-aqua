#!/usr/bin/env bash
# Install the Rust statement reader (DEPLOYMENT.md §12) from a release of AdrianOsoro/belbur-aqua-rust.
#
#   deploy/fetch-statement-reader.sh            # the version pinned in deploy/statement-reader.version
#   deploy/fetch-statement-reader.sh 0.2.0      # another version
#
# The repository is private, so this needs the GitHub CLI signed in (`gh auth login`) or GH_TOKEN set to a
# token that can read it. Installs to bin/statement-reader (override with STATEMENT_READER_DEST), where
# config/mpesa.php looks by default. Nothing uses it until MPESA_STATEMENT_READER is set.
set -Eeuo pipefail

APP_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
VERSION=${1:-$(tr -d '[:space:]' < "$APP_DIR/deploy/statement-reader.version")}
DEST=${STATEMENT_READER_DEST:-$APP_DIR/bin/statement-reader}
REPO=AdrianOsoro/belbur-aqua-rust
ASSET=statement-reader-x86_64-linux

if [ "$(uname -s)-$(uname -m)" != "Linux-x86_64" ]; then
    echo "Releases are built for x86_64 Linux; this is $(uname -s)-$(uname -m). Build from source instead." >&2
    exit 1
fi

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

gh release download "statement-reader-v$VERSION" --repo "$REPO" --dir "$WORK" --pattern "$ASSET" --pattern SHA256SUMS
(cd "$WORK" && grep " $ASSET\$" SHA256SUMS | sha256sum --check --strict --quiet)

# A smoke test before replacing anything: an empty file must be refused with exit 2 and a message.
chmod 0755 "$WORK/$ASSET"
set +e
"$WORK/$ASSET" --max-rows 1 --timezone Africa/Nairobi /dev/null > "$WORK/smoke.json"
status=$?
set -e
if [ "$status" -ne 2 ] || ! grep -q '"error"' "$WORK/smoke.json"; then
    echo "The downloaded binary did not behave as expected (exit $status); nothing was installed." >&2
    exit 1
fi

mkdir -p "$(dirname "$DEST")"
install -m 0755 "$WORK/$ASSET" "$DEST.new"
mv -f "$DEST.new" "$DEST"
echo "Installed statement-reader $VERSION at $DEST"
