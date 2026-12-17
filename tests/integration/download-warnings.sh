#!/usr/bin/env bash
# SPEC-005 AC1-AC6, AC9 and AC10 against the development ResourceSpace in
# docker/: for each configuration, what the plugin's setup page says about
# downloads, and (AC9) the short line on the resource page of a valid and an
# invalid resource, for an administrator and (AC10) a user; checked
# against what a real download of fixture D does (AC5): with a listed cause
# the downloaded original is Invalid for the plugin's verifier and for
# c2patool; without one it is byte-identical to the upload.
#
# Configurations are temporary marked lines in docker/config.php, and the
# title field (8) made writable for one of them, as in
# docs/measurements/2026-12-08-four-consequences.md (M0, M3, M8).
#
# Needs: c2patool on PATH.
# Usage: tests/integration/download-warnings.sh
# Leaves behind: two uploaded test resources (one with an edited title) and
# their rows. Restores config.php and the field flag. The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
fixture="$images/D-signed-personal.jpg"
config="$root/docker/config.php"
marker='// c2pa_check integration test SPEC-005'
title_field=8
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }

command -v c2patool >/dev/null || { echo "c2patool is required on PATH"; exit 1; }

# set_config "<PHP lines>": replace the marked lines; prints nothing of config.php
set_config() {
    python3 -I - "$config" "$marker" "$1" <<'EOF'
import sys
path, marker, php = sys.argv[1:4]
text = open(path).read()
kept = "".join(l for l in text.splitlines(True) if marker not in l)
if php:
    kept = kept.rstrip("\n") + "\n" + "".join(f"{s.strip()}; {marker}\n" for s in php.split(";") if s.strip())
open(path, "w").write(kept)
EOF
    sleep 3  # opcache.revalidate_freq is 2 s in the image: let Apache see the change
}

title_read_only="$(rs_sql "SELECT read_only FROM resource_type_field WHERE ref = $title_field")"
cleanup() {
    set_config ""
    rs_sql "UPDATE resource_type_field SET read_only = $title_read_only WHERE ref = $title_field"
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }

# the setup page's verdict and causes: "unchanged", "can-break strip write_optional", "unknown"
setup_verdict() {
    curl -s -b "$admin_jar" -o "$tmp/setup.html" "$rs_url/plugins/$plugin/pages/setup.php"
    python3 -I - "$tmp/setup.html" <<'EOF'
import re, sys
html = open(sys.argv[1]).read()
m = re.search(r'data-c2pa-downloads="([a-z-]+)"', html)
causes = re.findall(r'data-cause="([a-z_]+)"', html)
print(" ".join([m.group(1) if m else "missing", *causes]))
EOF
}

# download the original of $1 to $2
download() { curl -s -b "$admin_jar" -o "$2" -w '%{http_code}' "$rs_url/pages/download.php?ref=$1&size=&ext=jpg"; }

# the plugin's own verifier (vendor/) on a downloaded file: "Valid", "Invalid", ...
verifier_state() {
    docker cp -q "$1" "$rs_app:/tmp/c2pa-check-download.jpg"
    # shellcheck disable=SC2016 # PHP code
    docker exec "$rs_app" php -r '
        require "/var/www/html/plugins/c2pa_check/include/environment.php";
        require "/var/www/html/plugins/c2pa_check/include/verification.php";
        c2pa_check_verifier("/var/www/html/plugins/c2pa_check/vendor");
        $s = fopen("/tmp/c2pa-check-download.jpg", "rb");
        echo c2pa_check_verify_stream($s)["state"];'
    docker exec "$rs_app" rm -f /tmp/c2pa-check-download.jpg
}
c2patool_state() {
    c2patool "$1" 2>/dev/null | python3 -I -c 'import sys, json; print(json.load(sys.stdin).get("validation_state"))'
}

# the short line on a resource page: "can-break", "unknown" or "none"
download_line() {
    curl -s -b "$1" -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$2"
    grep -q 'data-c2pa-status=' "$tmp/view.html" || { echo "no-panel"; return; }
    grep -oE 'data-c2pa-download-line="[a-z-]+"' "$tmp/view.html" | sed -E 's/.*="(.*)"/\1/' | grep . || echo none
}
plugin_tables() { rs_sql "CHECKSUM TABLE c2pa_check_verification, c2pa_check_privacy" | cut -f2 | tr '\n' ' '; }

# scenario <name> <expected setup verdict> <identical|invalid> <PHP lines>
scenario() {
    local name="$1" expected="$2" outcome="$3" dl="$tmp/$1.jpg" code line
    set_config "$4"
    check "$name: setup page says '$expected'" eq "$(setup_verdict)" "$expected"
    case "$expected" in
        can-break*) line=can-break ;;
        unknown) line=unknown ;;
        *) line=none ;;
    esac
    check "AC9 $name: resource page of the valid file shows '$line'" eq "$(download_line "$admin_jar" "$ref")" "$line"
    check "AC9 $name: resource page of the invalid file shows no line" eq "$(download_line "$admin_jar" "$ref_invalid")" "none"
    check "AC10 $name: a user sees no line" eq "$(download_line "$user_jar" "$ref")" "none"
    check "AC10 $name: no line text for a user" not grep -q "c2pa-check-download-line" "$tmp/view.html"
    [ "$outcome" = "-" ] && return
    code="$(download "$ref" "$dl")"
    check "$name: download HTTP 200" eq "$code" "200"
    if [ "$outcome" = "identical" ]; then
        check "AC5 $name: download is byte-identical to the upload" eq "$(sha "$dl")" "$(sha "$fixture")"
        check "AC5 $name: verifier Valid" eq "$(verifier_state "$dl")" "Valid"
    else
        check "AC5 $name: download differs from the upload" not eq "$(sha "$dl")" "$(sha "$fixture")"
        check "AC5 $name: verifier Invalid" eq "$(verifier_state "$dl")" "Invalid"
        check "AC5 $name: c2patool Invalid" eq "$(c2patool_state "$dl")" "Invalid"
    fi
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
check "precondition: all mapped fields read-only" \
    eq "$(rs_sql "SELECT COUNT(*) FROM resource_type_field WHERE TRIM(IFNULL(exiftool_field, '')) <> '' AND read_only = 0")" "0"
check "precondition: c2patool sees the fixture as Valid" eq "$(c2patool_state "$fixture")" "Valid"
log_start="$(log_lines)"

ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$fixture" -o /dev/null -w '%{http_code}')"
check "upload of D" eq "$code" "204"
rs_api "function=update_field&param1=$ref&param2=$title_field&param3=Edited%20title%20(fictitious)" >/dev/null
check "the valid resource is valid" eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $ref")" "valid"
docker exec -i "$rs_app" exiftool -q -XMP-dc:Title=changed -o - - < "$images/C-signed.jpg" > "$tmp/C-altered.jpg"
ref_invalid="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
code="$(rs_api "function=upload_multipart&param1=$ref_invalid&param2=0&param3=0" -F "file=@$tmp/C-altered.jpg" -o /dev/null -w '%{http_code}')"
check "upload of the altered file" eq "$code" "204"
check "the altered resource is invalid" \
    eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $ref_invalid")" "invalid"
rs_test_user_login "$user_jar"
tables_before="$(plugin_tables)"

# The PHP lines below are meant literally (single quotes).
# shellcheck disable=SC2016
{
# AC1 (M0): defaults
scenario "AC1 defaults" "unchanged" identical ""
# AC2 (M3): strip without writing
scenario "AC2 strip" "can-break strip" invalid '$exiftool_write = false; $exiftool_remove_existing = true'
# AC2: strip set, but writing forced off: nothing happens
scenario "AC2 strip, writing forced off" "unchanged" identical \
    '$exiftool_remove_existing = true; $force_exiftool_write_metadata = true; $exiftool_write_option = false'

rs_sql "UPDATE resource_type_field SET read_only = 0 WHERE ref = $title_field"
# AC3 (M8): users can write, title writable and edited (global option on, so this download writes)
scenario "AC3 write optional" "can-break write_optional" invalid '$exiftool_write_option = true'
# AC4: writing forced off, field writable: nothing happens
scenario "AC4 write forced off" "unchanged" identical \
    '$force_exiftool_write_metadata = true; $exiftool_write_option = false'
# AC4: writing forced on
scenario "AC4 write forced on" "can-break write_forced" invalid \
    '$force_exiftool_write_metadata = true; $exiftool_write_option = true'
rs_sql "UPDATE resource_type_field SET read_only = $title_read_only WHERE ref = $title_field"

# AC6: a setting that is not a boolean
scenario "AC6 unreadable setting" "unknown" - '$exiftool_write = "yes"'
}
check "AC6 environment check still shown" grep -q 'data-operational=' "$tmp/setup.html"
check "AC6 page shows no PHP warning" not grep -qE "Fatal error|Warning:|Notice:" "$tmp/setup.html"
check "AC10 the pages wrote nothing to the plugin's tables" eq "$(plugin_tables)" "$tables_before"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
