#!/usr/bin/env bash
# SPEC-026 step 2 against the development ResourceSpace in docker/: the
# setting, and the warning above the download options of a file with
# personal data of level High that nobody has reviewed.
#
# One table of the plugin is renamed for a moment (AC7).
#
# Usage: tests/integration/download-guard.sh
# Leaves behind: four test resources. Restores the table and the settings
# (profile General, unchanged downloads off, warning off). The plugin ends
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
setup_url="$rs_url/plugins/$plugin/pages/setup.php"
key="c2pa$(openssl rand -hex 3)"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }

# save <cookie-jar> <field=value>...: the setup form, with the token; prints the HTTP code
save() {
    local jar="$1" token args=(); shift
    token="$(rs_csrf "$jar" pages/home.php)"
    for field in "$@"; do args+=(--data-urlencode "$field"); done
    curl -s -b "$jar" -o "$tmp/saved.html" -w '%{http_code}' "$setup_url" "${args[@]}" \
        --data-urlencode "CSRFToken=$token"
}
stored() { rs_sql "SELECT IFNULL(config_json, '') FROM plugins WHERE name = '$plugin'"; }
away() { [ -n "$(rs_sql "SHOW TABLES LIKE 'c2pa_check_privacy_away'")" ]; }

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    if away; then rs_sql "RENAME TABLE c2pa_check_privacy_away TO c2pa_check_privacy"; fi
    rs_set_plugin "$admin_jar" activate "$plugin"
    save "$admin_jar" c2pa_check_profile=general c2pa_check_unchanged=off c2pa_check_guard=off >/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rs_sql "DELETE FROM external_access_keys WHERE access_key = '$key'"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
upload() {
    local ref
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -dc '0-9')"
    rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$1" -o /dev/null
    echo "$ref"
}
# warning <cookie-jar|-> <resource> [extra query]: to-review, not-checked, none, or no-page
warning() {
    local jar=()
    [ "$1" != - ] && jar=(-b "$1")
    curl -s ${jar[@]+"${jar[@]}"} -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$2${3:-}"
    grep -q 'id="RecordDownloadTabContainer"' "$tmp/view.html" || { echo no-page; return; }
    grep -oE 'data-c2pa-download-warning="[a-z-]+"' "$tmp/view.html" | sed -E 's/.*="(.*)"/\1/' | grep . || echo none
}
says() { grep -qF "$1" "$tmp/view.html"; }
# before the download options
first() {
    python3 -I -c 'import sys; h = open(sys.argv[1]).read()
w, o = h.find("data-c2pa-download-warning"), h.find("id=\"RecordDownloadTabContainer\"")
sys.exit(0 if 0 <= w < o else 1)' "$tmp/view.html"
}
form_token() { tr '\n' ' ' < "$1" | sed -nE 's/.*pages\/review.php">[^>]*name="CSRFToken" value="([^"]*)".*/\1/p'; }
shown() { tr '\n' ' ' < "$1" | sed -nE 's/.*name="shown" value="([0-9a-f]{64})".*/\1/p'; }

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "0.1"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"

r_high="$(upload "$images/D-signed-personal.jpg")"   # location: High in both profiles
r_note="$(upload "$images/H-maker-note.jpg")"        # maker note: Low in General, High in Source protection
r_clear="$(upload "$images/C-signed.jpg")"            # nothing
r_new="$(upload "$images/B-exif-personal.jpg")"       # its findings are taken away below
rs_sql "DELETE FROM c2pa_check_privacy WHERE resource = $r_new"
rs_sql "INSERT INTO external_access_keys (resource, access_key, user, usergroup, access, expires, date)
    VALUES ($r_high, '$key', 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
pstatus() { rs_sql "SELECT IFNULL((SELECT status FROM c2pa_check_privacy WHERE resource = $1), 'none')"; }
check "precondition: the scans" eq "$(pstatus "$r_high") $(pstatus "$r_note") $(pstatus "$r_clear") $(pstatus "$r_new")" \
    "done done done none"

# --- AC1: the setting ---
save "$admin_jar" c2pa_check_profile=general c2pa_check_unchanged=on c2pa_check_guard=off >/dev/null
check "AC1 saved as warn: 200" eq "$(save "$admin_jar" c2pa_check_guard=warn)" "200"
check "AC1 warn is chosen" grep -q '<option value="warn" selected>' "$tmp/saved.html"
check "AC1 stored as warn" grep -qE '"c2pa_check_guard" *: *"warn"' <<< "$(stored)"
check "AC1 ... with the other settings kept" grep -qE '"c2pa_check_unchanged" *: *"on"' <<< "$(stored)"
save "$admin_jar" c2pa_check_unchanged=off >/dev/null
check "AC1 saving another setting keeps it" grep -qE '"c2pa_check_guard" *: *"warn"' <<< "$(stored)"
before="$(stored)"
save "$user_jar" c2pa_check_guard=off >/dev/null
check "AC1 a user cannot save" eq "$(stored)" "$before"
curl -s -b "$admin_jar" -o /dev/null "$setup_url" -d c2pa_check_guard=off
check "AC1 nor without the token" eq "$(stored)" "$before"
curl -s -b "$admin_jar" -o /dev/null "$setup_url?c2pa_check_guard=off"
check "AC1 nor with a GET" eq "$(stored)" "$before"
save "$admin_jar" c2pa_check_guard=nonsense >/dev/null
check "AC1 nor something that is not a choice" eq "$(stored)" "$before"
curl -s -b "$admin_jar" -o "$tmp/setup.html" "$setup_url?language=nl"
check "AC1 in Dutch" grep -q '<option value="warn" selected>Waarschuwen</option>' "$tmp/setup.html"

# --- AC2: off ---
save "$admin_jar" c2pa_check_guard=off >/dev/null
check "AC2 off: no warning for an administrator" eq "$(warning "$admin_jar" "$r_high")" "none"
check "AC2 off: none for a user" eq "$(warning "$user_jar" "$r_high")" "none"
check "AC2 off: none with a share link" eq "$(warning - "$r_high" "&k=$key")" "none"
check "AC2 off: none when not checked" eq "$(warning "$admin_jar" "$r_new")" "none"

# --- AC3: warn ---
save "$admin_jar" c2pa_check_guard=warn >/dev/null
check "AC3 administrator: to review" eq "$(warning "$admin_jar" "$r_high")" "to-review"
check "AC3 ... before the download options" first
check "AC3 ... says it has not been reviewed" \
    says 'This file contains personal data of level High and has not been reviewed.'
check "AC3 user: to review" eq "$(warning "$user_jar" "$r_high")" "to-review"
check "AC3 ... says only that it may hold personal data" \
    says 'This file may contain personal data. Check what is in it before you share it.'
check "AC3 ... not the level" not says 'level High'
check "AC3 share link made by an administrator: to review" eq "$(warning - "$r_high" "&k=$key")" "to-review"
check "AC3 ... read as a user" says 'This file may contain personal data.'
check "AC3 ... not as an administrator" not says 'has not been reviewed'
check "AC3 Dutch" eq "$(warning "$user_jar" "$r_high" "&language=nl")" "to-review"
check "AC3 ... in Dutch" says 'Dit bestand kan persoonsgegevens bevatten. Kijk wat erin staat voordat u het deelt.'
check "AC3 nothing personal: no warning" eq "$(warning "$admin_jar" "$r_clear")" "none"
check "AC3 a maker note in General: no warning" eq "$(warning "$admin_jar" "$r_note")" "none"
save "$admin_jar" c2pa_check_profile=source >/dev/null
check "AC3 ... in Source protection: to review" eq "$(warning "$admin_jar" "$r_note")" "to-review"
save "$admin_jar" c2pa_check_profile=general >/dev/null
save "$admin_jar" c2pa_check_guard=block >/dev/null
check "AC3 block warns for now (step 2)" eq "$(warning "$user_jar" "$r_high")" "to-review"
code="$(curl -s -b "$user_jar" -o /dev/null -w '%{http_code}' "$rs_url/pages/download.php?ref=$r_high&size=&ext=jpg")"
check "AC3 ... and the download is as it was" eq "$code" "200"
save "$admin_jar" c2pa_check_guard=warn >/dev/null

# --- AC6: reviewed ---
warning "$admin_jar" "$r_high" >/dev/null
cp "$tmp/view.html" "$tmp/marking.html"
curl -s -b "$admin_jar" -o /dev/null "$rs_url/plugins/$plugin/pages/review.php" \
    --data-urlencode "CSRFToken=$(form_token "$tmp/marking.html")" -d "ref=$r_high" -d "action=mark" \
    -d "shown=$(shown "$tmp/marking.html")"
check "AC6 precondition: marked" eq "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_review WHERE resource = $r_high")" "1"
check "AC6 reviewed: no warning for an administrator" eq "$(warning "$admin_jar" "$r_high")" "none"
check "AC6 ... nor for a user" eq "$(warning "$user_jar" "$r_high")" "none"
check "AC6 ... nor with a share link" eq "$(warning - "$r_high" "&k=$key")" "none"
rs_sql "UPDATE c2pa_check_review SET file_sha256 = REPEAT('0', 64) WHERE resource = $r_high"
check "AC6 a mark that no longer counts: the warning is back" eq "$(warning "$user_jar" "$r_high")" "to-review"
rs_sql "DELETE FROM c2pa_check_review WHERE resource = $r_high"

# --- AC7, with warn: not known ---
check "AC7 not checked: says so" eq "$(warning "$user_jar" "$r_new")" "not-checked"
check "AC7 ... in those words" says 'This file has not been checked for personal data yet.'
rs_sql "RENAME TABLE c2pa_check_privacy TO c2pa_check_privacy_away"
check "AC7 without the table: not checked, and the page is there" eq "$(warning "$user_jar" "$r_high")" "not-checked"
check "AC7 ... also for an administrator" eq "$(warning "$admin_jar" "$r_clear")" "not-checked"
rs_sql "RENAME TABLE c2pa_check_privacy_away TO c2pa_check_privacy"
check "AC7 the table is back" eq "$(warning "$user_jar" "$r_high")" "to-review"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
