#!/usr/bin/env bash
# Install Typst (a typesetter written in Rust) for a month's bills as one PDF (DEPLOYMENT.md, "Bills as one PDF").
#
#   deploy/fetch-typst.sh
#
# Downloads the pinned release from github.com/typst/typst (public), checks it against the checksum pinned here
# (Typst publishes none), checks it runs, and installs it as bin/typst. TYPST_DEST overrides where.
set -Eeuo pipefail

VERSION=0.15.1
SHA256=a6d077d0a95eed5a2eba715b2dae06be954f624ccbf85758a03f389ded33118c
APP_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
DEST=${TYPST_DEST:-$APP_DIR/bin/typst}
ARCHIVE=typst-x86_64-unknown-linux-musl.tar.xz

if [ "$(uname -s)-$(uname -m)" != "Linux-x86_64" ]; then
    echo "This installs the x86_64 Linux build; this is $(uname -s)-$(uname -m)." >&2
    exit 1
fi

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
curl --fail --silent --show-error --location --output "$WORK/$ARCHIVE" \
    "https://github.com/typst/typst/releases/download/v$VERSION/$ARCHIVE"
echo "$SHA256  $WORK/$ARCHIVE" | sha256sum --check --strict --quiet
tar -xJf "$WORK/$ARCHIVE" -C "$WORK"
if ! "$WORK/typst-x86_64-unknown-linux-musl/typst" --version | grep -q "^typst $VERSION"; then
    echo "The downloaded Typst did not run as expected; nothing was installed." >&2
    exit 1
fi
mkdir -p "$(dirname "$DEST")"
install -m 0755 "$WORK/typst-x86_64-unknown-linux-musl/typst" "$DEST.new"
mv -f "$DEST.new" "$DEST"
echo "Installed Typst $VERSION at $DEST"
