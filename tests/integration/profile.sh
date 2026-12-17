#!/usr/bin/env bash
# SPEC-019 AC5, AC9 and AC10 against the development ResourceSpace in
# docker/: an administrator chooses a profile on the setup page, and the
# panel, the report and the CSV follow it at once; nothing stored about a
# resource changes; nothing else can change the profile.
#
# Usage: tests/integration/profile.sh
# Leaves behind: two test resources and their rows; the profile General. The
# plugin ends deactivated.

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
setup_page="plugins/$plugin/pages/setup.php"
setup_url="$rs_url/$setup_page"
report_url="$rs_url/plugins/$plugin/pages/report.php"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }

# save <cookie-jar> <output file> <field=value>: the form, with the token; prints the HTTP code
save() {
    local token
    token="$(rs_csrf "$1" pages/home.php)"
    [ -n "$token" ] || echo "no token"
    curl -s -b "$1" -o "$2" -w '%{http_code}' "$setup_url" \
        --data-urlencode "$3" --data-urlencode "CSRFToken=$token"
}

cleanup() {
    # General again, as the other tests expect; needs the plugin active
    rs_set_plugin "$admin_jar" activate "$plugin"
    save "$admin_jar" /dev/null c2pa_check_profile=general >/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
upload() {
    local ref
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$1" -o /dev/null
    echo "$ref"
}
get() { curl -s -b "$1" -o "$2" "$3"; }
stored() { rs_sql "SELECT IFNULL(config_json, '') FROM plugins WHERE name = '$plugin'"; }
tables_sum() {
    rs_sql "CHECKSUM TABLE c2pa_check_verification, c2pa_check_privacy" | cut -f2 | tr '\n' ' '
}
# chosen <page>: the profile the form shows as chosen
chosen() { grep -oE '<option value="(general|source)" selected' "$1" | cut -d'"' -f2; }
# panel_level <resource> <category>
panel_level() {
    get "$admin_jar" "$tmp/view.html" "$rs_url/pages/view.php?ref=$1"
    sed -n "s/.*data-category=\"$2\"//p" "$tmp/view.html" | grep -oE 'data-c2pa-level="[a-z]+"' | head -1 | cut -d'"' -f2
}
# csv_level <resource> [extra query]: the level in the CSV; nothing when not listed
csv_level() {
    get "$admin_jar" "$tmp/report.csv" "$report_url?format=csv${2:-}"
    # by the header's name: SPEC-031 added a column after it
    python3 -I -c '
import sys, csv
rows = list(csv.reader(open(sys.argv[1], newline="")))
print("".join(r[rows[0].index("level")] for r in rows[1:] if r[0] == sys.argv[2]))' "$tmp/report.csv" "$1"
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"

r_d="$(upload "$images/D-signed-personal.jpg")"
r_low="$(upload "$images/C-signed.jpg")"
rs_sql "UPDATE c2pa_check_privacy SET findings = '[{\"category\":\"rights\",\"where\":\"file\",\"item\":\"x\"}]'
    WHERE resource = $r_low"
sum_before="$(tables_sum)"

# --- General ---
check "AC9 saving General returns 200" eq "$(save "$admin_jar" "$tmp/saved.html" c2pa_check_profile=general)" "200"
check "AC9 the page shows General as chosen" eq "$(chosen "$tmp/saved.html")" "general"
check "AC9 General: serial number is medium in the panel" eq "$(panel_level "$r_d" device_serial)" "medium"
check "AC9 General: rights is low in the CSV" eq "$(csv_level "$r_low")" "low"

# --- AC9: Source protection ---
check "AC9 saving Source protection returns 200" \
    eq "$(save "$admin_jar" "$tmp/saved.html" c2pa_check_profile=source)" "200"
check "AC9 the page shows Source protection as chosen" eq "$(chosen "$tmp/saved.html")" "source"
get "$admin_jar" "$tmp/setup.html" "$setup_url"
check "AC9 also when opened again" eq "$(chosen "$tmp/setup.html")" "source"
check "AC9 Source protection: serial number is high in the panel" eq "$(panel_level "$r_d" device_serial)" "high"
check "AC9 Source protection: rights is medium in the CSV" eq "$(csv_level "$r_low")" "medium"
check "AC9 ... and in the choice of medium" eq "$(csv_level "$r_low" '&level=medium')" "medium"
check "AC9 ... and not in the choice of low" eq "$(csv_level "$r_low" '&level=low')" ""
get "$admin_jar" "$tmp/report.html" "$report_url"
# Source protection has no low category
check "AC9 Source protection: the report counts no low" grep -q 'data-count="level-low">0<' "$tmp/report.html"
check "AC9 no stored row changed" eq "$(tables_sum)" "$sum_before"

# --- AC5: others see nothing ---
get "$user_jar" "$tmp/user-view.html" "$rs_url/pages/view.php?ref=$r_d"
check "AC5 user: no level or advice on the resource page" \
    not grep -qE 'data-c2pa-level|c2pa-check-advice' "$tmp/user-view.html"
get "$user_jar" "$tmp/user-setup.html" "$setup_url"
check "AC5 user: no profile" not grep -q 'c2pa_check_profile' "$tmp/user-setup.html"

# --- AC10: what does not change the profile ---
before="$(stored)"
check "AC10 Source protection is stored" grep -qE '"c2pa_check_profile" *: *"source"' <<< "$before"
for field in c2pa_check_profile=strict c2pa_check_profile= 'c2pa_check_profile[]=general' other=general; do
    check "AC10 $field: 200" eq "$(save "$admin_jar" "$tmp/out.html" "$field")" "200"
    check "AC10 $field: not saved" eq "$(stored)" "$before"
done
check "AC10 no token: refused" eq "$(curl -s -b "$admin_jar" -o /dev/null -w '%{http_code}' "$setup_url" \
    --data-urlencode c2pa_check_profile=general)" "400"
check "AC10 no token: not saved" eq "$(stored)" "$before"
get "$admin_jar" "$tmp/out.html" "$setup_url?c2pa_check_profile=general"
check "AC10 GET: not saved" eq "$(stored)" "$before"
check "AC10 GET: still shown as chosen" eq "$(chosen "$tmp/out.html")" "source"
check "AC10 user with a token: the request arrives" \
    eq "$(save "$user_jar" "$tmp/out.html" c2pa_check_profile=general)" "200"
check "AC10 user with a token: not saved" eq "$(stored)" "$before"
curl -s -o /dev/null "$setup_url" --data-urlencode c2pa_check_profile=general
check "AC10 no session: not saved" eq "$(stored)" "$before"

rs_set_plugin "$admin_jar" deactivate "$plugin"
# ResourceSpace itself sends visitors of an inactive plugin's pages to the start page
check "AC10 not active: no setup page" eq \
    "$(curl -s -b "$admin_jar" -o "$tmp/inactive.html" -w '%{http_code}' "$setup_url")" "302"
check "AC10 not active: no choice" not grep -q 'c2pa_check_profile' "$tmp/inactive.html"
save "$admin_jar" "$tmp/out.html" c2pa_check_profile=general >/dev/null
check "AC10 not active: not saved" eq "$(stored)" "$before"
rs_set_plugin "$admin_jar" activate "$plugin"
get "$admin_jar" "$tmp/setup.html" "$setup_url"
check "AC9 the choice is still there after activating again" eq "$(chosen "$tmp/setup.html")" "source"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
