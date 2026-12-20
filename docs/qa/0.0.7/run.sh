#!/usr/bin/env bash
# Run only the supplemental tests against an isolated copy of the release.
# Use WP_MEM_REPO=/path/to/wp-mem when running from outside the repository.
set -euo pipefail
umask 077
here=$(cd "$(dirname "$0")" && pwd)
repo=$(git -C "${WP_MEM_REPO:-$here}" rev-parse --show-toplevel)
sha=9ac7006d6375a79be05e0f829fcea72a1dc3d995
git -C "$repo" cat-file -e "$sha^{commit}"
test "$(shasum -a 256 "$here/fixtures/atlas.zip" | cut -d ' ' -f1)" = 55cb27fdcd401a304c3df32a471993a13821028fd8d835f069a4d284e53fb073
for name in node npm php python3 pandoc unzip curl; do command -v "$name" >/dev/null; done
target=$(mktemp -d "${TMPDIR:-/tmp}/wp-mem-qa.XXXXXXXX")
printf 'Isolated release and local results in %s\n' "$target"
mkdir -p "$target/source" "$target/run"
git -C "$repo" archive "$sha" | tar -xf - -C "$target/source"
cp "$here/fixtures/atlas.zip" "$target/run/original.zip"
cp "$here"/tests/qa-*.spec.mjs "$target/source/tests/e2e/"
cd "$target/source/tests/e2e"
# Reuse only the downloaded archives. Release setup verifies their hashes.
cache=$repo/tests/e2e/.cache
mkdir -p .cache
for path in "$cache"/wordpress-7.2.zip "$cache"/sqlite-database-integration.3.2.1.zip; do
    if [[ -f "$path" ]]; then cp "$path" .cache/; fi
done
npm ci --prefer-offline --ignore-scripts --no-audit --no-fund
./node_modules/.bin/playwright install --only-shell chromium
export PLAYWRIGHT_JSON_OUTPUT_NAME="$target/run/results.json"
./node_modules/.bin/playwright test 'qa-.*[.]spec[.]mjs' --reporter=list,json --workers=3 --output="$target/run/results" "$@"
