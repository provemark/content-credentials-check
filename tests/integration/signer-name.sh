#!/usr/bin/env bash
# SPEC-016, AC1, AC5 and AC7, against the development ResourceSpace in
# docker/: the test signer of fixture C is stored as c2patool reads it, and
# nothing for the unsigned fixture A; cron fills a signed row that has no
# name yet, once, and leaves unsigned rows alone; replacing the file empties
# the name and deleting the resource removes it.
#
# Usage: tests/integration/signer-name.sh
# Leaves behind: one uploaded test resource and its rows. The plugin ends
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
hasnt_re() { ! grep -qiE -- "$2" "$1"; }

cleanup() {
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
# upload <file> [existing resource]
upload() {
    local ref="${2:-}" code
    [ -n "$ref" ] || ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$1" -o "$tmp/upload.out" -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$1") into $ref returned HTTP $code"
    echo "$ref"
}
col() { rs_sql "SELECT IFNULL($2, 'NULL') FROM c2pa_check_verification WHERE resource = $1"; }
signer() { col "$1" "CONCAT(signer_organization, '|', signer_name)"; }
cron_run() {
    docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron-$1.out" 2>&1
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

# the oracle: c2patool's reading of the signer of fixture C
expected="$(c2patool "$images/C-signed.jpg" | python3 -I -c '
import sys, json
d = json.load(sys.stdin)
s = d["manifests"][d["active_manifest"]]["signature_info"]
print(s["issuer"] + "|" + s["common_name"])')"

# --- AC1 ---
c="$(upload "$images/C-signed.jpg")"
a="$(upload "$images/A-plain.jpg")"
check "AC1 c2patool names the test signer" eq "$expected" \
    "C2PA_ResourceSpace TEST|C2PA_ResourceSpace TEST Signer - not trusted"
check "AC1 C: the signer as c2patool reads it" eq "$(signer "$c")" "$expected"
check "AC1 C: the verdict as before" eq "$(col "$c" status)" "valid"
check "AC1 A: read, and empty" eq "$(signer "$a")" "|"

# --- AC5: cron ---
cron_run settle # whatever earlier tests left for the other selections
rs_sql "UPDATE c2pa_check_verification SET signer_organization = NULL, signer_name = NULL WHERE resource IN ($c, $a)"
a_before="$(col "$a" verified_at)"
sleep 1
cron_run fill
check "AC5 cron completed" grep -q "All tasks complete" "$tmp/cron-fill.out"
check "AC5 no PHP error in the cron output" hasnt_re "$tmp/cron-fill.out" "fatal|warning:|notice:|deprecated:"
check "AC5 the signed row has its signer" eq "$(signer "$c")" "$expected"
check "AC5 the unsigned row is not selected" eq "$(col "$a" verified_at)" "$a_before"
c_after="$(col "$c" verified_at)"
sleep 1
cron_run again
check "AC5 the signed row is not selected again" eq "$(col "$c" verified_at)" "$c_after"

# --- AC7 ---
upload "$images/A-plain.jpg" "$c" > /dev/null
check "AC7 replaced by an unsigned file: empty" eq "$(signer "$c")" "|"
upload "$images/C-signed.jpg" "$c" > /dev/null
check "AC7 replaced by a signed file: filled" eq "$(signer "$c")" "$expected"
rs_api "function=delete_resource&param1=$c" > /dev/null # to the deleted state
rs_api "function=delete_resource&param1=$c" > /dev/null # permanently
check "AC7 permanently deleted: no row" \
    eq "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_verification WHERE resource = $c")" "0"

check "no PHP message in the error log" \
    eq "$(new_log_lines "$log_start" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
