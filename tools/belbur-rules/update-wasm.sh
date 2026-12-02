#!/usr/bin/env bash
# Replace resources/wasm/belbur-rules with a release of belbur-rules from AdrianOsoro/belbur-aqua-rust:
#
#   tools/belbur-rules/update-wasm.sh 0.1.0
#
# Downloads belbur_rules.wasm and belbur-rules.js with the GitHub CLI (the repository is private: `gh auth
# login` first), checks them against the release's SHA256SUMS, and writes VERSION. Then run the tests
# (tests/Browser/offline-readings.spec.js loads these very files) and commit them.
set -Eeuo pipefail

VERSION=${1:?usage: tools/belbur-rules/update-wasm.sh <version>}
APP_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
DEST="$APP_DIR/resources/wasm/belbur-rules"
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

gh release download "belbur-rules-v$VERSION" --repo AdrianOsoro/belbur-aqua-rust --dir "$WORK" \
    --pattern belbur_rules.wasm --pattern belbur-rules.js --pattern SHA256SUMS
(cd "$WORK" && sha256sum --check --strict --quiet SHA256SUMS)

cp "$WORK/belbur_rules.wasm" "$WORK/belbur-rules.js" "$WORK/SHA256SUMS" "$DEST/"
printf '%s\n' "$VERSION" > "$DEST/VERSION"
echo "resources/wasm/belbur-rules is now belbur-rules $VERSION"
