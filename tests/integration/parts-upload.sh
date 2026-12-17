#!/usr/bin/env bash
# SPEC-001 amendment 6, AC16 and AC17, against the development ResourceSpace
# in docker/: a file judged by its parts gets parts_only 1 and is not called
# unchanged on its page; without a required part it does not verify.
#
# Activates the plugin, uploads the N fixtures through the API
# (create_resource, upload_multipart), reads c2pa_check_verification and
# fetches the resource pages.
#
# Usage: tests/integration/parts-upload.sh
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
lacks() { ! contains "$1" "$2"; }

cleanup() {
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }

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

page() { curl -s -b "$admin_jar" "$rs_url/pages/view.php?ref=$1"; }

# --- AC16: complete ---
r="$(upload "$images/N-signed-parts.jpg")"
check "AC16 complete: status valid" eq "$(col "$r" status)" "valid"
check "AC16 complete: parts_only 0" eq "$(col "$r" parts_only)" "0"
check "AC16 complete: its page says it has not changed" contains "$(page "$r")" "the file has not changed since it was signed"

# --- AC16: without the optional part ---
r="$(upload "$images/N-signed-optional-gone.jpg")"
html="$(page "$r")"
check "AC16 optional part gone: status valid" eq "$(col "$r" status)" "valid"
check "AC16 optional part gone: parts_only 1" eq "$(col "$r" parts_only)" "1"
check "AC16 optional part gone: verifier_version is the locked one" \
    eq "$(col "$r" verifier_version)" "$(rs_locked_verifier_version)"
check "AC16 optional part gone: its page says so" contains "$html" "The file as a whole is not as it was signed"
check "AC16 optional part gone: not called unchanged" lacks "$html" "has not changed since it was signed"

# --- AC17: without the required part ---
r="$(upload "$images/N-signed-required-gone.jpg")"
check "AC17 status invalid" eq "$(col "$r" status)" "invalid"
check "AC17 parts_only 0" eq "$(col "$r" parts_only)" "0"
check "AC17 failure codes contain assertion.multiAssetHash.missingPart" \
    contains "$(codes "$r")" "assertion.multiAssetHash.missingPart"
check "AC17 its page shows the code" contains "$(page "$r")" "assertion.multiAssetHash.missingPart"

php_log="$(new_log_lines "$log_start" | grep -E 'PHP|c2pa' || true)"
check "no new PHP error-log entries" eq "$php_log" ""
[ -n "$php_log" ] && echo "$php_log"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
