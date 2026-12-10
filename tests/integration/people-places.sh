#!/usr/bin/env bash
# SPEC-017, AC6 and AC10, against the development ResourceSpace in docker/:
# fixture J (a person in the picture, a rights owner and places, in the file
# and in the Content Credentials) gives exactly the expected findings with
# rules version 5; no name or place is in the plugin's tables or in the
# log; the stored original is unchanged.
#
# Usage: tests/integration/people-places.sh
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
    local ref code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$1" -o "$tmp/upload.out" -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$1") into $ref returned HTTP $code"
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
same_findings() {
    python3 -I -c 'import json,sys; sys.exit(json.loads(sys.argv[1]) != json.loads(sys.argv[2]))' "$1" "$2"
}
# no value of J's fields in a text
no_values() {
    local v
    for v in 'fictitious' 'Test Person' 'Test Owner' 'Testcity' 'Test Street' 'Testland' '52.4' '52 deg' 'ext:'; do
        case "$1" in *"$v"*) echo "found: $v" >&2; return 1 ;; esac
    done
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

# --- AC6: the row ---
j="$(upload "$images/J-signed-people-places.jpg")"
check "AC6 J is valid" eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $j")" "valid"
check "AC6 J scanned, manifest included" eq "$(pcol "$j" "CONCAT(status, '/', manifest_scanned)")" "done/1"
check "AC6 J rules_version 5" eq "$(pcol "$j" rules_version)" "5"
j_expected='[
 {"category":"place","where":"file","item":"IPTC:City"},
 {"category":"place","where":"file","item":"XMP-iptcCore:Location"},
 {"category":"place","where":"file","item":"XMP-iptcExt:LocationCreatedSublocation"},
 {"category":"place","where":"file","item":"XMP-iptcExt:LocationCreatedGPSLatitude"},
 {"category":"place","where":"file","item":"XMP-iptcExt:LocationCreatedGPSLongitude"},
 {"category":"depicted_person","where":"file","item":"XMP-iptcExt:PersonInImage"},
 {"category":"depicted_person","where":"file","item":"XMP-mwg-rs:RegionName"},
 {"category":"rights","where":"file","item":"XMP-xmpRights:Owner"},
 {"category":"place","where":"manifest","item":"cawg.metadata/Iptc4xmpCore:Location"},
 {"category":"place","where":"manifest","item":"cawg.metadata/photoshop:City"},
 {"category":"place","where":"manifest","item":"cawg.metadata/Iptc4xmpExt:LocationCreated"},
 {"category":"depicted_person","where":"manifest","item":"cawg.metadata/Iptc4xmpExt:PersonInImage"},
 {"category":"rights","where":"manifest","item":"cawg.metadata/xmpRights:Owner"}]'
check "AC6 J findings exactly as expected" same_findings "$(pcol "$j" findings)" "$j_expected"

# --- AC10: no values, nothing changed ---
rows="$(rs_sql "SELECT * FROM c2pa_check_privacy WHERE resource = $j; SELECT * FROM c2pa_check_verification WHERE resource = $j")"
check "AC10 the rows were read" eq "$(printf '%s\n' "$rows" | wc -l | tr -d ' ')" "2"
check "AC10 no name or place in the plugin's tables" no_values "$rows"
check "AC10 stored original unchanged" eq "$(stored_sha "$j")" "$(sha "$images/J-signed-people-places.jpg")"
new_log="$(new_log_lines "$log_start")"
check "AC10 nothing of J in the error log" no_values "$new_log"
check "AC10 no PHP message in the error log" eq "$(printf '%s' "$new_log" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
