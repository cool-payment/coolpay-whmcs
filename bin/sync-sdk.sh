#!/usr/bin/env bash
# Copies coolpay-php (init.php, src/, LICENSE) into the module, so WHMCS needs no Composer.
# Usage: bin/sync-sdk.sh [path to coolpay-php checkout]   (default: ../coolpay-php)
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
SDK=${1:-$ROOT/../coolpay-php}
DEST=$ROOT/modules/gateways/coolpay/lib/coolpay-php
[ -f "$SDK/init.php" ] && [ -d "$SDK/src" ] || { echo "coolpay-php not found at $SDK" >&2; exit 1; }
rm -rf "$DEST"
mkdir -p "$DEST"
cp -R "$SDK/src" "$DEST/src"
cp "$SDK/init.php" "$SDK/LICENSE" "$DEST/"
version=$(sed -n "s/.*const VERSION = '\([^']*\)'.*/\1/p" "$SDK/src/Client.php")
commit=$(git -C "$SDK" rev-parse --short HEAD 2>/dev/null || echo unknown)
printf 'coolpay-php %s (%s)\n' "$version" "$commit" > "$DEST/VERSION"
echo "bundled coolpay-php $version ($commit) into ${DEST#$ROOT/}"
