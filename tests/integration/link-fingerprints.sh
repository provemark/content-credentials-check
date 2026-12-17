#!/usr/bin/env bash
# SPEC-031 AC1, AC2 and AC8 against the development ResourceSpace in docker/:
# an upload stores, per resource, the keyed fingerprints of its serial
# numbers and signer certificates in c2pa_check_link, and the key's id with
# its privacy row; the same value in two files gives the same fingerprint;
# no value and no plain hash is stored or logged; cron makes them anew for a
# resource scanned under another key or older rules; a database error there
# costs neither the verdict nor the findings; deleting a resource deletes
# them. AC7 (no usable key) is a unit test (tests/unit/LinkFingerprintTest.php):
# changing $scramble_key here would change ResourceSpace's own sessions.
#
# Usage: tests/integration/link-fingerprints.sh
# Leaves behind: the uploaded test resources and their rows, except the one
# deleted. The plugin ends deactivated.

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
eq() { [ "$1" = "$2" ] || { echo "     got: '$1'"; return 1; }; }
# equal, and not empty
same() { [ -n "$1" ] && eq "$1" "$2"; }
hex8() { [[ "$1" =~ ^[0-9a-f]{8}$ ]]; }
not() { ! "$@"; }

cleanup() {
    rs_sql "ALTER TABLE c2pa_check_link DROP CONSTRAINT IF EXISTS c2pa_test_refuse" 2>/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
upload() {
    local ref code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$1" -o /dev/null -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$1") into $ref returned HTTP $code"
    echo "$ref"
}
delete() { rs_api "function=delete_resource&param1=$1" >/dev/null; }
cron_run() { docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron-$1.out" 2>&1; }
pcol() { rs_sql "SELECT IFNULL($2, 'NULL') FROM c2pa_check_privacy WHERE resource = $1"; }
# "kind" per row of a resource, sorted, on one line
kinds() { rs_sql "SELECT kind FROM c2pa_check_link WHERE resource = $1 ORDER BY kind" | tr '\n' ' ' | sed 's/ $//'; }
fingerprint() { rs_sql "SELECT hash FROM c2pa_check_link WHERE resource = $1 AND kind = '$2'"; }
all_of() { rs_sql "SELECT CONCAT(kind, ' ', hash, ' ', key_id) FROM c2pa_check_link WHERE resource = $1 ORDER BY kind, hash"; }
# the key's id as the plugin derives it in ResourceSpace; never the key
key_id() {
    # shellcheck disable=SC2016 # PHP code
    docker exec -u www-data "$rs_app" php -r '
        include "/var/www/html/include/boot.php";
        require_once "/var/www/html/plugins/c2pa_check/include/linkability.php";
        $key = c2pa_check_link_key($GLOBALS["scramble_key"] ?? null);
        echo $key === null ? "none" : $key["id"];'
}
# what cron would still select: older rules, or another key
outdated() {
    rs_sql "SELECT COUNT(*) FROM c2pa_check_privacy p JOIN resource r ON r.ref = p.resource
        WHERE r.ref > 0 AND TRIM(IFNULL(r.file_extension, '')) <> '' AND r.archive <> 3
            AND (p.rules_version IS NULL OR p.rules_version < 8 OR p.link_key IS NULL OR p.link_key <> '$1')"
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
log_start="$(log_lines)"
id="$(key_id)"
check "this installation has a usable key" hex8 "$id"

# --- AC1: an upload stores the fingerprints ---
r_d="$(upload "$images/D-signed-personal.jpg")"
check "AC1 the table and its index" eq "$(rs_sql "SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index)
    FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'c2pa_check_link'
    AND index_name = 'c2pa_check_link_kind_hash'")" "kind,hash"
check "AC1 D: a body and a lens number and a certificate, once each" \
    eq "$(kinds "$r_d")" "serial_body serial_lens signer_certificate"
check "AC1 D: fingerprints of 64 hex characters under this key" \
    eq "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_link WHERE resource = $r_d
        AND hash REGEXP '^[0-9a-f]{64}$' AND key_id = '$id'")" "3"
check "AC1 D: the key's id with the privacy row" eq "$(pcol "$r_d" link_key)" "$id"
check "AC1 D: rules version 8" eq "$(pcol "$r_d" rules_version)" "8"
check "AC1 D: the findings as before" eq "$(pcol "$r_d" findings | python3 -I -c 'import json,sys; print(len(json.load(sys.stdin)))')" "8"

# --- AC2: the same value gives the same fingerprint ---
r_d2="$(upload "$images/D-signed-personal.jpg")"
r_b="$(upload "$images/B-exif-personal.jpg")"
r_c="$(upload "$images/C-signed.jpg")"
r_a="$(upload "$images/A-plain.jpg")"
check "AC2 D uploaded again: the same fingerprints" same "$(all_of "$r_d2")" "$(all_of "$r_d")"
check "AC2 B (in its file only): D's body number" same "$(fingerprint "$r_b" serial_body)" "$(fingerprint "$r_d" serial_body)"
check "AC2 B: D's lens number" same "$(fingerprint "$r_b" serial_lens)" "$(fingerprint "$r_d" serial_lens)"
check "AC2 B: no certificate" eq "$(kinds "$r_b")" "serial_body serial_lens"
check "AC2 C: D's certificate, no serial number" same "$(all_of "$r_c")" "$(rs_sql "SELECT CONCAT(kind, ' ', hash, ' ', key_id)
    FROM c2pa_check_link WHERE resource = $r_d AND kind = 'signer_certificate'")"
check "AC1 A, nothing to compare: no row, and the key's id" eq "$(kinds "$r_a") $(pcol "$r_a" link_key)" " $id"

# --- AC1: no value, no plain hash ---
values="TEST-BODY-0001 TEST-LENS-0001"
for v in $values; do
    check "AC1 no plain SHA-256 of $v" eq "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_link
        WHERE hash IN (SHA2('$v', 256), SHA2(LOWER('$v'), 256), SHA2(CONCAT('serial_body\n', '$v'), 256),
            SHA2(CONCAT('serial_lens\n', '$v'), 256))")" "0"
    check "AC1 $v in none of the plugin's tables" eq "$(rs_sql "SELECT
        (SELECT COUNT(*) FROM c2pa_check_link WHERE CONCAT(kind, hash, key_id) LIKE '%$v%')
        + (SELECT COUNT(*) FROM c2pa_check_privacy WHERE CONCAT_WS('|', findings, error, link_key) LIKE '%$v%')")" "0"
done

# --- AC8: a database error costs neither the verdict nor the findings ---
# a constraint that refuses every new resource's rows (a shorter column would be cut short, not
# refused, outside strict mode)
rs_sql "ALTER TABLE c2pa_check_link ADD CONSTRAINT c2pa_test_refuse
    CHECK (resource <= $(rs_sql "SELECT GREATEST(IFNULL(MAX(resource), 0), $r_a) FROM c2pa_check_link"))"
r_err="$(upload "$images/D-signed-personal.jpg")"
rs_sql "ALTER TABLE c2pa_check_link DROP CONSTRAINT c2pa_test_refuse"
check "AC8 refused: the verdict stored" eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $r_err")" "valid"
check "AC8 refused: the findings stored, no key's id" eq "$(pcol "$r_err" status) $(pcol "$r_err" link_key)" "done NULL"
check "AC8 refused: no row" eq "$(kinds "$r_err")" ""

# --- AC8: cron makes them anew ---
for _ in 1 2 3 4 5 6 7 8 9 10 11 12; do
    cron_run settle
    left="$(outdated "$id")"
    echo "# cron: $left resources of older rules or another key left"
    [ "$left" = "0" ] && break
done
check "AC8 the refused one is done by cron" eq "$(kinds "$r_err") $(pcol "$r_err" link_key)" \
    "serial_body serial_lens signer_certificate $id"
expected_d="$(all_of "$r_d")"
rs_sql "DELETE FROM c2pa_check_link WHERE resource IN ($r_d, $r_b)"
rs_sql "UPDATE c2pa_check_privacy SET link_key = '00000000' WHERE resource = $r_d" # as under another key
rs_sql "UPDATE c2pa_check_privacy SET rules_version = 7 WHERE resource = $r_b"
sleep 1
cron_run again
check "AC8 cron completed" grep -q "All tasks complete" "$tmp/cron-again.out"
check "AC8 another key: made anew, the same" same "$(all_of "$r_d")" "$expected_d"
check "AC8 ... with this key's id" eq "$(pcol "$r_d" link_key)" "$id"
check "AC8 older rules: made anew" eq "$(kinds "$r_b") $(pcol "$r_b" rules_version)" "serial_body serial_lens 8"
d_after="$(pcol "$r_d" scanned_at)"
sleep 1
cron_run once-more
check "AC8 not selected in the next run" eq "$(pcol "$r_d" scanned_at)" "$d_after"

# --- AC8: deleting a resource deletes them ---
delete "$r_d2"
check "AC8 the deleted state keeps them" eq "$(kinds "$r_d2")" "serial_body serial_lens signer_certificate"
delete "$r_d2"
check "AC8 the final deletion deletes them" eq "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_link WHERE resource = $r_d2")" "0"
check "AC8 ... and not another's" same "$(all_of "$r_d")" "$expected_d"

new_log="$(new_log_lines "$log_start")"
check "no PHP message in the error log" eq "$(grep -cE 'PHP|c2pa' <<< "$new_log")" "0"
for v in $values; do
    check "AC1 $v not in the error log" eq "$(grep -c "$v" <<< "$new_log")" "0"
done
check "AC1 no fingerprint in the error log" eq "$(grep -c "$(fingerprint "$r_d" serial_body)" <<< "$new_log")" "0"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
