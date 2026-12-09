#!/usr/bin/env bash
# SPEC-003 amendment 1, AC14 and AC15, against the development ResourceSpace
# in docker/: fixture G (personal data written as real writers do) gives
# exactly the expected findings and rules version 2, and no value; fixture D
# gives the findings it gave before; ResourceSpace adds the new column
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
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

if has_column; then rs_sql "ALTER TABLE c2pa_check_privacy DROP COLUMN rules_version"; fi
check "before: the privacy table has no rules_version" no_column

# --- AC15: fixture G ---
g="$(upload "$images/G-signed-metadata.jpg")"
check "AC15 ResourceSpace added rules_version" has_column
check "AC15 G is valid" eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $g")" "valid"
check "AC15 G scanned" eq "$(pcol "$g" status)" "done"
check "AC15 G rules_version 2" eq "$(pcol "$g" rules_version)" "2"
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
check "AC14 D rules_version 2" eq "$(pcol "$d" rules_version)" "2"

check "no PHP message in the error log" \
    eq "$(new_log_lines "$log_start" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
