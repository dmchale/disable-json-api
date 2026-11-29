#!/usr/bin/env bash
# Builds the release zip (working tree minus .distignore, same copy as plugin-check.sh) for a GitHub release.
# The folder inside is disable-json-api/, so uploading it in WordPress replaces 1.x instead of installing beside it.
# Runs in WSL (where gh is, for the release) or inside ddev (bin/upgrade-test.sh uploads it). Prints the zip's path.
set -euo pipefail
cd "$(dirname "$0")/.."

slug=disable-json-api
version=$(sed -n 's/^ \* Version: *//p' disable-json-api.php)
out=${TMPDIR:-/tmp}/$slug-release
rm -rf "$out"
mkdir -p "$out/$slug"
# A clone can keep more exclusions of its own in .git/info/distignore, uncommitted.
extra=()
[ -f .git/info/distignore ] && extra=(--exclude-from=.git/info/distignore)
rsync -a --exclude-from=.distignore "${extra[@]}" ./ "$out/$slug/"

zip="$out/$slug-$version.zip"
(cd "$out" && python3 -I -m zipfile -c "$zip" "$slug")
echo "$zip"
