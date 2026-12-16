#!/usr/bin/env bash
# Copies coolpay-php (init.php, src/, LICENSE) into the module, so WHMCS needs no Composer.
# Usage: bin/sync-sdk.sh [path to coolpay-php checkout]   (default: ../coolpay-php)
#
# The files come from the commit pinned in bin/coolpay-php.commit (git archive, never the working tree), so the
# bundle is always exactly that commit. The script stops when the checkout lacks the pinned commit, or when its
# HEAD changes the bundled files (src/, init.php, LICENSE) since the pin: a newer library is never picked up
# silently. To move to a newer library: write its full commit into bin/coolpay-php.commit, sync, test, commit.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
SDK=${1:-$ROOT/../coolpay-php}
DEST=$ROOT/modules/gateways/coolpay/lib/coolpay-php
PIN=$(tr -d '[:space:]' <"$ROOT/bin/coolpay-php.commit")
BUNDLED=(src init.php LICENSE)

[[ "$PIN" =~ ^[0-9a-f]{40}$ ]] || { echo "bin/coolpay-php.commit must hold a full commit id" >&2; exit 1; }
git -C "$SDK" rev-parse --git-dir >/dev/null 2>&1 || { echo "coolpay-php git checkout not found at $SDK" >&2; exit 1; }
git -C "$SDK" cat-file -e "$PIN^{commit}" 2>/dev/null || { echo "coolpay-php at $SDK has no commit $PIN (the pin)" >&2; exit 1; }
head=$(git -C "$SDK" rev-parse HEAD)
if [[ "$head" != "$PIN" ]] && ! git -C "$SDK" diff --quiet "$PIN" "$head" -- "${BUNDLED[@]}"; then
  echo "coolpay-php HEAD ${head:0:7} changes the library since the pinned ${PIN:0:7}: check out the pin or update bin/coolpay-php.commit" >&2
  exit 1
fi

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
git -C "$SDK" archive --format=tar "$PIN" -- "${BUNDLED[@]}" | tar -x -C "$TMP"
version=$(sed -n "s/.*const VERSION = '\([^']*\)'.*/\1/p" "$TMP/src/Client.php")
[[ -n "$version" ]] || { echo "No VERSION in coolpay-php src/Client.php" >&2; exit 1; }
rm -rf "$DEST"
mkdir -p "$DEST"
cp -R "$TMP/src" "$DEST/src"
cp "$TMP/init.php" "$TMP/LICENSE" "$DEST/"
printf 'coolpay-php %s (%s)\n' "$version" "${PIN:0:7}" >"$DEST/VERSION"
echo "bundled coolpay-php $version (${PIN:0:7}) into ${DEST#"$ROOT"/}"
