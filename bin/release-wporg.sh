#!/bin/bash
# Prepare a release for WordPress.org: check it, build it, and lay it out in a copy of the plugin's
# Subversion repository. It never sends anything: it ends by printing the one command that does.
#
#   bin/release-wporg.sh --check                    the checks and the zip only
#   bin/release-wporg.sh /path/to/svn-folder [slug]  and then the Subversion folder (made if it isn't there)
#
# The slug is the plugin's name in its WordPress.org address; "cueflag" when left out.
set -euo pipefail
target="${1:?Usage: bin/release-wporg.sh --check | /path/to/svn-folder [slug]}"
[ "$target" = --check ] || [[ "$target" = /* ]] || target="$PWD/$target"
cd "$(dirname "$0")/.."
slug="${2:-cueflag}"
[[ "$slug" =~ ^[a-z0-9-]+$ ]] || { echo "That isn't a WordPress.org slug: $slug" >&2; exit 1; }
readme=cueflag/readme.txt
header=cueflag/cueflag.php
problems=()
version="$(sed -nE 's/^ \* Version: +([^ ]+) *$/\1/p' "$header")"
[[ "$version" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]] || problems+=("The version in $header isn't a plain number: \"$version\".")
grep -q "^= $version =" "$readme" || problems+=("$readme has no changelog entry for $version.")
grep -q "^## $version" CHANGELOG.md || problems+=("CHANGELOG.md has no entry for $version.")
grep -qi '^= Unreleased' "$readme" && problems+=("$readme still says \"Unreleased\".")
[ "$(wc -c < "$readme")" -le 10240 ] || problems+=("$readme is over 10 KB, which WordPress.org warns about.")
sed -n '/^== Source code ==/,/^== Changelog/p' "$readme" | grep -qE 'https://[^ )]+' || problems+=("$readme doesn't give the address of the source code, which WordPress.org asks for: add it under \"Source code\".")
grep -q 'Update URI:' "$header" && problems+=("$header has an \"Update URI\" line. It keeps WordPress.org from updating the plugin: take it out in the first version published there, not before.")
[ -z "$(git status --porcelain)" ] || problems+=("There are changes that aren't committed.")
for field in 'Requires at least' 'Requires PHP'; do
	a="$(sed -nE "s/^ \* $field: +([^ ]+) *$/\1/p" "$header")"; b="$(sed -nE "s/^$field: +([^ ]+) *$/\1/p" "$readme")"
	[ "$a" = "$b" ] || problems+=("\"$field\" is $a in $header and $b in $readme.")
done
if [ "${#problems[@]}" -gt 0 ]; then
	echo "Not ready to release $version:" >&2; printf ' - %s\n' "${problems[@]}" >&2; exit 1
fi

npm test --silent
npm run --silent typecheck
composer --quiet test
./compile.sh > /dev/null
node bin/licenses.mjs --check > /dev/null
zip="$PWD/archives/cueflag-$version.zip"
echo "Checked and built: $zip"
[ "$target" = --check ] && exit 0

command -v svn > /dev/null || { echo "Subversion isn't installed (on a Mac: brew install subversion)." >&2; exit 1; }
if [ ! -d "$target/.svn" ]; then svn checkout --quiet --depth immediates "https://plugins.svn.wordpress.org/$slug" "$target"; fi
cd "$target"
url="$(svn info --show-item url)"
[ "$url" = "https://plugins.svn.wordpress.org/$slug" ] || { echo "$target is a copy of $url, not of $slug on WordPress.org." >&2; exit 1; }
[ -z "$(svn status)" ] || { echo "$target has changes of its own. Look at them first." >&2; exit 1; }
svn update --quiet --set-depth infinity trunk
svn update --quiet --set-depth immediates tags
[ ! -e "tags/$version" ] || { echo "$version is already on WordPress.org." >&2; exit 1; }
unpacked="$(mktemp -d)"
trap 'rm -rf "$unpacked"' EXIT
unzip -q "$zip" -d "$unpacked"
rsync -rc --delete --exclude=.svn "$unpacked/cueflag/" trunk/
svn status trunk | sed -n 's/^! *//p' | while IFS= read -r gone; do svn delete --quiet "$gone@"; done
svn add --quiet --force trunk
svn copy --quiet trunk "tags/$version"
svn status | sed 's/^/  /'
printf '\nNothing has been sent. Look through %s, then publish with:\n\n  cd "%s" && svn commit --username "YOUR USERNAME" -m "Release %s"\n\nThe username is the one you sign in to WordPress.org with, capitals and spaces included.\n' "$target" "$target" "$version"
