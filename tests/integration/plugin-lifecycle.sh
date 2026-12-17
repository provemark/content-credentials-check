#!/usr/bin/env bash
# SPEC-001 AC1-AC4 and AC9 against the development ResourceSpace in docker/.
#
# Activates the plugin through the Plugins page, opens its setup page as an
# administrator and as a user without permission "a", deactivates it, and
# checks that no resource row and no filestore file changed (outside
# ResourceSpace's own tmp/ folder). Errors are looked for in two places: the
# Apache/PHP error log, and the pages themselves, because ResourceSpace's
# errorhandler() shows warnings on the page instead of logging them.
#
# Usage: tests/integration/plugin-lifecycle.sh
# Leaves behind: a test user "c2pa_test_user" (General Users), one uploaded
# fixture if the library was empty. The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }

page_has_error() { grep -qE "Sorry, an error has occurred|Fatal error|Warning:|Notice:" "$1"; }
log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }

filestore_listing() {
    docker exec "$rs_app" sh -c 'cd /var/www/html/filestore && find . -type f ! -path "./tmp/*" -exec sha256sum {} + | sort'
}
resource_checksum() { rs_sql 'CHECKSUM TABLE resource' | cut -f2; }

# --- Preconditions: a resource exists; a user without permission "a" ---
if [ "$(rs_sql 'SELECT COUNT(*) FROM resource WHERE ref > 0')" = "0" ]; then
    r="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    rs_api "function=upload_multipart&param1=$r&param2=0&param3=0" \
        -F "file=@$root/tests/fixtures/images/D-signed-personal.jpg;type=image/jpeg" >/dev/null
fi
some_resource="$(rs_sql 'SELECT MIN(ref) FROM resource WHERE ref > 0')"

test_user=c2pa_test_user
test_password="Tu-$(openssl rand -hex 10)-Aa9!"
user_ref="$(rs_sql "SELECT ref FROM user WHERE username='$test_user'")"
if [ -z "$user_ref" ]; then
    user_ref="$(rs_api "function=new_user&param1=$test_user&param2=2" \
        | python3 -I -c 'import sys, json; print(json.load(sys.stdin)["data"]["ref"])')"
fi
user_json="$(printf '{"password":"%s","fullname":"Test User (fictitious)","email":"user@example.test","usergroup":2,"approved":1}' "$test_password")"
rs_api "function=save_user&param1=$user_ref&param2=$(python3 -I -c 'import sys, urllib.parse; print(urllib.parse.quote(sys.argv[1]))' "$user_json")" >/dev/null

admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
rs_login "$admin_jar" "$username" "$password"
rs_login "$user_jar" "$test_user" "$test_password"

# Start deactivated
rs_sql "UPDATE plugins SET inst_version = NULL WHERE name = '$plugin'"

files_before="$(filestore_listing)"
resource_before="$(resource_checksum)"
log_start="$(log_lines)"

# --- AC1: activate through the Plugins page ---
token="$(rs_csrf "$admin_jar" pages/team/team_plugins.php)"
curl -s -b "$admin_jar" -o "$tmp/activate.html" "$rs_url/pages/team/team_plugins.php" \
    --data-urlencode "activate=$plugin" --data-urlencode "CSRFToken=$token"
row="$(rs_sql "SELECT inst_version, title, config_url FROM plugins WHERE name = '$plugin'")"
check "AC1 plugins.inst_version is 0.1 after activation" eq "$(cut -f1 <<< "$row")" "$(rs_plugin_version)"
check "AC1 plugins.title matches the YAML" eq "$(cut -f2 <<< "$row")" "Content Credentials check"
check "AC1 plugins.config_url matches the YAML" eq "$(cut -f3 <<< "$row")" "plugins/c2pa_check/pages/setup.php"
check "AC1 activation page shows no error" not page_has_error "$tmp/activate.html"

# --- AC3: setup page as administrator ---
code="$(curl -s -b "$admin_jar" -o "$tmp/setup-admin.html" -w '%{http_code}' "$rs_url/plugins/$plugin/pages/setup.php")"
check "AC3 setup page returns 200 for an administrator" eq "$code" "200"
check "AC3 setup page shows no error" not page_has_error "$tmp/setup-admin.html"
for id in php openssl mbstring verifier exiftool; do
    check "AC3 check '$id' passed" grep -q "data-check=\"$id\" data-ok=\"yes\"" "$tmp/setup-admin.html"
done
check "AC3 shows PHP 8.3.6" grep -q ">8.3.6<" "$tmp/setup-admin.html"
check "AC3 shows the locked verifier version" grep -qF ">$(rs_locked_verifier_version)<" "$tmp/setup-admin.html"
exiftool_version="$(docker exec "$rs_app" exiftool -ver)"
check "AC3 shows ExifTool $exiftool_version" grep -q ">$exiftool_version<" "$tmp/setup-admin.html"
check "AC3 states that the plugin is operational" grep -q 'data-operational="yes"' "$tmp/setup-admin.html"

# --- AC4: setup page as a user without permission "a" ---
curl -s -b "$user_jar" -o "$tmp/setup-user.html" "$rs_url/plugins/$plugin/pages/setup.php"
denied="$(docker exec "$rs_app" php -r 'include "/var/www/html/languages/en.php"; echo $lang["error-permissiondenied"];')"
check "AC4 non-administrator gets the permission-denied text" grep -qF "$denied" "$tmp/setup-user.html"
check "AC4 non-administrator sees no check results" not grep -q "data-check=" "$tmp/setup-user.html"
check "AC4 non-administrator sees no versions" not grep -qE "8\.3\.6|0\.12\.1" "$tmp/setup-user.html"

# --- AC2: deactivate ---
token="$(rs_csrf "$admin_jar" pages/team/team_plugins.php)"
curl -s -b "$admin_jar" -o "$tmp/deactivate.html" "$rs_url/pages/team/team_plugins.php" \
    --data-urlencode "deactivate=$plugin" --data-urlencode "CSRFToken=$token"
check "AC2 plugins.inst_version is NULL after deactivation" \
    eq "$(rs_sql "SELECT IFNULL(inst_version, 'NULL') FROM plugins WHERE name = '$plugin'")" "NULL"

# --- AC9: nothing changed (measured before AC2's page loads, which count hits) ---
check "AC9 no filestore file changed outside tmp/" eq "$(filestore_listing)" "$files_before"
check "AC9 no row in resource changed" eq "$(resource_checksum)" "$resource_before"

# --- AC2: pages still load ---
for p in "pages/home.php" "pages/search.php" "pages/view.php?ref=$some_resource"; do
    code="$(curl -s -b "$admin_jar" -o "$tmp/page.html" -w '%{http_code}' "$rs_url/$p")"
    check "AC2 $p loads with HTTP 200" eq "$code" "200"
    check "AC2 $p shows no error" not page_has_error "$tmp/page.html"
done

# --- AC1/AC2: error log ---
new_log="$(new_log_lines "$log_start")"
check "AC1/AC2 no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
