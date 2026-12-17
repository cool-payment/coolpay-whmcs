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
# A release is built from a clean checkout only: the build stops when the working tree has changes (also after the
# SDK sync), names the HEAD commit in the zip comment, and stops when any file in the zip contains the build root,
# "/home/" or "/tmp/" (no build path or home directory may ship).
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

# The tree must be clean, after the sync too (a sync that changes the bundled library is a change to commit first).
DIRTY="$(git -C "${ROOT}" status --porcelain --untracked-files=all)"
[[ -z "${DIRTY}" ]] || { printf 'The working tree has changes; commit or stash them before a release build:\n%s\n' "${DIRTY}" >&2; exit 1; }
HEAD_SHA="$(git -C "${ROOT}" rev-parse HEAD)"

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
$zip->setArchiveComment($argv[4]);
$zip->close();
' "${STAGE}" "${ZIP}" "${MTIME}" "coolpay-whmcs ${VERSION} built from commit ${HEAD_SHA}"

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

# No file in the zip may name the build root, a home directory, or /tmp (read back from the finished zip).
"${PHP}" -r '
$zip = new ZipArchive();
if ($zip->open($argv[1]) !== true) { fwrite(STDERR, "Cannot read zip\n"); exit(1); }
$bad = 0;
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = $zip->getNameIndex($i);
    $data = $name . "\n" . $zip->getFromIndex($i);
    foreach ([$argv[2], "/home/", "/tmp/"] as $needle) {
        if (strpos($data, $needle) !== false) { fwrite(STDERR, "Build path in zip: " . $name . " contains " . ($needle === $argv[2] ? "the build root" : $needle) . "\n"); $bad++; }
    }
}
$comment = (string) $zip->getArchiveComment();
if (strpos($comment, $argv[2]) !== false || strpos($comment, "/home/") !== false || strpos($comment, "/tmp/") !== false) { fwrite(STDERR, "Build path in the zip comment\n"); $bad++; }
exit($bad === 0 ? 0 : 1);
' "${ZIP}" "${ROOT}" || { rm -f "${ZIP}"; exit 1; }

rm -rf "${STAGE}"
echo "${ZIP} ($(wc -c <"${ZIP}") bytes, $(wc -l <<<"${listing}") files, commit ${HEAD_SHA})"
