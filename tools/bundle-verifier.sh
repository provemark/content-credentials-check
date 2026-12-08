#!/usr/bin/env bash
# Bundle provemark/c2pa-verifier into the plugin (SPEC-001).
#
# Usage: tools/bundle-verifier.sh <verifier-checkout> <tag> [destination]
#   destination defaults to plugin/c2pa_check/lib/c2pa-verifier
#
# Takes src/ and LICENSE from the tag with `git archive` (never from the
# working tree), writes VERSION with the tag and the full commit hash, and
# replaces the destination only when everything succeeded. Refuses an
# unknown tag or a checkout with uncommitted changes.

set -euo pipefail

if [ $# -lt 2 ] || [ $# -gt 3 ]; then
    echo "usage: $0 <verifier-checkout> <tag> [destination]" >&2
    exit 2
fi

checkout="$1"
tag="$2"
root="$(cd "$(dirname "$0")/.." && pwd)"
dest="${3:-$root/plugin/c2pa_check/lib/c2pa-verifier}"

git -C "$checkout" rev-parse --git-dir >/dev/null 2>&1 \
    || { echo "not a git checkout: $checkout" >&2; exit 1; }

git -C "$checkout" rev-parse -q --verify "refs/tags/$tag" >/dev/null \
    || { echo "unknown tag: $tag" >&2; exit 1; }

if [ -n "$(git -C "$checkout" status --porcelain)" ]; then
    echo "checkout has uncommitted changes: refusing" >&2
    exit 1
fi

commit="$(git -C "$checkout" rev-parse "$tag^{commit}")"

parent="$(dirname "$dest")"
mkdir -p "$parent"
staging="$(mktemp -d "$parent/.bundle-XXXXXX")"
trap 'rm -rf "$staging"' EXIT

git -C "$checkout" archive "$tag" src LICENSE | tar -x -C "$staging"
[ -d "$staging/src" ] && [ -f "$staging/LICENSE" ] \
    || { echo "tag $tag has no src/ or no LICENSE" >&2; exit 1; }
printf 'tag: %s\ncommit: %s\n' "$tag" "$commit" > "$staging/VERSION"

rm -rf "$dest"
mv "$staging" "$dest"
trap - EXIT

echo "bundled $tag ($commit) into $dest"
