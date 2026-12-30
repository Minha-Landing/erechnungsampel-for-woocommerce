#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SLUG="erechnungsampel-for-woocommerce"
OUT_DIR="${ROOT_DIR}/dist"
STAGE_DIR="$(mktemp -d)"
trap 'rm -rf "${STAGE_DIR}"' EXIT

mkdir -p "${OUT_DIR}" "${STAGE_DIR}/${SLUG}"

# Copy all runtime files excluding .distignore entries.
rsync -a \
	--chmod=D755,F644 \
	--exclude-from="${ROOT_DIR}/.distignore" \
	"${ROOT_DIR}/" \
	"${STAGE_DIR}/${SLUG}/"

ZIP_PATH="${OUT_DIR}/${SLUG}.zip"
rm -f "${ZIP_PATH}"
(cd "${STAGE_DIR}" && zip -rq "${ZIP_PATH}" "${SLUG}")

echo "Built ${ZIP_PATH} ($(du -h "${ZIP_PATH}" | cut -f1))"
unzip -l "${ZIP_PATH}"
