#!/usr/bin/env bash
# SPEC-013 AC2 and AC7 against the development ResourceSpace in docker/:
# fixture F, signed with a test certificate that has expired since and
# without a time-stamp, gets the verdict expired; and ResourceSpace adds the
# two new columns to a c2pa_check_verification table that existed before.
#
# Usage: tests/integration/expired-upload.sh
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

cleanup() {
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
upload() {
    local file="$1" ref code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$file" -o "$tmp/upload.out" -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$file") into $ref returned HTTP $code"
    echo "$ref"
}
col() { rs_sql "SELECT IFNULL($2, 'NULL') FROM c2pa_check_verification WHERE resource = $1"; }
has_column() { [ -n "$(rs_sql "SHOW COLUMNS FROM c2pa_check_verification LIKE '$1'")" ]; }

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

# A table from before SPEC-013: drop the two columns if an earlier run or
# page load added them, so this run sees ResourceSpace add them.
for c in signed_at timestamp_status; do
    if has_column "$c"; then rs_sql "ALTER TABLE c2pa_check_verification DROP COLUMN $c"; fi
done
neither_column() { ! has_column timestamp_status && ! has_column signed_at; }
check "before: the table has neither new column" neither_column

# --- AC2: fixture F ---
r="$(upload "$images/F-signed-expired.jpg")"
check "AC7 ResourceSpace added timestamp_status" has_column timestamp_status
check "AC7 ResourceSpace added signed_at" has_column signed_at
check "AC2 status expired" eq "$(col "$r" status)" "expired"
check "AC2 timestamp_status none" eq "$(col "$r" timestamp_status)" "none"
check "AC2 signed_at NULL" eq "$(col "$r" signed_at)" "NULL"
check "AC2 failure codes: expired and untrusted" eq "$(col "$r" failure_codes | python3 -I -c '
import sys, json
print(",".join(sorted(f["code"] for f in json.loads(sys.stdin.read()))))')" \
    "signingCredential.expired,signingCredential.untrusted"
check "AC2 the privacy scan ran for it" eq "$(rs_sql "SELECT status FROM c2pa_check_privacy WHERE resource = $r")" "done"

# --- AC3: the signed fixture C keeps valid and records none ---
r="$(upload "$images/C-signed.jpg")"
check "AC3 C stays valid" eq "$(col "$r" status)" "valid"
check "AC3 C records timestamp_status none" eq "$(col "$r" timestamp_status)" "none"

check "AC7 no PHP message in the error log" \
    eq "$(new_log_lines "$log_start" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
