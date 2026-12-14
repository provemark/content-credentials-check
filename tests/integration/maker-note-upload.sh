#!/usr/bin/env bash
# SPEC-014, AC5 and AC8, against the development ResourceSpace in docker/:
# fixture H (a self-made maker note in Canon's form, an EXIF thumbnail and
# a Photoshop thumbnail) gives exactly the expected findings with rules
# version 3 or later (4 since SPEC-015), read by the ExifTool in the container; H's page lists both new
# categories for an administrator (English and Dutch) and nothing of them
# for a user, and the report and CSV count and name them; no maker name,
# value or image size is stored, shown or logged; the stored original is
# unchanged.
#
# Usage: tests/integration/maker-note-upload.sh
# Leaves behind: the uploaded test resource and its rows. The plugin ends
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
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }
upload() {
    local file="$1" ref code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$file" -o "$tmp/upload.out" -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$file") into $ref returned HTTP $code"
    echo "$ref"
}
pcol() { rs_sql "SELECT IFNULL($2, 'NULL') FROM c2pa_check_privacy WHERE resource = $1"; }
stored_sha() {
    # shellcheck disable=SC2016 # PHP code
    docker exec -u www-data "$rs_app" php -r '
        include "/var/www/html/include/boot.php";
        $r = (int) $argv[1];
        $e = ps_value("SELECT file_extension value FROM resource WHERE ref = ?", ["i", $r], "");
        echo hash_file("sha256", get_resource_path($r, true, "", false, $e));' "$1"
}
# the stored findings, compared with the expected list as JSON
same_findings() {
    python3 -I -c 'import json,sys; sys.exit(json.loads(sys.argv[1]) != json.loads(sys.argv[2]))' "$1" "$2"
}
row_text() { rs_sql "SELECT CONCAT_WS('|', status, findings, manifest_scanned, IFNULL(error, ''), exiftool_version) FROM c2pa_check_privacy WHERE resource = $1"; }
no_values() {
    local text="$1" v
    for v in 'Canon' 'TestModel' '12345678' 'Binary' '2649' 'bytes'; do
        case "$text" in *"$v"*) echo "found: $v" >&2; return 1 ;; esac
    done
}

rs_login "$admin_jar" "$username" "$password"
rs_test_user_login "$user_jar"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

# --- AC5: fixture H ---
h="$(upload "$images/H-maker-note.jpg")"
check "AC5 H has no Content Credentials" \
    eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $h")" "none"
check "AC5 H scanned" eq "$(pcol "$h" status)" "done"
check "AC5 H rules_version 8 (SPEC-031)" eq "$(pcol "$h" rules_version)" "8"
check "AC5 H read by the ExifTool in the container" eq "$(pcol "$h" exiftool_version)" \
    "$(docker exec "$rs_app" exiftool -ver)"
h_expected='[
 {"category":"device_serial","where":"file","item":"MakerNotes:SerialNumber"},
 {"category":"maker_note","where":"file","item":"MakerNotes"},
 {"category":"embedded_image","where":"file","item":"IFD1:ThumbnailImage"},
 {"category":"embedded_image","where":"file","item":"Photoshop:PhotoshopThumbnail"}]'
check "AC5 H findings exactly as expected" same_findings "$(pcol "$h" findings)" "$h_expected"

# --- AC5: shown ---
page() { curl -s -b "$1" -o "$tmp/$2.html" "$rs_url/pages/view.php?ref=$h&language=$3"; echo "$tmp/$2.html"; }
has() { grep -qF -- "$2" "$1"; }
hasnt() { ! grep -qF -- "$2" "$1"; }
hasnt_re() { ! grep -qE -- "$2" "$1"; }
p="$(page "$admin_jar" admin-en en)"
check "AC5 admin: maker_note in the file" \
    has "$p" '<li data-category="maker_note"><strong>Camera maker&#039;s data (may hold serial numbers or names)</strong>: in the file metadata <span'
check "AC5 admin: embedded_image in the file" \
    has "$p" '<li data-category="embedded_image"><strong>Embedded image (may show the picture before it was cropped or edited)</strong>: in the file metadata <span'
check "AC5 admin: the serial number in the maker note" has "$p" 'data-category="device_serial"'
p="$(page "$admin_jar" admin-nl nl)"
check "AC5 admin: the Dutch wording of maker_note" \
    has "$p" 'Gegevens van de cameramaker (kan serienummers of namen bevatten)'
check "AC5 admin: the Dutch wording of embedded_image" \
    has "$p" 'Ingesloten afbeelding (kan de foto tonen van vóór bijsnijden of bewerken)'
p="$(page "$user_jar" user-en en)"
check "AC5 user: the verdict panel" has "$p" 'data-c2pa-status="none"'
check "AC5 user: nothing of the findings" hasnt "$p" 'data-category'
for f in admin-en admin-nl user-en; do
    check "AC5 $f page shows no error" hasnt_re "$tmp/$f.html" "Sorry, an error has occurred|Fatal error|Warning:|Notice:"
    check "AC8 $f page shows no item or value" \
        hasnt_re "$tmp/$f.html" 'MakerNotes|ThumbnailImage|PhotoshopThumbnail|12345678|Binary data'
done
curl -s -b "$admin_jar" -o "$tmp/report.html" "$rs_url/plugins/c2pa_check/pages/report.php?language=en"
curl -s -b "$admin_jar" -o "$tmp/report.csv" "$rs_url/plugins/c2pa_check/pages/report.php?format=csv"
check "AC5 report: a maker_note row" has "$tmp/report.html" 'data-count="maker_note-file"'
check "AC5 report: an embedded_image row" has "$tmp/report.html" 'data-count="embedded_image-file"'
check "AC5 report: the English wording" has "$tmp/report.html" 'Camera maker&#039;s data'
check "AC5 CSV: H with both categories" \
    grep -q "^$h,none,device_serial:file;maker_note:file;embedded_image:file," "$tmp/report.csv"

# --- AC8: read-only, no values ---
check "AC8 no maker name, value or image size stored" no_values "$(row_text "$h")"
check "AC8 stored original unchanged" eq "$(stored_sha "$h")" "$(sha "$images/H-maker-note.jpg")"
new_log="$(new_log_lines "$log_start")"
check "AC8 nothing of H in the error log" no_values "$new_log"
check "AC8 no PHP message in the error log" eq "$(printf '%s' "$new_log" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
