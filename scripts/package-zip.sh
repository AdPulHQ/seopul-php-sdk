#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
OUT_DIR="${REPO_ROOT}/release"

EXPECTED_VERSION=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    --version)
      EXPECTED_VERSION="${2#v}"
      shift 2
      ;;
    *)
      echo "Unknown argument: $1" >&2
      exit 1
      ;;
  esac
done

VERSION="$(tr -d '[:space:]' < "${REPO_ROOT}/VERSION")"
if [ -z "${VERSION}" ]; then
  echo "ERROR: VERSION file is empty." >&2
  exit 1
fi

if ! grep -q "public const VERSION = '${VERSION}';" "${REPO_ROOT}/src/Config.php"; then
  echo "ERROR: src/Config.php VERSION constant does not match VERSION (${VERSION})." >&2
  exit 1
fi

if [[ -n "${EXPECTED_VERSION}" && "${EXPECTED_VERSION}" != "${VERSION}" ]]; then
  echo "ERROR: Requested version '${EXPECTED_VERSION}' does not match VERSION '${VERSION}'." >&2
  exit 1
fi

mkdir -p "${OUT_DIR}"
rm -f "${OUT_DIR}"/seopul-php-sdk-*.zip "${OUT_DIR}/SHA256SUMS.txt"

ZIP_NAME="seopul-php-sdk-v${VERSION}.zip"
LATEST_NAME="seopul-php-sdk-latest.zip"
ZIP_PATH="${OUT_DIR}/${ZIP_NAME}"
LATEST_PATH="${OUT_DIR}/${LATEST_NAME}"

STAGE_DIR="$(mktemp -d)"
trap 'rm -rf "${STAGE_DIR}"' EXIT

BUNDLE_ROOT="${STAGE_DIR}/seopul-php-sdk"
mkdir -p "${BUNDLE_ROOT}"

cp "${REPO_ROOT}/config.php" "${BUNDLE_ROOT}/"
cp "${REPO_ROOT}/seopul-gpost.php" "${BUNDLE_ROOT}/"
cp "${REPO_ROOT}/textlink.php" "${BUNDLE_ROOT}/"
cp "${REPO_ROOT}/webhook.php" "${BUNDLE_ROOT}/"
cp "${REPO_ROOT}/composer.json" "${BUNDLE_ROOT}/"
cp "${REPO_ROOT}/README.md" "${BUNDLE_ROOT}/"
cp "${REPO_ROOT}/LICENSE" "${BUNDLE_ROOT}/"
cp "${REPO_ROOT}/VERSION" "${BUNDLE_ROOT}/"
cp -R "${REPO_ROOT}/src" "${BUNDLE_ROOT}/src"
cp -R "${REPO_ROOT}/examples" "${BUNDLE_ROOT}/examples"

find "${BUNDLE_ROOT}" \( -name '.DS_Store' -o -name '.gitkeep' \) -delete

(cd "${STAGE_DIR}" && zip -rq "${ZIP_PATH}" "seopul-php-sdk")
cp -f "${ZIP_PATH}" "${LATEST_PATH}"

(
  cd "${OUT_DIR}"
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "${ZIP_NAME}" "${LATEST_NAME}" > SHA256SUMS.txt
  else
    shasum -a 256 "${ZIP_NAME}" "${LATEST_NAME}" > SHA256SUMS.txt
  fi
)

cat "${OUT_DIR}/SHA256SUMS.txt"
