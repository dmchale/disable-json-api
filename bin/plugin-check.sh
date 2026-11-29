#!/usr/bin/env bash
# Builds the release copy (working tree minus .distignore) and runs wordpress.org's
# Plugin Check on it, so we check exactly what would go to SVN. Run inside ddev.
# Extra arguments pass through to `wp plugin check`, e.g. --format=csv.
set -euo pipefail
cd "$(dirname "$0")/.."

slug=disable-json-api
build=/tmp/plugin-check-build/$slug
rm -rf "$build"
mkdir -p "$build"
# A clone can keep more exclusions of its own in .git/info/distignore, uncommitted.
extra=()
[ -f .git/info/distignore ] && extra=(--exclude-from=.git/info/distignore)
rsync -a --exclude-from=.distignore "${extra[@]}" ./ "$build/"

echo "Release copy: $build"
find "$build" -type f | sed "s|^$build/|  |" | sort
wp plugin check "$build" --slug="$slug" "$@"
