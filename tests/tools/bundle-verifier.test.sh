#!/usr/bin/env bash
# SPEC-001 AC8: tools/bundle-verifier.sh
#
# Builds a small throw-away git repository that looks like the verifier
# (src/, LICENSE, composer.json, a tag, a later commit), so the test does not
# depend on a local checkout of the real verifier.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
script="$root/tools/bundle-verifier.sh"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
listing() { (cd "$1" && find . -type f -exec shasum -a 256 {} \; | sort); }

# --- fake verifier repository ---
repo="$tmp/verifier"
mkdir -p "$repo/src/Sub"
(
    cd "$repo" || exit 1
    git init -q
    git config user.email test@example.test
    git config user.name Test
    printf '<?php\n// A at tag\n' > src/A.php
    printf '<?php\n// B at tag\n' > src/Sub/B.php
    printf 'MIT test licence\n' > LICENSE
    printf '{"name": "test/verifier"}\n' > composer.json
    git add . && git commit -q -m tagged && git tag v1.0.0
    printf '<?php\n// A after tag\n' > src/A.php
    git commit -q -am later
)
tag_commit="$(git -C "$repo" rev-parse 'v1.0.0^{commit}')"
expected="$tmp/expected"
mkdir -p "$expected"
git -C "$repo" archive v1.0.0 src LICENSE | tar -x -C "$expected"

# --- AC8, success: content from the tag, nothing else, VERSION written ---
dest="$tmp/dest-ok"
mkdir -p "$dest" && echo old > "$dest/stale.txt"
if "$script" "$repo" v1.0.0 "$dest" >/dev/null 2>&1; then
    pass "exits 0 for an existing tag on a clean checkout"
else
    fail "exits 0 for an existing tag on a clean checkout"
fi
if diff -r "$expected/src" "$dest/src" >/dev/null 2>&1; then
    pass "src/ is byte-identical to src/ at the tag (not the working tree)"
else
    fail "src/ is byte-identical to src/ at the tag (not the working tree)"
fi
if cmp -s "$expected/LICENSE" "$dest/LICENSE"; then pass "LICENSE copied"; else fail "LICENSE copied"; fi
if [ "$(cat "$dest/VERSION" 2>/dev/null)" = "$(printf 'tag: v1.0.0\ncommit: %s' "$tag_commit")" ]; then
    pass "VERSION holds the tag and the full commit hash"
else
    fail "VERSION holds the tag and the full commit hash"
fi
extra="$(cd "$dest" 2>/dev/null && find . -mindepth 1 -maxdepth 1 | sort | tr '\n' ' ')"
if [ "$extra" = "./LICENSE ./VERSION ./src " ]; then
    pass "only src/, LICENSE and VERSION in the destination"
else
    fail "only src/, LICENSE and VERSION in the destination (found: $extra)"
fi

# --- AC8, unknown tag: non-zero, destination unchanged ---
dest="$tmp/dest-badtag"
mkdir -p "$dest" && echo old > "$dest/keep.txt"
before="$(listing "$dest")"
if "$script" "$repo" v9.9.9 "$dest" >/dev/null 2>&1; then
    fail "exits non-zero for an unknown tag"
else
    pass "exits non-zero for an unknown tag"
fi
if [ "$(listing "$dest")" = "$before" ]; then
    pass "destination unchanged after an unknown tag"
else
    fail "destination unchanged after an unknown tag"
fi

# --- AC8, uncommitted changes: non-zero, destination unchanged ---
printf '<?php\n// local edit\n' > "$repo/src/Sub/B.php"
dest="$tmp/dest-dirty"
mkdir -p "$dest" && echo old > "$dest/keep.txt"
before="$(listing "$dest")"
if "$script" "$repo" v1.0.0 "$dest" >/dev/null 2>&1; then
    fail "exits non-zero for a checkout with uncommitted changes"
else
    pass "exits non-zero for a checkout with uncommitted changes"
fi
if [ "$(listing "$dest")" = "$before" ]; then
    pass "destination unchanged after a dirty checkout"
else
    fail "destination unchanged after a dirty checkout"
fi

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
