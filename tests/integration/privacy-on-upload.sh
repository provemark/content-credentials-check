#!/usr/bin/env bash
# SPEC-003 AC1-AC5, AC7 and AC10 against the development ResourceSpace in
# docker/. AC6 and AC8 are unit tests (tests/unit/PrivacyTest.php,
# tests/unit/UploadHookTest.php); AC9 (the panel) comes with step 3.
#
# Uploads the fixtures through the API and reads c2pa_check_privacy.
#
# Usage: tests/integration/privacy-on-upload.sh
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
not() { ! "$@"; }

cleanup() {
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }

upload() {
    local file="$1" ref="${2:-}" code
    [ -n "$ref" ] || ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$file" -o /dev/null -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$file") into $ref returned HTTP $code"
    echo "$ref"
}

col() { rs_sql "SELECT IFNULL($2, 'NULL') FROM c2pa_check_privacy WHERE resource = $1"; }
rows() { rs_sql "SELECT COUNT(*) FROM c2pa_check_privacy WHERE resource = $1"; }
# findings as "category where item" lines, in stored order
findings() {
    col "$1" findings | python3 -I -c '
import sys, json
for f in json.loads(sys.stdin.read()):
    print(f["category"], f["where"], f["item"])'
}
stored_sha() {
    # shellcheck disable=SC2016 # PHP code
    docker exec -u www-data "$rs_app" php -r '
        include "/var/www/html/include/boot.php";
        $r = (int) $argv[1];
        $e = ps_value("SELECT file_extension value FROM resource WHERE ref = ?", ["i", $r], "");
        echo hash_file("sha256", get_resource_path($r, true, "", false, $e));' "$1"
}

b_file="location file GPS:GPSLatitude
location file GPS:GPSLongitude
device_serial file ExifIFD:SerialNumber
device_serial file ExifIFD:LensSerialNumber
person_name file IFD0:Artist"
d_manifest="location manifest stds.exif/exif:GPSLatitude
location manifest stds.exif/exif:GPSLongitude
device_serial manifest stds.exif/exifEX:BodySerialNumber"

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "0.1"
exiftool_version="$(docker exec "$rs_app" exiftool -ver)"
log_start="$(log_lines)"

# --- AC1: file metadata ---
r="$(upload "$images/B-exif-personal.jpg")"
check "AC1 one row" eq "$(rows "$r")" "1"
check "AC1 status done" eq "$(col "$r" status)" "done"
check "AC1 manifest_scanned 0" eq "$(col "$r" manifest_scanned)" "0"
check "AC1 findings exactly the five file findings" eq "$(findings "$r")" "$b_file"
check "AC1 exiftool_version is the image's ExifTool" eq "$(col "$r" exiftool_version)" "$exiftool_version"
check "AC10 stored original unchanged (B)" eq "$(stored_sha "$r")" "$(sha "$images/B-exif-personal.jpg")"
row_b="$(rs_sql "SELECT * FROM c2pa_check_privacy WHERE resource = $r")"

# --- AC2: file and Content Credentials ---
r_d="$(upload "$images/D-signed-personal.jpg")"
check "AC2 status done" eq "$(col "$r_d" status)" "done"
check "AC2 manifest_scanned 1" eq "$(col "$r_d" manifest_scanned)" "1"
check "AC2 findings: file then manifest" eq "$(findings "$r_d")" "$b_file
$d_manifest"
check "AC2 no finding from the decoded manifest groups" not contains "$(col "$r_d" findings)" "JSON:"
check "AC10 stored original unchanged (D)" eq "$(stored_sha "$r_d")" "$(sha "$images/D-signed-personal.jpg")"
row_d="$(rs_sql "SELECT * FROM c2pa_check_privacy WHERE resource = $r_d")"

# --- AC3: nothing to report ---
for f in A-plain C-signed; do
    r="$(upload "$images/$f.jpg")"
    check "AC3 $f status done" eq "$(col "$r" status)" "done"
    check "AC3 $f findings empty" eq "$(col "$r" findings)" "[]"
done
check "AC3 C-signed manifest_scanned 1" eq "$(col "$r" manifest_scanned)" "1"

# --- AC4: no values stored ---
for value in TEST-BODY-0001 TEST-LENS-0001 "Test Person" "52,24.0N" "52.4" "3,36.0E" "3.6" TestMake TestModel "urn:"; do
    check "AC4 B row does not contain '$value'" not contains "$row_b" "$value"
    check "AC4 D row does not contain '$value'" not contains "$row_d" "$value"
done

# --- AC5: replaced ---
upload "$images/A-plain.jpg" "$r_d" >/dev/null
check "AC5 still one row" eq "$(rows "$r_d")" "1"
check "AC5 findings empty after replacement" eq "$(col "$r_d" findings)" "[]"
check "AC10 stored original unchanged (replacement)" eq "$(stored_sha "$r_d")" "$(sha "$images/A-plain.jpg")"

# --- AC7: no manifest available (unsupported format) ---
printf 'plain text, no credentials\n' > "$tmp/plain.txt"
r="$(upload "$tmp/plain.txt")"
check "AC7 verification unsupported" \
    eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $r")" "unsupported"
check "AC7 file still scanned" eq "$(col "$r" status)" "done"
check "AC7 manifest_scanned 0" eq "$(col "$r" manifest_scanned)" "0"

# --- Nothing in the error log ---
new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
