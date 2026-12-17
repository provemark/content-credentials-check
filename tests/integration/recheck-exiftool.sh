#!/usr/bin/env bash
# SPEC-011 AC1-AC3, AC6 and AC7 against the development ResourceSpace in docker/:
# a privacy row read with another ExifTool version is read again by
# ResourceSpace's cron job (batch/cron.php), keeping its manifest findings and
# leaving the verification row alone; a privacy row with nothing to take over
# gets the whole check; the next run leaves both alone.
#
# A first cron run checks whatever the database still holds from earlier
# runs, so that the runs measured here start from a settled library.
#
# Usage: tests/integration/recheck-exiftool.sh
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
not() { ! "$@"; }

cleanup() {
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
privacy() {
    rs_sql "SELECT status, findings, manifest_scanned, IFNULL(error, ''), exiftool_version
            FROM c2pa_check_privacy WHERE resource = $1"
}
verification() {
    rs_sql "SELECT status, has_manifest, format, failure_codes, IFNULL(error, ''), file_sha256, file_size,
                   verifier_version, verified_at
            FROM c2pa_check_verification WHERE resource = $1"
}
scanned() { rs_sql "SELECT scanned_at FROM c2pa_check_privacy WHERE resource = $1"; }
cron_run() {
    docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron-$1.out" 2>&1
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
installed="$(docker exec "$rs_app" exiftool -ver)"

cron_run settle
check "settled: no privacy row from another ExifTool version left" eq \
    "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_privacy p JOIN resource r ON r.ref = p.resource
               WHERE TRIM(IFNULL(r.file_extension, '')) <> '' AND r.archive <> 3
               AND (p.exiftool_version IS NULL OR p.exiftool_version <> '$installed')")" "0"
log_start="$(log_lines)"

# --- AC1: D read by an older ExifTool that found nothing in the file ---
ref_d="$(upload "$images/D-signed-personal.jpg")"
r_old="$(upload "$images/D-signed-personal.jpg")"
manifest_only="$(rs_sql "SELECT findings FROM c2pa_check_privacy WHERE resource = $r_old" | python3 -I -c '
import sys, json
print(json.dumps([f for f in json.loads(sys.stdin.read()) if f["where"] != "file"], separators=(",", ":")))')"
check "AC1 D has manifest findings to keep" not eq "$manifest_only" "[]"
rs_sql "UPDATE c2pa_check_privacy SET findings = '$manifest_only', exiftool_version = '12.00',
        scanned_at = '2026-01-01 00:00:00' WHERE resource = $r_old"
old_verification="$(verification "$r_old")"

# --- AC3: B whose privacy row is an error: nothing to take over ---
ref_b="$(upload "$images/B-exif-personal.jpg")"
r_err="$(upload "$images/B-exif-personal.jpg")"
rs_sql "UPDATE c2pa_check_privacy SET status = 'error', findings = NULL, error = 'exiftool_failed',
        exiftool_version = '12.00' WHERE resource = $r_err;
        UPDATE c2pa_check_verification SET verified_at = '2026-01-01 00:00:00' WHERE resource = $r_err"

# --- AC6: the setup page names the two resources ---
exiftool_on_page() {
    curl -s -b "$admin_jar" "$rs_url/plugins/c2pa_check/pages/setup.php" \
        | grep -oE 'data-c2pa-exiftool-outdated="[^"]*"' || true
}
check "AC6 setup page: 2 resources read with another ExifTool version" \
    eq "$(exiftool_on_page)" 'data-c2pa-exiftool-outdated="2"'

sleep 1
cron_run recheck
check "AC1 D's privacy row equals an upload's" eq "$(privacy "$r_old")" "$(privacy "$ref_d")"
check "AC1 it records the installed ExifTool version" eq \
    "$(rs_sql "SELECT exiftool_version FROM c2pa_check_privacy WHERE resource = $r_old")" "$installed"
check "AC1 D's verification row is untouched" eq "$(verification "$r_old")" "$old_verification"
check "AC3 B's privacy row equals an upload's" eq "$(privacy "$r_err")" "$(privacy "$ref_b")"
check "AC3 B got the whole check (verified again)" not eq \
    "$(rs_sql "SELECT verified_at FROM c2pa_check_verification WHERE resource = $r_err")" "2026-01-01 00:00:00"
check "cron completed" grep -q "All tasks complete" "$tmp/cron-recheck.out"
check "no PHP error in the cron output" not grep -qiE "fatal|warning:|notice:|deprecated:" "$tmp/cron-recheck.out"

check "AC6 setup page after the run: no line" eq "$(exiftool_on_page)" ""

# --- AC2: the next run leaves them alone ---
old_scanned="$(scanned "$r_old")"
err_scanned="$(scanned "$r_err")"
sleep 1
cron_run again
check "AC2 D is not read again in the next run" eq "$(scanned "$r_old")" "$old_scanned"
check "AC2 B is not read again in the next run" eq "$(scanned "$r_err")" "$err_scanned"

# --- AC7: nothing in the log ---
new_log="$(new_log_lines "$log_start")"
php_log="$(grep -E 'PHP|c2pa' <<< "$new_log" || true)"
check "AC7 no new PHP error-log entries" eq "$php_log" ""
[ -n "$php_log" ] && echo "$php_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
