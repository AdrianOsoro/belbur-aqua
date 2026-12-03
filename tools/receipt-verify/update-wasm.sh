#!/usr/bin/env bash
# Replace resources/wasm/receipt-verify with a release of receipt-verify from AdrianOsoro/belbur-aqua-rust:
#
#   tools/receipt-verify/update-wasm.sh 0.1.0
#
# Downloads receipt_verify.wasm and receipt-verify.js with the GitHub CLI (the repository is private: `gh auth
# login` first), checks them against the release's SHA256SUMS (which also lists the command-line binary, not
# needed here), and writes VERSION and the two files' own SHA256SUMS. Then run the tests
# (tests/Browser/receipt-verify.spec.js loads these very files) and commit them.
set -Eeuo pipefail

VERSION=${1:?usage: tools/receipt-verify/update-wasm.sh <version>}
APP_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
DEST="$APP_DIR/resources/wasm/receipt-verify"
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

gh release download "receipt-verify-v$VERSION" --repo AdrianOsoro/belbur-aqua-rust --dir "$WORK" \
    --pattern receipt_verify.wasm --pattern receipt-verify.js --pattern SHA256SUMS
(cd "$WORK" && grep -E ' (receipt_verify\.wasm|receipt-verify\.js)$' SHA256SUMS > SHA256SUMS.page \
    && [ "$(wc -l < SHA256SUMS.page)" -eq 2 ] && sha256sum --check --strict --quiet SHA256SUMS.page)

mkdir -p "$DEST"
cp "$WORK/receipt_verify.wasm" "$WORK/receipt-verify.js" "$DEST/"
cp "$WORK/SHA256SUMS.page" "$DEST/SHA256SUMS"
printf '%s\n' "$VERSION" > "$DEST/VERSION"
echo "resources/wasm/receipt-verify is now receipt-verify $VERSION"
