#!/usr/bin/env bash
# SPEC-012: build the release archive c2pa_check-<version>.zip and its
# checksum file from a git tag of this repository.
#
# Usage: tools/build-release.sh <tag> [output-directory]
#
# The plugin's files come from `git archive <tag>`, never from the working
# tree; the verifier is installed by Composer from the tag's composer.lock
# and pruned (SPEC-001 AC11). Every file gets the tag's commit time and fixed
# permissions, entries are sorted and zip stores no extra fields, so the same
# tag always gives the same bytes. The archive and checksum are moved into
# the output directory only when both are complete. Publishes nothing.
# Needs git, composer, zip, shasum.

set -euo pipefail
export LC_ALL=C TZ=UTC
unset COMPOSER

refuse() { echo "build-release: refused: $1" >&2; exit 1; }

root="$(cd "$(dirname "$0")/.." && pwd -P)"
[ $# -ge 1 ] && [ $# -le 2 ] || refuse "usage: tools/build-release.sh <tag> [output-directory]"
tag="$1"

git -C "$root" rev-parse -q --verify "refs/tags/$tag^{commit}" >/dev/null \
    || refuse "no tag $tag in this repository"
version="$(git -C "$root" show "$tag:plugin/c2pa_check/c2pa_check.yaml" | sed -n 's/^version: *//p')"
[[ "$version" =~ ^[0-9A-Za-z.+-]+$ ]] \
    || refuse "c2pa_check.yaml at $tag has no usable version"
[ "$tag" = "v$version" ] \
    || refuse "tag $tag does not match version $version in c2pa_check.yaml (expected v$version)"

if [ $# -eq 2 ]; then
    [ -d "$2" ] || refuse "output directory $2 does not exist"
    out="$(cd "$2" && pwd -P)"
    case "$out/" in
        "$root"/*) refuse "output directory $2 is inside the working tree of the repository" ;;
    esac
else
    out="$(mktemp -d)"
fi

work="$(mktemp -d)"
trap 'chmod -R u+w "$work" 2>/dev/null; rm -rf "$work"' EXIT

git -C "$root" archive "$tag" plugin/c2pa_check tools/prune-vendor.php | tar -x -C "$work"
(cd "$work/plugin/c2pa_check" && composer install --no-dev --no-interaction --no-progress --quiet) \
    || refuse "composer install failed for $tag"

# zip stores times in steps of two seconds: use the commit time rounded down
# to an even second, so nothing is left to zip's rounding.
seconds="$(git -C "$root" log -1 --format=%ct "$tag^{commit}")"
seconds=$((seconds - seconds % 2))
stamp="$(date -u -d "@$seconds" +%Y%m%d%H%M.%S 2>/dev/null || date -u -r "$seconds" +%Y%m%d%H%M.%S)"
find "$work/plugin/c2pa_check" -type l -exec false {} + \
    || refuse "the plugin tree at $tag contains a link"
find "$work/plugin/c2pa_check" -type d -exec chmod 755 {} +
find "$work/plugin/c2pa_check" -type f -exec chmod 644 {} +
find "$work/plugin/c2pa_check" -exec touch -h -t "$stamp" {} +

name="c2pa_check-$version.zip"
(cd "$work/plugin" && find c2pa_check -type f | sort | zip -q -X -D -9 "$work/$name" -@)
(cd "$work" && shasum -a 256 "$name" > "$name.sha256")

mv -f "$work/$name" "$out/$name"
mv -f "$work/$name.sha256" "$out/$name.sha256" || { rm -f "$out/$name"; refuse "cannot write to $out"; }
echo "$out/$name"
