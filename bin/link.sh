#!/bin/bash
# Symlink this repo's cueflag/ folder into a WordPress install's plugins folder.
#   bin/link.sh "/path/to/site/app/public"
set -euo pipefail

repo="$(cd "$(dirname "$0")/.." && pwd)"
site="${1:?Usage: bin/link.sh /path/to/wordpress (the folder holding wp-content)}"
plugins="$site/wp-content/plugins"
target="$plugins/cueflag"

[ -d "$plugins" ] || { echo "No plugins folder at $plugins" >&2; exit 1; }

if [ -L "$target" ]; then
	current="$(readlink "$target")"
	if [ "$current" != "$repo/cueflag" ]; then
		echo "$target already links to $current, not $repo/cueflag" >&2
		exit 1
	fi
	echo "Already linked: $target -> $current"
	exit 0
fi
if [ -e "$target" ]; then
	echo "$target exists and is not a symlink; refusing to replace it." >&2
	exit 1
fi

ln -s "$repo/cueflag" "$target"
echo "Linked $target -> $repo/cueflag"
