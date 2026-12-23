#!/usr/bin/env bash
# Install the Rust tools (DEPLOYMENT.md, "Rust tools") from releases of AdrianOsoro/belbur-aqua-rust:
#
#   deploy/fetch-rust-tools.sh                         # every tool, at the versions in deploy/rust-tools.versions
#   deploy/fetch-rust-tools.sh bill-checker            # one tool, at its pinned version
#   deploy/fetch-rust-tools.sh bill-checker@0.2.0      # one tool, at another version
#
# For each: downloads the static x86_64 Linux binary and SHA256SUMS, checks the checksum, checks the binary runs
# (with no arguments every tool prints how to use it and exits 1 or 2), then installs it as bin/<tool> with its
# version in bin/<tool>.version. Nothing is replaced if any check fails. Nothing uses a tool until it is switched
# on (see each tool's setting in DEPLOYMENT.md).
#
# The GitHub CLI downloads the releases: signed in (`gh auth login`), or with GH_TOKEN set (in CI, the workflow's
# own token: the repository is public). RUST_TOOLS_DIR overrides where they go (default: bin/ in the app).
set -Eeuo pipefail

APP_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
VERSIONS="$APP_DIR/deploy/rust-tools.versions"
DEST_DIR=${RUST_TOOLS_DIR:-$APP_DIR/bin}
REPO=AdrianOsoro/belbur-aqua-rust

if [ "$(uname -s)-$(uname -m)" != "Linux-x86_64" ]; then
    echo "The releases are built for x86_64 Linux; this is $(uname -s)-$(uname -m)." >&2
    exit 1
fi

pinned() {
    awk -v tool="$1" '$1 == tool { print $2 }' "$VERSIONS"
}

if [ "$#" -eq 0 ]; then
    mapfile -t requests < <(awk '!/^#/ && NF == 2 { print $1 }' "$VERSIONS")
else
    requests=("$@")
fi

mkdir -p "$DEST_DIR"
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

for request in "${requests[@]}"; do
    tool=${request%@*}
    version=$([ "$tool" = "$request" ] && pinned "$tool" || echo "${request#*@}")
    if [ -z "$version" ]; then
        echo "$tool: not in deploy/rust-tools.versions; give a version ($tool@x.y.z)." >&2
        exit 1
    fi
    asset="$tool-x86_64-linux"
    mkdir -p "$WORK/$tool"
    gh release download "$tool-v$version" --repo "$REPO" --dir "$WORK/$tool" --pattern "$asset" --pattern SHA256SUMS
    (cd "$WORK/$tool" && grep " $asset\$" SHA256SUMS | sha256sum --check --strict --quiet)
    chmod 0755 "$WORK/$tool/$asset"

    # It runs: with no arguments it says how to use it (on stderr) and exits 1 or 2, never crashes.
    set +e
    "$WORK/$tool/$asset" > /dev/null 2> "$WORK/$tool/usage.txt" < /dev/null
    status=$?
    set -e
    if { [ "$status" -ne 1 ] && [ "$status" -ne 2 ]; } || ! grep -qi "usage\|set " "$WORK/$tool/usage.txt"; then
        echo "$tool $version did not run as expected (exit $status); nothing was installed." >&2
        exit 1
    fi

    install -m 0755 "$WORK/$tool/$asset" "$DEST_DIR/$tool.new"
    mv -f "$DEST_DIR/$tool.new" "$DEST_DIR/$tool"
    printf '%s\n' "$version" > "$DEST_DIR/$tool.version"
    echo "Installed $tool $version at $DEST_DIR/$tool"
done
