#!/bin/bash
#
# Build the front-end bundle, then zip cueflag/ into ./archives, named with the
# version from the plugin header. The zip unpacks to cueflag/.
#
#   ./compile.sh                  warns and waits for Enter if cueflag/ or src/ has uncommitted changes
#   ./compile.sh --allow-dirty    builds from an uncommitted tree without asking

set -euo pipefail
cd "$(dirname "$0")"

allow_dirty=0
for arg in "$@"; do
	case "$arg" in
		--allow-dirty) allow_dirty=1 ;;
		*) echo "Usage: ./compile.sh [--allow-dirty]" >&2; exit 2 ;;
	esac
done

# A zip should come from committed code, so it can be traced back. Warn, don't refuse.
dirty=$(git status --porcelain -- cueflag src 2>/dev/null || true)
if [ -n "$dirty" ]; then
	echo "Warning: cueflag/ or src/ has uncommitted changes; the zip won't match any commit:" >&2
	printf '%s\n' "$dirty" | sed 's/^/  /' >&2
	if [ "$allow_dirty" -eq 0 ]; then
		if [ -t 0 ]; then
			read -r -p "Press Enter to build anyway, or Ctrl-C to stop. " _
		else
			echo "Not a terminal: pass --allow-dirty to build anyway." >&2
			exit 1
		fi
	fi
fi

# Git ignores these, so the check above can't see them, but the zip would take them.
stray=$(git status --porcelain --ignored=matching -- cueflag 2>/dev/null | grep '^!!' | grep -vE ' cueflag/assets/build/$|\.DS_Store$' || true)
if [ -n "$stray" ]; then
	echo "Files git ignores are in cueflag/, and would go into the zip. Move them out first:" >&2
	printf '%s\n' "$stray" | sed 's/^/  /' >&2
	exit 1
fi

plugin_dir="cueflag"
plugin_file="$plugin_dir/cueflag.php"

version=$(grep -m1 -E '^[[:space:]*]*Version:' "$plugin_file" | sed -E 's/^[[:space:]*]*Version:[[:space:]]*//; s/[[:space:]]*$//' || true)
[ -n "$version" ] || { echo "Could not find a Version: line in $plugin_file" >&2; exit 1; }

constant_version=$(grep -m1 "define( 'CUEFLAG_VERSION'" "$plugin_file" | sed -E "s/.*'CUEFLAG_VERSION', *'([^']*)'.*/\1/" || true)
[ -n "$constant_version" ] || { echo "No CUEFLAG_VERSION define in $plugin_file" >&2; exit 1; }
stable_tag=$(grep -m1 -E '^Stable tag:' "$plugin_dir/readme.txt" | sed -E 's/^Stable tag:[[:space:]]*//; s/[[:space:]]*$//' || true)
[ -n "$stable_tag" ] || { echo "No Stable tag: in $plugin_dir/readme.txt" >&2; exit 1; }
package_version=$(node -p "require('./package.json').version")

status=0
for pair in "CUEFLAG_VERSION:$constant_version" "readme.txt Stable tag:$stable_tag" "package.json:$package_version"; do
	if [ "${pair##*:}" != "$version" ]; then
		echo "Version mismatch: ${pair%:*} is ${pair##*:}, header is $version" >&2
		status=1
	fi
done
[ "$status" -eq 0 ] || exit 1

npm run --silent build

[ -f "$plugin_dir/assets/build/cueflag.js" ] || { echo "Build output missing" >&2; exit 1; }
[ -f "$plugin_dir/assets/build/cueflag-fc.js" ] || { echo "Portal loader build output missing" >&2; exit 1; }
[ -f "$plugin_dir/assets/build/cueflag-upload.js" ] || { echo "Upload module build output missing" >&2; exit 1; }
# Without it the asset URLs carry only the plugin version, and a rebuild would not bust caches.
[ -f "$plugin_dir/assets/build/version" ] || { echo "Build version file missing" >&2; exit 1; }

file_name="cueflag-$version.zip"
mkdir -p archives
rm -f "archives/$file_name"

zip -r "archives/$file_name" "$plugin_dir" -x "*.DS_Store" -x "*/.*" -x "*.map" > /dev/null

echo
echo "Version compiled: $file_name"
echo "Written to:       archives/$file_name"
echo
unzip -Z1 "archives/$file_name"
