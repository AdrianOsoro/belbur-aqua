#!/usr/bin/env bash
# Install the Rust statement reader. Kept for older notes and CI: deploy/fetch-rust-tools.sh does every tool.
#
#   deploy/fetch-statement-reader.sh            # the version pinned in deploy/rust-tools.versions
#   deploy/fetch-statement-reader.sh 0.2.0      # another version
set -Eeuo pipefail

HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
exec "$HERE/fetch-rust-tools.sh" "statement-reader${1:+@$1}"
