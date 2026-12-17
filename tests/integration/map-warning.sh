#!/usr/bin/env bash
# SPEC-005 AC7 and AC10 (resource page) against the development ResourceSpace
# in docker/: the map warning appears for administrators when the file had a
# GPS location (SPEC-003) and ResourceSpace copied it to the map position on
# upload; not for files without GPS, not for a map position that did not come
# from the file, and never for other users. AC8 is a unit test
# (tests/unit/ViewHookTest.php).
#
# Usage: tests/integration/map-warning.sh
# Leaves behind: the uploaded test resources and their rows, the test user
# "c2pa_test_user". The plugin ends deactivated.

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
not() { ! "$@"; }
has() { grep -qF -- "$2" "$1"; }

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
        -F "file=@$1" -o /dev/null -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$1") into $ref returned HTTP $code"
    echo "$ref"
}
page() { curl -s -b "$1" -o "$tmp/$2.html" "$rs_url/pages/view.php?ref=$3"; echo "$tmp/$2.html"; }
geo() { rs_sql "SELECT CONCAT_WS(',', geo_lat, geo_long) FROM resource WHERE ref = $1"; }
stored_sha() {
    # shellcheck disable=SC2016 # PHP code
    docker exec -u www-data "$rs_app" php -r '
        include "/var/www/html/include/boot.php";
        $r = (int) $argv[1];
        $e = ps_value("SELECT file_extension value FROM resource WHERE ref = ?", ["i", $r], "");
        echo hash_file("sha256", get_resource_path($r, true, "", false, $e));' "$1"
}
warning="has been copied to the resource"  # the apostrophe that follows is escaped

rs_login "$admin_jar" "$username" "$password"
rs_test_user_login "$user_jar"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
log_start="$(log_lines)"

r_a="$(upload "$images/A-plain.jpg")"
r_b="$(upload "$images/B-exif-personal.jpg")"
r_c="$(upload "$images/C-signed.jpg")"
r_d="$(upload "$images/D-signed-personal.jpg")"

for pair in "B-exif-personal $r_b" "D-signed-personal $r_d"; do
    f="${pair% *}"; r="${pair#* }"
    check "precondition: $f has a map position from its EXIF GPS" eq "$(geo "$r")" "52.4,3.6"
    p="$(page "$admin_jar" "admin-$f" "$r")"
    check "AC7 $f: administrator sees the map warning" has "$p" 'data-c2pa-map-warning'
    check "AC7 $f: warning text" has "$p" "$warning"
    p="$(page "$user_jar" "user-$f" "$r")"
    check "AC10 $f: user sees the verdict panel" has "$p" 'data-c2pa-status='
    check "AC10 $f: user sees no map warning" not has "$p" "$warning"
done

for pair in "A-plain $r_a" "C-signed $r_c"; do
    f="${pair% *}"; r="${pair#* }"
    check "precondition: $f has no map position" eq "$(geo "$r")" ""
    p="$(page "$admin_jar" "admin-$f" "$r")"
    check "AC7 $f: no map warning" not has "$p" 'data-c2pa-map-warning'
done

# a map position that did not come from the file
rs_sql "UPDATE resource SET geo_lat = 51.9, geo_long = 4.5 WHERE ref = $r_c"
p="$(page "$admin_jar" "admin-C-mapped" "$r_c")"
check "AC7 C with a map position set by hand: no map warning" not has "$p" 'data-c2pa-map-warning'

for pair in "A-plain $r_a" "B-exif-personal $r_b" "C-signed $r_c" "D-signed-personal $r_d"; do
    f="${pair% *}"; r="${pair#* }"
    check "AC10 $f: stored original unchanged" eq "$(stored_sha "$r")" "$(sha "$images/$f.jpg")"
done
for p in "$tmp"/*.html; do
    check "$(basename "$p" .html): page shows no error" \
        not grep -qE "Sorry, an error has occurred|Fatal error|Warning:|Notice:" "$p"
done

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
