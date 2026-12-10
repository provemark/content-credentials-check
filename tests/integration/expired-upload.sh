#!/usr/bin/env bash
# SPEC-013 AC2, AC4, AC5, AC6 and AC7 against the development ResourceSpace in
# docker/: fixture F, signed with a test certificate that has expired since
# and without a time-stamp, gets the verdict expired, shown as such on the
# resource page (English and Dutch) and in the report and CSV; rows in the
# form from before SPEC-013 are checked once more by cron (AC6); and
# ResourceSpace adds the two new columns to a c2pa_check_verification table
# that existed before.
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
# page load added them, so this run sees ResourceSpace add them. COPY
# rebuilds the table: by default MariaDB only hides a dropped column, and
# after many runs of this test the table can take no new columns.
for c in signed_at timestamp_status; do
    if has_column "$c"; then rs_sql "ALTER TABLE c2pa_check_verification DROP COLUMN $c, ALGORITHM=COPY"; fi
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

# --- AC4: the resource page of F ---
f="$r"
curl -s -b "$admin_jar" -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$f&language=en"
curl -s -b "$admin_jar" -o "$tmp/view-nl.html" "$rs_url/pages/view.php?ref=$f&language=nl"
has() { grep -qF -- "$2" "$1"; }
hasnt() { ! grep -qF -- "$2" "$1"; }
check "AC4 panel: verdict expired" has "$tmp/view.html" 'data-c2pa-status="expired"'
check "AC4 panel: the no-time-stamp sentence" has "$tmp/view.html" 'data-c2pa-timestamp="none"'
check "AC4 panel: the verdict text" has "$tmp/view.html" "the file has not changed since it was signed, but the signer certificate has expired"
check "AC4 panel: no \"changed after signing, or damaged\"" hasnt "$tmp/view.html" "changed after signing, or are damaged"
check "AC4 panel: the code listed with its new text" has "$tmp/view.html" "unless a trusted time-stamp shows when the file was signed"
check "AC4 panel in Dutch" has "$tmp/view-nl.html" "maar het certificaat van de ondertekenaar is verlopen"

# --- AC5: report and CSV ---
curl -s -b "$admin_jar" -o "$tmp/report.html" "$rs_url/plugins/c2pa_check/pages/report.php?language=en"
curl -s -b "$admin_jar" -o "$tmp/report.csv" "$rs_url/plugins/c2pa_check/pages/report.php?format=csv"
expired_count="$(rs_sql "SELECT COUNT(*) FROM c2pa_check_verification v JOIN resource r ON r.ref = v.resource WHERE v.status = 'expired' AND r.archive <> 3")"
check "AC5 report: the expired count is the database's ($expired_count)" \
    has "$tmp/report.html" "<th>Certificate expired</th><td data-count=\"verdict-expired\">$expired_count</td>"
# the page lists at most 1000 resources, lowest number first (SPEC-006): F
# itself may be in the CSV only, the first expired resource is on the page
first_expired="$(rs_sql "SELECT MIN(v.resource) FROM c2pa_check_verification v JOIN resource r ON r.ref = v.resource WHERE v.status = 'expired' AND r.archive <> 3")"
check "AC5 report: an expired resource listed as expired" \
    has "$tmp/report.html" "<tr data-resource=\"$first_expired\" data-verdict=\"expired\""
check "AC5 CSV: F with verdict expired" grep -q "^$f,expired," "$tmp/report.csv"

# --- AC3: the signed fixture C keeps valid and records none ---
r="$(upload "$images/C-signed.jpg")"
check "AC3 C stays valid" eq "$(col "$r" status)" "valid"
check "AC3 C records timestamp_status none" eq "$(col "$r" timestamp_status)" "none"

# --- AC6: rows from before SPEC-013 are checked once more by cron ---
hasnt_re() { ! grep -qiE -- "$2" "$1"; }
cron_run() {
    docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron-$1.out" 2>&1
}
cron_run settle # whatever earlier tests left for the other selections
old_codes='[{"code":"signingCredential.expired","url":"u"},{"code":"signingCredential.untrusted","url":"u"}]'
other_codes='[{"code":"assertion.dataHash.mismatch","url":"u"}]'
rs_sql "UPDATE c2pa_check_verification SET status = 'invalid', timestamp_status = NULL, signed_at = NULL,
        failure_codes = '$old_codes' WHERE resource IN ($f, $r)"
r_other="$(upload "$images/C-signed.jpg")"
rs_sql "UPDATE c2pa_check_verification SET status = 'invalid', timestamp_status = NULL,
        failure_codes = '$other_codes' WHERE resource = $r_other"
other_before="$(col "$r_other" verified_at)"
sleep 1
cron_run recheck
check "AC6 cron completed" grep -q "All tasks complete" "$tmp/cron-recheck.out"
check "AC6 no PHP error in the cron output" hasnt_re "$tmp/cron-recheck.out" "fatal|warning:|notice:|deprecated:"
check "AC6 F is expired again" eq "$(col "$f" status)" "expired"
check "AC6 F records timestamp_status none" eq "$(col "$f" timestamp_status)" "none"
check "AC6 C (stored as invalid with expired) is valid again" eq "$(col "$r" status)" "valid"
check "AC6 a row without the expired code is not selected" eq "$(col "$r_other" verified_at)" "$other_before"
f_after="$(col "$f" verified_at)"
c_after="$(col "$r" verified_at)"
sleep 1
cron_run again
check "AC6 F is not selected in the next run" eq "$(col "$f" verified_at)" "$f_after"
check "AC6 C is not selected in the next run" eq "$(col "$r" verified_at)" "$c_after"

check "AC7 no PHP message in the error log" \
    eq "$(new_log_lines "$log_start" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
