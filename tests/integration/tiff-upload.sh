#!/usr/bin/env bash
# SPEC-001 amendment 4, AC15, against the development ResourceSpace in
# docker/: a signed test TIFF is verified like a signed JPEG, and the same
# TIFF with one byte of image data changed does not verify.
#
# Activates the plugin, uploads the two TIFF fixtures through the API
# (create_resource, upload_multipart) and reads c2pa_check_verification.
#
# Usage: tests/integration/tiff-upload.sh
# Leaves behind: the uploaded test resources and their rows. The plugin ends
# deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
contains() { grep -qF -- "$2" <<< "$1"; }

cleanup() {
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }

# upload <file>: upload through the API into a new resource; prints the ref.
upload() {
    local file="$1" ref code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$file" -o "$tmp/upload.out" -w '%{http_code}')"
    if [ "$code" != "204" ]; then
        fail "upload of $(basename "$file") into $ref returned HTTP $code"
    fi
    echo "$ref"
}

col() { rs_sql "SELECT IFNULL($2, 'NULL') FROM c2pa_check_verification WHERE resource = $1"; }
codes() {
    col "$1" failure_codes | python3 -I -c '
import sys, json
print(",".join(f["code"] for f in json.loads(sys.stdin.read())))'
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

# --- AC15: signed TIFF ---
r="$(upload "$images/E-signed.tif")"
check "AC15 status valid" eq "$(col "$r" status)" "valid"
check "AC15 has_manifest 1" eq "$(col "$r" has_manifest)" "1"
check "AC15 format tiff" eq "$(col "$r" format)" "tiff"
check "AC15 failure codes: signingCredential.untrusted only" eq "$(codes "$r")" "signingCredential.untrusted"
check "AC15 file_sha256 is the fixture's" eq "$(col "$r" file_sha256)" "$(sha "$images/E-signed.tif")"
check "AC15 verifier_version is the locked one" eq "$(col "$r" verifier_version)" "$(rs_locked_verifier_version)"

# --- AC15: the same TIFF, one byte of image data changed ---
r="$(upload "$images/E-signed-changed.tif")"
check "AC15 changed: status invalid" eq "$(col "$r" status)" "invalid"
check "AC15 changed: format tiff" eq "$(col "$r" format)" "tiff"
check "AC15 changed: failure codes contain assertion.dataHash.mismatch" \
    contains "$(codes "$r")" "assertion.dataHash.mismatch"

# ResourceSpace's preview step runs ImageMagick, whose libtiff warns about
# the unknown tag 52545 (the C2PA store) on stderr, which Apache logs. Those
# lines are not the plugin's: only PHP entries are checked; the others are
# counted.
new_log="$(new_log_lines "$log_start")"
php_log="$(grep -E 'PHP|c2pa' <<< "$new_log" || true)"
check "no new PHP error-log entries" eq "$php_log" ""
[ -n "$php_log" ] && echo "$php_log"
echo "#    other new error-log lines (ImageMagick on tag 52545): $(grep -c . <<< "$new_log" | tr -d ' ') total, $(grep -c 'tag 52545' <<< "$new_log" | tr -d ' ') naming the tag"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
