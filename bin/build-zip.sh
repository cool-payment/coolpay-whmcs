#!/usr/bin/env bash
# Builds the release zip: dist/coolpay-whmcs-<version>.zip
#
# The zip holds the modules/ folder exactly as it is uploaded into the WHMCS root:
#   modules/gateways/coolpay.php
#   modules/gateways/coolpay/            (module classes, lang/, lib/coolpay-php = the bundled CoolPay PHP library)
#   modules/gateways/callback/coolpay.php
# plus README.md, CHANGELOG.md and LICENSE at the top. The library is synced first from the coolpay-php commit pinned
# in bin/coolpay-php.commit (bin/sync-sdk.sh stops when ../coolpay-php is not at that library code) unless
# SKIP_SDK_SYNC=1; either way the bundled copy must name the pinned commit.
#
# Environment:
#   PHP            PHP binary with the zip extension (default: php on PATH, or the plugin lab binary)
#   COOLPAY_PHP    path to the coolpay-php repository (default: ../coolpay-php)
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
LAB_BIN="${HOME}/.local/share/coolpay-plugin-lab/bin"

pick_php() {
  local candidate
  for candidate in "${PHP:-}" "$(command -v php || true)" "${LAB_BIN}/php"; do
    if [[ -n "${candidate}" && -x "${candidate}" ]] && "${candidate}" -r 'exit(class_exists("ZipArchive") ? 0 : 1);'; then
      echo "${candidate}"
      return
    fi
  done
  echo "No PHP with the zip extension found; set PHP=/path/to/php" >&2
  exit 1
}
PHP="$(pick_php)"

if [[ "${SKIP_SDK_SYNC:-0}" != "1" ]]; then
  "${ROOT}/bin/sync-sdk.sh" "${COOLPAY_PHP:-${ROOT}/../coolpay-php}"
fi

PIN="$(tr -d '[:space:]' <"${ROOT}/bin/coolpay-php.commit")"
grep -q "(${PIN:0:7})\$" "${ROOT}/modules/gateways/coolpay/lib/coolpay-php/VERSION" \
  || { echo "The bundled coolpay-php is not the pinned commit ${PIN:0:7}: run bin/sync-sdk.sh" >&2; exit 1; }

VERSION="$(sed -n "s/.*const VERSION = '\([^']*\)'.*/\1/p" "${ROOT}/modules/gateways/coolpay/src/Settings.php" | head -1)"
[[ -n "${VERSION}" ]] || { echo "No VERSION in Settings.php" >&2; exit 1; }

# Entry times in the zip: the HEAD commit time (or SOURCE_DATE_EPOCH), so the same commit builds the same zip.
MTIME="${SOURCE_DATE_EPOCH:-$(git -C "${ROOT}" log -1 --format=%ct 2>/dev/null || true)}"
[[ "${MTIME}" =~ ^[0-9]+$ ]] || { echo "No commit time: build from a git checkout or set SOURCE_DATE_EPOCH" >&2; exit 1; }

STAGE="${ROOT}/build/zip"
ZIP="${ROOT}/dist/coolpay-whmcs-${VERSION}.zip"
rm -rf "${STAGE}"
mkdir -p "${STAGE}" "${ROOT}/dist"
rm -f "${ZIP}"

mkdir -p "${STAGE}/modules/gateways/callback"
cp "${ROOT}/modules/gateways/coolpay.php" "${STAGE}/modules/gateways/"
cp -R "${ROOT}/modules/gateways/coolpay" "${STAGE}/modules/gateways/"
cp "${ROOT}/modules/gateways/callback/coolpay.php" "${STAGE}/modules/gateways/callback/"
cp "${ROOT}/README.md" "${ROOT}/CHANGELOG.md" "${ROOT}/LICENSE" "${STAGE}/"

# Every PHP file must parse.
while IFS= read -r -d '' file; do
  "${PHP}" -l "${file}" >/dev/null || { echo "Syntax error in ${file}" >&2; exit 1; }
done < <(find "${STAGE}" -name '*.php' -print0)

"${PHP}" -r '
$stage = $argv[1];
$zip = new ZipArchive();
if ($zip->open($argv[2], ZipArchive::CREATE | ZipArchive::EXCL) !== true) { fwrite(STDERR, "Cannot create zip\n"); exit(1); }
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS));
$list = [];
foreach ($files as $file) { $list[] = substr($file->getPathname(), strlen($stage) + 1); }
sort($list);
foreach ($list as $name) { $zip->addFile($stage . "/" . $name, $name); $zip->setMtimeName($name, (int) $argv[3]); }
$zip->close();
' "${STAGE}" "${ZIP}" "${MTIME}"

# The zip must hold the three entry points and the bundled library, and nothing from development.
listing="$(unzip -Z1 "${ZIP}")"
for required in modules/gateways/coolpay.php modules/gateways/callback/coolpay.php \
    modules/gateways/coolpay/bootstrap.php modules/gateways/coolpay/lib/coolpay-php/init.php \
    modules/gateways/coolpay/lib/coolpay-php/src/Client.php modules/gateways/coolpay/lang/id.php LICENSE; do
  grep -qx "${required}" <<<"${listing}" || { echo "Missing in zip: ${required}" >&2; exit 1; }
done
if grep -Eq '(^|/)(tests|e2e|vendor|node_modules|\.git)(/|$)|\.env$' <<<"${listing}"; then
  echo "Development files leaked into the zip" >&2
  exit 1
fi

rm -rf "${STAGE}"
echo "${ZIP} ($(wc -c <"${ZIP}") bytes, $(wc -l <<<"${listing}") files)"
