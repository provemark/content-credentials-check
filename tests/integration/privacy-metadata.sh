#!/usr/bin/env bash
# SPEC-003 amendment 1, AC14 to AC17, against the development ResourceSpace
# in docker/: fixture G (personal data written as real writers do) gives
# exactly the expected findings and the current rules version (3 since
# SPEC-014, 4 since SPEC-015, 5 since SPEC-017), and no value; fixture D
# gives the findings it gave before; G's page lists rights for an
# administrator (English and Dutch) and not for a user, and the report and
# CSV count and name it; a row of older rules is checked once more by
# cron (AC16); ResourceSpace adds the new column
# rules_version to a c2pa_check_privacy table that existed before.
#
# Usage: tests/integration/privacy-metadata.sh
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
user_jar="$tmp/user.txt"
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
pcol() { rs_sql "SELECT IFNULL($2, 'NULL') FROM c2pa_check_privacy WHERE resource = $1"; }
has_column() { [ -n "$(rs_sql "SHOW COLUMNS FROM c2pa_check_privacy LIKE 'rules_version'")" ]; }
no_column() { ! has_column; }
hasnt_re() { ! grep -qE -- "$2" "$1"; }
# the stored findings, compared with the expected list as JSON
same_findings() {
    python3 -c 'import json,sys; sys.exit(json.loads(sys.argv[1]) != json.loads(sys.argv[2]))' "$1" "$2"
}
row_text() { rs_sql "SELECT CONCAT_WS('|', status, findings, manifest_scanned, IFNULL(error, ''), exiftool_version) FROM c2pa_check_privacy WHERE resource = $1"; }
no_values() {
    local text="$1" v
    for v in 'fictitious' 'TEST-BODY' '52,24' '3,36' 'EXIF:' 'ex:' 'exx:' 'CopyrightHolder' 'Test '; do
        case "$text" in *"$v"*) echo "found: $v" >&2; return 1 ;; esac
    done
}

rs_login "$admin_jar" "$username" "$password"
rs_test_user_login "$user_jar"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

# COPY rebuilds the table, so dropped columns do not pile up (see expired-upload.sh)
if has_column; then rs_sql "ALTER TABLE c2pa_check_privacy DROP COLUMN rules_version, ALGORITHM=COPY"; fi
check "before: the privacy table has no rules_version" no_column

# --- AC15: fixture G ---
g="$(upload "$images/G-signed-metadata.jpg")"
check "AC15 ResourceSpace added rules_version" has_column
check "AC15 G is valid" eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $g")" "valid"
check "AC15 G scanned" eq "$(pcol "$g" status)" "done"
check "AC15 G rules_version 8 (SPEC-031)" eq "$(pcol "$g" rules_version)" "8"
g_expected='[
 {"category":"rights","where":"file","item":"IFD0:Copyright"},
 {"category":"rights","where":"file","item":"IPTC:Credit"},
 {"category":"rights","where":"file","item":"XMP-dc:Rights"},
 {"category":"location","where":"manifest","item":"stds.exif/exif:GPSLatitude"},
 {"category":"location","where":"manifest","item":"stds.exif/exif:GPSLongitude"},
 {"category":"location","where":"manifest","item":"c2pa.metadata/exif:GPSLatitude"},
 {"category":"location","where":"manifest","item":"c2pa.metadata/exif:GPSLongitude"},
 {"category":"device_serial","where":"manifest","item":"c2pa.metadata/exifEX:BodySerialNumber"},
 {"category":"person_name","where":"manifest","item":"cawg.metadata/dc:creator"},
 {"category":"rights","where":"manifest","item":"cawg.metadata/dc:rights"},
 {"category":"rights","where":"manifest","item":"cawg.metadata/photoshop:Credit"},
 {"category":"rights","where":"manifest","item":"stds.schema-org.CreativeWork/copyrightHolder"}]'
check "AC15 G findings exactly as expected" same_findings "$(pcol "$g" findings)" "$g_expected"
check "AC15 no value, prefix or key from G stored" no_values "$(row_text "$g")"

# --- AC14: fixture D unchanged ---
d="$(upload "$images/D-signed-personal.jpg")"
d_expected='[
 {"category":"location","where":"file","item":"GPS:GPSLatitude"},
 {"category":"location","where":"file","item":"GPS:GPSLongitude"},
 {"category":"device_serial","where":"file","item":"ExifIFD:SerialNumber"},
 {"category":"device_serial","where":"file","item":"ExifIFD:LensSerialNumber"},
 {"category":"person_name","where":"file","item":"IFD0:Artist"},
 {"category":"location","where":"manifest","item":"stds.exif/exif:GPSLatitude"},
 {"category":"location","where":"manifest","item":"stds.exif/exif:GPSLongitude"},
 {"category":"device_serial","where":"manifest","item":"stds.exif/exifEX:BodySerialNumber"}]'
check "AC14 D findings as before" same_findings "$(pcol "$d" findings)" "$d_expected"
check "AC14 D rules_version 8 (SPEC-031)" eq "$(pcol "$d" rules_version)" "8"

# --- AC17: shown ---
page() { curl -s -b "$1" -o "$tmp/$2.html" "$rs_url/pages/view.php?ref=$g&language=$3"; echo "$tmp/$2.html"; }
has() { grep -qF -- "$2" "$1"; }
hasnt() { ! grep -qF -- "$2" "$1"; }
p="$(page "$admin_jar" admin-en en)"
check "AC17 admin: rights listed" has "$p" 'data-category="rights"'
check "AC17 admin: the English wording" has "$p" "Rights or credit holder (often a person&#039;s name)"
check "AC17 admin: rights in the file and in the credentials" \
    grep -qE 'data-category="rights"><strong>[^<]*</strong>: in the file metadata; in the Content Credentials' "$p"
p="$(page "$admin_jar" admin-nl nl)"
check "AC17 admin: the Dutch wording" has "$p" "Rechthebbende of naamsvermelding (vaak een persoonsnaam)"
p="$(page "$user_jar" user-en en)"
check "AC17 user: the verdict panel" has "$p" 'data-c2pa-status="valid"'
check "AC17 user: nothing of rights" hasnt "$p" 'data-category'
for f in admin-en admin-nl user-en; do
    check "AC17 $f page shows no error" hasnt_re "$tmp/$f.html" "Sorry, an error has occurred|Fatal error|Warning:|Notice:"
done
curl -s -b "$admin_jar" -o "$tmp/report.html" "$rs_url/plugins/c2pa_check/pages/report.php?language=en"
curl -s -b "$admin_jar" -o "$tmp/report.csv" "$rs_url/plugins/c2pa_check/pages/report.php?format=csv"
check "AC17 report: a rights row" has "$tmp/report.html" 'data-count="rights-file"'
check "AC17 CSV: G with rights in file and credentials" grep -q "^$g,valid,.*rights:file+manifest" "$tmp/report.csv"

# --- AC16: rows of older rules are checked once more by cron ---
cron_run() {
    docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron-$1.out" 2>&1
}
# whatever earlier tests left, and every row of AC15's new column: one run
# has 300 seconds, and the development library can need more than one; the
# rows cron selects (include/library_scan.php: a file, not deleted)
outdated() {
    rs_sql "SELECT COUNT(*) FROM c2pa_check_privacy p JOIN resource r ON r.ref = p.resource
        WHERE r.ref > 0 AND TRIM(IFNULL(r.file_extension, '')) <> '' AND r.archive <> 3
            AND (p.rules_version IS NULL OR p.rules_version < 8)"
}
for _ in 1 2 3 4 5 6 7 8 9 10; do
    cron_run settle
    left="$(outdated)"
    echo "# cron: $left rows of older rules left"
    [ "$left" = "0" ] && break
done
rs_sql "UPDATE c2pa_check_privacy SET rules_version = NULL, findings = '[]' WHERE resource = $g"
rs_sql "UPDATE c2pa_check_privacy SET rules_version = 4 WHERE resource = $d" # SPEC-015 AC6, SPEC-017 AC9
sleep 1
cron_run recheck
check "AC16 cron completed" grep -q "All tasks complete" "$tmp/cron-recheck.out"
check "AC16 no PHP error in the cron output" hasnt_re "$tmp/cron-recheck.out" "fatal|warning:|notice:|deprecated:"
check "AC16 G has rules_version 8 again (SPEC-031)" eq "$(pcol "$g" rules_version)" "8"
check "AC16 G has its findings again" same_findings "$(pcol "$g" findings)" "$g_expected"
check "AC16 SPEC-017 AC9 D (version 4) has rules_version 8" eq "$(pcol "$d" rules_version)" "8"
g_after="$(pcol "$g" scanned_at)"
d_after="$(pcol "$d" scanned_at)"
sleep 1
cron_run again
check "AC16 G is not selected in the next run" eq "$(pcol "$g" scanned_at)" "$g_after"
check "AC16 D is not selected in the next run" eq "$(pcol "$d" scanned_at)" "$d_after"

check "no PHP message in the error log" \
    eq "$(new_log_lines "$log_start" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
