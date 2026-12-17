#!/usr/bin/env bash
# SPEC-001 amendment 2, AC14 against the development ResourceSpace in docker/:
# the plugin is active for every user or for none. The Plugins page offers no
# group selection for it, and while its enabled_groups column names only the
# administrators' group, an upload by a user of another, non-administrator
# group is still verified and scanned.
#
# General Users have no permission "c" (create resources) in this
# installation, so the test makes its own group with "c" and without "a".
#
# Usage: tests/integration/group-activation.sh
# Leaves behind: the group "C2PA test uploaders (fictitious)", the user
# "c2pa_test_uploader" and one uploaded test resource with its rows. The
# plugin ends deactivated, with no groups selected.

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
not() { ! "$@"; }

# set the plugin's enabled_groups and clear ResourceSpace's "plugins" query
# cache, as pages/team/team_plugins_groups.php does; without the clearing
# the change has no effect (measured)
set_enabled_groups() {
    rs_sql "UPDATE plugins SET enabled_groups = '$1' WHERE name = '$plugin'"
    # shellcheck disable=SC2016 # PHP code
    docker exec -u www-data "$rs_app" php -r '
        include "/var/www/html/include/boot.php"; clear_query_cache("plugins");'
}

cleanup() {
    set_enabled_groups ""
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }

# rs_api_as <user> <key> <query> [curl args]: the API as another user
rs_api_as() {
    local user="$1" key="$2" q="user=$1&$3"; shift 3
    local sign; sign="$(printf '%s' "$key$q" | shasum -a 256 | cut -d' ' -f1)"
    curl -s -X POST "$rs_url/api/" --form-string "user=$user" \
        --form-string "query=$q" --form-string "sign=$sign" "$@"
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
check "AC14 plugins row has disable_group_select 1" \
    eq "$(rs_sql "SELECT disable_group_select FROM plugins WHERE name = '$plugin'")" "1"

# --- the Plugins page offers no group selection for the plugin ---
curl -s -b "$admin_jar" -o "$tmp/plugins.html" "$rs_url/pages/team/team_plugins.php"
check "Plugins page lists the plugin" grep -q "Content Credentials check" "$tmp/plugins.html"
check "AC14 Plugins page has no group access link for the plugin" \
    not grep -q "team_plugins_groups.php?plugin=$plugin" "$tmp/plugins.html"

# --- a group with permission "c" and without "a", and a user in it ---
group_name="C2PA test uploaders (fictitious)"
group="$(rs_sql "SELECT ref FROM usergroup WHERE name = '$group_name'")"
if [ -z "$group" ]; then
    rs_sql "INSERT INTO usergroup (name, permissions) VALUES ('$group_name', 's,g,c,e0,e-1,e-2,f*,j*')"
    group="$(rs_sql "SELECT ref FROM usergroup WHERE name = '$group_name'")"
fi
check "test group has no permission a" \
    not grep -qE '(^|,)a(,|$)' <<< "$(rs_sql "SELECT permissions FROM usergroup WHERE ref = $group")"
uploader=c2pa_test_uploader
uref="$(rs_sql "SELECT ref FROM user WHERE username = '$uploader'")"
if [ -z "$uref" ]; then
    uref="$(rs_api "function=new_user&param1=$uploader&param2=$group" \
        | python3 -I -c 'import sys, json; print(json.load(sys.stdin)["data"]["ref"])')"
fi
json="$(printf '{"password":"Tu-%s-Aa9!","fullname":"Test Uploader (fictitious)","email":"uploader@example.test","usergroup":%s,"approved":1}' \
    "$(openssl rand -hex 10)" "$group")"
rs_api "function=save_user&param1=$uref&param2=$(python3 -I -c 'import sys, urllib.parse; print(urllib.parse.quote(sys.argv[1]))' "$json")" >/dev/null
check "uploader is in the test group" eq "$(rs_sql "SELECT usergroup FROM user WHERE ref = $uref")" "$group"
# shellcheck disable=SC2016 # PHP code
ukey="$(docker exec -u www-data "$rs_app" php -r '
    include "/var/www/html/include/boot.php"; include_once "/var/www/html/include/api_functions.php";
    echo get_api_key((int) $argv[1]);' "$uref")"
check "uploader's API key computed" grep -qE '^[0-9a-f]{64}$' <<< "$ukey"

# --- the plugin coupled to the administrators' group only ---
admin_group="$(rs_sql "SELECT usergroup FROM user WHERE username = '$username'")"
set_enabled_groups "$admin_group"
check "enabled_groups names only the administrators' group" \
    eq "$(rs_sql "SELECT enabled_groups FROM plugins WHERE name = '$plugin'")" "$admin_group"
check "the uploader's group is not among them" not eq "$group" "$admin_group"
log_start="$(log_lines)"

ref="$(rs_api_as "$uploader" "$ukey" 'function=create_resource&param1=1&param2=0' | tr -d '"')"
check "uploader created a resource" grep -qE '^[0-9]+$' <<< "$ref"
code="$(rs_api_as "$uploader" "$ukey" "function=upload_multipart&param1=$ref&param2=0&param3=0" \
    -F "file=@$images/C-signed.jpg" -o /dev/null -w '%{http_code}')"
check "uploader's upload succeeded" eq "$code" "204"
check "AC14 upload by the uploader was verified" \
    eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $ref")" "valid"
check "AC14 upload by the uploader was scanned" \
    eq "$(rs_sql "SELECT status FROM c2pa_check_privacy WHERE resource = $ref")" "done"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
