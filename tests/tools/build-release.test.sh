#!/usr/bin/env bash
# SPEC-012 AC2-AC6: tools/build-release.sh builds the release archive from a
# git tag. Runs on a temporary clone of this repository with temporary tags,
# never on the repository itself; needs git, composer, zip, unzip, python3.
#
# Usage: tests/tools/build-release.test.sh

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
tmp="$(mktemp -d)"
trap 'chmod -R u+w "$tmp" 2>/dev/null; rm -rf "$tmp"' EXIT
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
empty_dir() { [ -z "$(ls -A "$1")" ]; }

# A clone of HEAD, with the working tree's build script and prune step, so
# the test runs the code under development.
repo="$tmp/repo"
git clone -q "$root" "$repo"
cp "$root/tools/build-release.sh" "$repo/tools/build-release.sh" 2>/dev/null
cp "$root/tools/prune-vendor.php" "$repo/tools/prune-vendor.php"
gitc() { git -C "$repo" -c user.name=Test -c user.email=test@example.test "$@"; }
version="$(sed -n 's/^version: *//p' "$repo/plugin/c2pa_check/c2pa_check.yaml")"
tag="v$version"
gitc tag "$tag"
build() { (cd "$repo" && bash tools/build-release.sh "$@"); }
# Local changes that must not get into the archive: built from the tag only.
echo "untracked (test)" > "$repo/plugin/c2pa_check/untracked.txt"
echo "// local change (test)" >> "$repo/plugin/c2pa_check/include/report.php"

zipname="c2pa_check-$version.zip"
out1="$tmp/out1"; out2="$tmp/out2"; mkdir "$out1" "$out2"

build "$tag" "$out1" >"$tmp/build1.log" 2>&1; status1=$?
sleep 2
# The second build under another umask, as on a machine with other settings.
(umask 002 && build "$tag" "$out2") >"$tmp/build2.log" 2>&1; status2=$?
check "builds succeed (exit $status1, $status2)" [ "$status1$status2" = 00 ]
check "the output is the archive and its checksum" \
    [ "$(cd "$out1" && find . -mindepth 1 | LC_ALL=C sort | tr '\n' ' ')" = "./$zipname ./$zipname.sha256 " ]

# --- AC2: exactly the plugin ---
x="$tmp/x"; mkdir "$x"
unzip -q "$out1/$zipname" -d "$x" 2>/dev/null
ref="$tmp/ref"; mkdir "$ref"
git -C "$repo" archive "$tag" plugin/c2pa_check | tar -x -C "$ref"
check "AC2 one top-level directory c2pa_check/" \
    [ "$(unzip -Z1 "$out1/$zipname" | cut -d/ -f1 | sort -u)" = "c2pa_check" ]
check "AC2 the plugin files are those of git archive, byte for byte" \
    diff -r -x vendor "$ref/plugin/c2pa_check" "$x/c2pa_check"
check "AC2 every git archive file is in the archive" \
    [ "$(cd "$ref/plugin" && find c2pa_check -type f | LC_ALL=C sort)" = \
      "$(unzip -Z1 "$out1/$zipname" | grep -v '^c2pa_check/vendor/' | grep -v '/$' | LC_ALL=C sort)" ]
check "AC2 vendor holds only autoload.php, composer/ and the pruned verifier" \
    [ -z "$(unzip -Z1 "$out1/$zipname" | grep '^c2pa_check/vendor/' | grep -v '/$' \
        | grep -vE '^c2pa_check/vendor/(autoload\.php|composer/[^/]+|provemark/c2pa-verifier/(LICENSE|composer\.json|src/.+))$')" ]
verifier_there() {
    local v="$x/c2pa_check/vendor"
    [ -f "$v/autoload.php" ] && [ -f "$v/provemark/c2pa-verifier/LICENSE" ] \
        && [ -f "$v/provemark/c2pa-verifier/composer.json" ] && [ -d "$v/provemark/c2pa-verifier/src" ]
}
check "AC2 autoload.php and the verifier's src/, LICENSE and composer.json are there" verifier_there
check "AC2 no vendor/bin" [ ! -e "$x/c2pa_check/vendor/bin" ]
digest_expected="$(sed -n "s/.*SRC_TREE_DIGEST = '\([0-9a-f]*\)'.*/\1/p" "$repo/tests/unit/DependencyTest.php")"
digest="$(cd "$x/c2pa_check/vendor/provemark/c2pa-verifier/src" \
    && find . -type f | sed 's#^\./##' | while read -r f; do printf '%s  %s\n' "$(shasum -a 256 "$f" | cut -d' ' -f1)" "$f"; done \
    | LC_ALL=C sort | shasum -a 256 | cut -d' ' -f1)"
check "AC2 the verifier's src/ matches the pinned digest" [ "${digest_expected:-none}" = "$digest" ]
python3 -I - "$out1/$zipname" > "$tmp/entries.txt" <<'PY'
import sys, zipfile, stat
for i in zipfile.ZipFile(sys.argv[1]).infolist():
    mode = i.external_attr >> 16
    print("\t".join([i.filename, oct(mode), "link" if stat.S_ISLNK(mode) else "file",
                     str(len(i.extra)), "%04d-%02d-%02d %02d:%02d:%02d" % i.date_time]))
PY
# Guard: the checks on entries below pass only on a real listing.
check "the archive lists entries" [ -s "$tmp/entries.txt" ]
check "AC2 no links" [ -z "$(awk -F'\t' '$3 == "link"' "$tmp/entries.txt")" ]
check "AC2 no tests, no .git, nothing from outside the plugin" \
    [ -z "$(unzip -Z1 "$out1/$zipname" | grep -E '(^|/)(\.git|tests?)(/|$)|^c2pa_check/(\.\.|/)')" ]

# --- AC3: reproducible ---
check "AC3 two builds give the same archive" cmp -s "$out1/$zipname" "$out2/$zipname"
check "AC3 and the same checksum file" cmp -s "$out1/$zipname.sha256" "$out2/$zipname.sha256"
commit_time_even() { # the tag's commit time, rounded down to an even second, UTC
    local s; s="$(git -C "$repo" log -1 --format=%ct "$tag")"; s=$((s - s % 2))
    date -u -d "@$s" '+%Y-%m-%d %H:%M:%S' 2>/dev/null || date -u -r "$s" '+%Y-%m-%d %H:%M:%S'
}
check "AC3 file times are the tag's commit time" \
    [ "$(cut -f5 "$tmp/entries.txt" | sort -u)" = "$(commit_time_even)" ]
check "AC3 fixed permissions (files 644, directories 755)" \
    [ -z "$(awk -F'\t' '$2 != "0o100644" && $2 != "0o40755"' "$tmp/entries.txt")" ]

# --- AC4: checksum file ---
check "AC4 one line in sha256sum format" \
    grep -qxE "[0-9a-f]{64}  $zipname" "$out1/$zipname.sha256"
check "AC4 shasum -a 256 -c accepts it" \
    bash -c "cd '$out1' && shasum -a 256 -c '$zipname.sha256' >/dev/null"

# --- AC6: nothing private ---
check "AC6 no extra fields (owner, local times)" [ -z "$(awk -F'\t' '$4 != "0"' "$tmp/entries.txt")" ]
not_private() {
    grep -rqF -e "$tmp" -e "$HOME" -e "$repo" "$x" && return 1
    [ -n "${USER:-}" ] && grep -rqwF "$USER" "$x" && return 1
    grep -rqwF "$(hostname)" "$x" && return 1
    return 0
}
check "AC6 no build paths, \$HOME, user or host name in any file" not_private

# --- AC5: refusals leave nothing ---
refused() { # name, expected message part, args...
    local name="$1" part="$2" o="$tmp/refuse-$RANDOM"; shift 2
    mkdir "$o"
    local output status
    output="$(build "$@" "$o" 2>&1)"; status=$?
    check "AC5 $name: refused" [ "$status" -ne 0 ]
    check "AC5 $name: says why" grep -qi -- "$part" <<< "$output"
    check "AC5 $name: nothing left behind" empty_dir "$o"
}
refused "unknown tag" "v9.9.9" v9.9.9
gitc tag v0.0.0-wrong
refused "tag name not v<version>" "version" v0.0.0-wrong
inside="$repo/plugin/out"; mkdir "$inside"
output="$(build "$tag" "$inside" 2>&1)"; status=$?
check "AC5 output inside the working tree: refused" [ "$status" -ne 0 ]
check "AC5 output inside the working tree: says why" grep -qi "working tree" <<< "$output"
check "AC5 output inside the working tree: nothing left behind" empty_dir "$inside"
rmdir "$inside"
# A tagged commit whose composer.lock is broken.
sed -i.bak 's/^version: .*/version: 0.9.9/' "$repo/plugin/c2pa_check/c2pa_check.yaml"
printf '{ broken\n' > "$repo/plugin/c2pa_check/composer.lock"
rm -f "$repo/plugin/c2pa_check/c2pa_check.yaml.bak"
gitc commit -qam "broken lock (test)"
gitc tag v0.9.9
refused "failing composer install" "composer" v0.9.9
check "AC5 a missing output directory is refused and not created" \
    bash -c "cd '$repo' && ! bash tools/build-release.sh '$tag' '$tmp/does-not-exist' >/dev/null 2>&1 && [ ! -e '$tmp/does-not-exist' ]"

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
