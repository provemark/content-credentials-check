#!/usr/bin/env bash
# SPEC-017, AC6 and AC10, against the development ResourceSpace in docker/:
# fixture J (a person in the picture, a rights owner and places, in the file
# and in the Content Credentials) gives exactly the expected findings with
# rules version 6; J's page lists them for an administrator (English and
# Dutch) and not for a user, and the report and CSV count and name them; no
# name or place is in the plugin's tables, on its pages or in the log; the
# stored original is unchanged.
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
user_jar="$tmp/user.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
has() { grep -qF -- "$2" "$1"; }
hasnt() { ! grep -qF -- "$2" "$1"; }
hasnt_re() { ! grep -qE -- "$2" "$1"; }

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
    # J's own keys; not 'ext:' alone, which is in the category name action_text (SPEC-028)
    for v in 'fictitious' 'Test Person' 'Test Owner' 'Testcity' 'Test Street' 'Testland' '52.4' '52 deg' \
        'ext:Person' 'ext:Location' 'ext:City'; do
        case "$1" in *"$v"*) echo "found: $v" >&2; return 1 ;; esac
    done
}

rs_login "$admin_jar" "$username" "$password"
rs_test_user_login "$user_jar"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

# --- AC6: the row ---
j="$(upload "$images/J-signed-people-places.jpg")"
check "AC6 J is valid" eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $j")" "valid"
check "AC6 J scanned, manifest included" eq "$(pcol "$j" "CONCAT(status, '/', manifest_scanned)")" "done/1"
check "AC6 J rules_version 8 (SPEC-031)" eq "$(pcol "$j" rules_version)" "8"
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

# --- AC6: shown ---
page() { curl -s -b "$1" -o "$tmp/$2.html" "$rs_url/pages/view.php?ref=$j&language=$3"; echo "$tmp/$2.html"; }
p="$(page "$admin_jar" admin-en en)"
check "AC6 admin: place in both places" \
    has "$p" '<li data-category="place"><strong>Place name, address or coordinates</strong>: in the file metadata; in the Content Credentials <span'
check "AC6 admin: depicted_person in both places" \
    has "$p" '<li data-category="depicted_person"><strong>Name of a person in the picture</strong>: in the file metadata; in the Content Credentials <span'
check "AC6 admin: rights in both places" \
    grep -qE 'data-category="rights"><strong>[^<]*</strong>: in the file metadata; in the Content Credentials <' "$p"
# SPEC-019, AC3 and AC4, in the real page
check "SPEC-019 AC3 the order: depicted_person, place, rights" \
    eq "$(grep -oE 'data-category="[a-z_]+"' "$p" | tr '\n' ' ')" 'data-category="depicted_person" data-category="place" data-category="rights" '
check "SPEC-019 AC3 the levels" \
    eq "$(grep -oE 'data-c2pa-level="[a-z]+">[A-Za-z]+' "$p" | tr '\n' ' ')" 'data-c2pa-level="high">High data-c2pa-level="medium">Medium data-c2pa-level="low">Low '
check "SPEC-019 AC3 the advice" has "$p" 'Check whether the person in the picture may be named.'
check "SPEC-019 AC3 the note" has "$p" 'It is not a legal assessment.'
check "SPEC-019 AC4 removing breaks the credentials" has "$p" 'Removing personal data from it makes them invalid.'
check "AC4 admin: no GPS location" hasnt "$p" 'data-category="location"'
check "AC4 admin: no map warning" hasnt "$p" 'data-c2pa-map-warning'
p="$(page "$admin_jar" admin-nl nl)"
check "AC6 admin: the Dutch wording of place" has "$p" 'Plaatsnaam, adres of coördinaten'
check "SPEC-019 AC3 the Dutch advice" has "$p" 'Controleer of de persoon op de foto genoemd mag worden.'
check "SPEC-019 AC3 the Dutch level" has "$p" 'data-c2pa-level="medium">Middel'
check "AC6 admin: the Dutch wording of depicted_person" has "$p" 'Naam van een persoon op de foto'
p="$(page "$user_jar" user-en en)"
check "AC6 user: the verdict panel" has "$p" 'data-c2pa-status="valid"'
check "AC6 user: nothing of the findings" hasnt "$p" 'data-category'
check "SPEC-019 AC5 user: no level" hasnt "$p" 'data-c2pa-level'
check "SPEC-019 AC5 user: no advice" hasnt "$p" 'c2pa-check-advice'
check "SPEC-019 AC5 user: no line about removing" hasnt "$p" 'Removing personal data'
curl -s -b "$admin_jar" -o "$tmp/report.html" "$rs_url/plugins/c2pa_check/pages/report.php?language=en"
curl -s -b "$admin_jar" -o "$tmp/report.csv" "$rs_url/plugins/c2pa_check/pages/report.php?format=csv"
check "AC6 report: a place row" has "$tmp/report.html" 'data-count="place-file"'
check "AC6 report: a depicted_person row" has "$tmp/report.html" 'data-count="depicted_person-credentials"'
check "AC6 report: the English wording" has "$tmp/report.html" 'Name of a person in the picture'
check "AC6 CSV: J with its categories, no map position" \
    grep -q "^$j,valid,place:file+manifest;depicted_person:file+manifest;rights:file+manifest,no," "$tmp/report.csv"
for f in admin-en admin-nl user-en report; do
    check "AC6 $f page shows no error" hasnt_re "$tmp/$f.html" "Sorry, an error has occurred|Fatal error|Warning:|Notice:"
done

# --- AC10: no values, nothing changed ---
# the plugin's part of each page is one line; ResourceSpace shows J's
# country and file name itself, elsewhere on the page
for f in admin-en admin-nl user-en; do
    part="$(grep 'c2pa-check-panel' "$tmp/$f.html")"
    check "AC10 $f: the panel was found" test -n "$part"
    check "AC10 $f: no name or place in the panel" no_values "$part"
done
part="$(grep 'BasicsBox c2pa-check-report' "$tmp/report.html")"
check "AC10 report: the plugin's part was found" test -n "$part"
check "AC10 report: no name or place" no_values "$part"
check "AC10 CSV: no name or place" no_values "$(cat "$tmp/report.csv")"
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
