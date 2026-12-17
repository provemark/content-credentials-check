#!/usr/bin/env bash
# SPEC-004 AC1-AC5, AC8 and amendment 1 AC10 against the development ResourceSpace in docker/.
# AC6, AC7 and AC9 are unit tests (tests/unit/PanelTest.php,
# tests/unit/ViewHookTest.php).
#
# Uploads three files through the API (one while the plugin is inactive, so
# it has no row), then opens their resource pages as an administrator, as a
# user without permission "a", and through an external share link, and
# checks the panel. Measures that viewing changes nothing: the plugin's
# table, the resource table (except new_hit_count, which view.php itself
# raises on every view: update_hitcount()), the filestore, the error log.
#
# Usage: tests/integration/view-panel.sh
# Leaves behind: three test resources, a share key for one of them, the test
# user "c2pa_test_user". The plugin ends deactivated.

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
not() { ! "$@"; }

cleanup() {
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

page_has_error() { grep -qE "Sorry, an error has occurred|Fatal error|Warning:|Notice:" "$1"; }
log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
filestore_listing() {
    docker exec "$rs_app" sh -c 'cd /var/www/html/filestore && find . -type f ! -path "./tmp/*" -exec sha256sum {} + | sort'
}
table_digest() {
    # $1 table, $2 column to leave out ('' for none); one digest of every row
    local cols
    cols="$(rs_sql "SELECT GROUP_CONCAT(CONCAT('IFNULL(CAST(\`', column_name, '\` AS CHAR), \"~\")')
        ORDER BY ordinal_position SEPARATOR ',') FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = '$1' AND column_name <> '$2'")"
    rs_sql "SET SESSION group_concat_max_len = 67108864;
        SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', $cols) SEPARATOR '\n')) FROM (SELECT * FROM \`$1\` ORDER BY 1) t"
}

upload() {
    local ref
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$1" -o /dev/null
    echo "$ref"
}
view() { curl -s -b "$1" -o "$2" -w '%{http_code}' "$rs_url/pages/view.php?ref=$3${4:+&k=$4}"; }

# --- Test user without permission "a" ---
test_user=c2pa_test_user
test_password="Tu-$(openssl rand -hex 10)-Aa9!"
user_ref="$(rs_sql "SELECT ref FROM user WHERE username='$test_user'")"
if [ -z "$user_ref" ]; then
    user_ref="$(rs_api "function=new_user&param1=$test_user&param2=2" \
        | python3 -I -c 'import sys, json; print(json.load(sys.stdin)["data"]["ref"])')"
fi
user_json="$(printf '{"password":"%s","fullname":"Test User (fictitious)","email":"user@example.test","usergroup":2,"approved":1}' "$test_password")"
rs_api "function=save_user&param1=$user_ref&param2=$(python3 -I -c 'import sys, urllib.parse; print(urllib.parse.quote(sys.argv[1]))' "$user_json")" >/dev/null
rs_login "$admin_jar" "$username" "$password"
rs_login "$user_jar" "$test_user" "$test_password"

# --- Resources: one uploaded while inactive (no row), one valid, one altered ---
rs_set_plugin "$admin_jar" deactivate "$plugin"
r_unchecked="$(upload "$images/A-plain.jpg")"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
r_valid="$(upload "$images/C-signed.jpg")"
docker exec -i "$rs_app" exiftool -q -XMP-dc:Title=changed -o - - < "$images/C-signed.jpg" > "$tmp/C-altered.jpg"
r_invalid="$(upload "$tmp/C-altered.jpg")"
check "setup: no row for the resource uploaded while inactive" \
    eq "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_verification WHERE resource = $r_unchecked")" "0"
check "setup: altered file stored as invalid" \
    eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $r_invalid")" "invalid"

# shellcheck disable=SC2016 # PHP code
share_key="$(docker exec -u www-data "$rs_app" php -r '
    include "/var/www/html/include/boot.php";
    $userref = 1; $usergroup = 3; // generate_resource_access_key() reads these globals
    echo generate_resource_access_key((int) $argv[1], 1, 0, "", "share@example.test");' "$r_valid")"
check "setup: share key created" eq "${#share_key}" "10"

# --- Snapshot before viewing (AC8) ---
verification_before="$(table_digest c2pa_check_verification '')"
resource_before="$(table_digest resource new_hit_count)"
files_before="$(filestore_listing)"
log_start="$(log_lines)"

# --- AC1 and AC4: valid, as administrator ---
check "AC1 admin page returns 200" eq "$(view "$admin_jar" "$tmp/admin-valid.html" "$r_valid")" "200"
check "AC1 panel status valid" has "$tmp/admin-valid.html" 'data-c2pa-status="valid"'
check "AC1 valid sentence" has "$tmp/admin-valid.html" "the file has not changed since it was signed"
check "AC1 verifier version shown" has "$tmp/admin-valid.html" "$(rs_locked_verifier_version)"
check "AC1 no failure list" not has "$tmp/admin-valid.html" "data-c2pa-failures"
check "AC1 exactly one panel" eq "$(grep -o 'data-c2pa-status=' "$tmp/admin-valid.html" | wc -l | tr -d ' ')" "1"
check "AC4 administrator sees the details" has "$tmp/admin-valid.html" "data-c2pa-admin"
check "AC4 administrator sees the file hash" has "$tmp/admin-valid.html" "$(shasum -a 256 "$images/C-signed.jpg" | cut -d' ' -f1)"
check "AC1 page shows no error" not page_has_error "$tmp/admin-valid.html"
check "AC10 the plugin stylesheet is linked" has "$tmp/admin-valid.html" "plugins/$plugin/css/style.css"
check "AC10 valid has the shield-check icon" has "$tmp/admin-valid.html" '<i class="icon-shield-check" aria-hidden="true"></i>'
check "AC10 the stylesheet is served" eq "$(curl -s -o /dev/null -w '%{http_code}' "$rs_url/plugins/$plugin/css/style.css")" "200"

# --- AC1 and AC4: valid, as a user without permission "a" ---
check "AC1 user page returns 200" eq "$(view "$user_jar" "$tmp/user-valid.html" "$r_valid")" "200"
check "AC1 user sees panel status valid" has "$tmp/user-valid.html" 'data-c2pa-status="valid"'
check "AC4 user does not see the details" not has "$tmp/user-valid.html" "data-c2pa-admin"
check "AC4 user does not see the file hash" not has "$tmp/user-valid.html" "$(shasum -a 256 "$images/C-signed.jpg" | cut -d' ' -f1)"
check "AC1 user page shows no error" not page_has_error "$tmp/user-valid.html"

# --- AC2: invalid with codes ---
view "$admin_jar" "$tmp/admin-invalid.html" "$r_invalid" >/dev/null
check "AC2 panel status invalid" has "$tmp/admin-invalid.html" 'data-c2pa-status="invalid"'
check "AC2 lists signingCredential.untrusted" has "$tmp/admin-invalid.html" 'data-code="signingCredential.untrusted"'
check "AC2 lists assertion.dataHash.mismatch" has "$tmp/admin-invalid.html" 'data-code="assertion.dataHash.mismatch"'
check "AC2 sentence for assertion.dataHash.mismatch" has "$tmp/admin-invalid.html" "The file content changed after it was signed."
check "AC2 page shows no error" not page_has_error "$tmp/admin-invalid.html"
check "AC10 invalid has the shield-x icon" has "$tmp/admin-invalid.html" '<i class="icon-shield-x" aria-hidden="true"></i>'

# --- AC3: no row ---
view "$user_jar" "$tmp/user-unchecked.html" "$r_unchecked" >/dev/null
check "AC3 panel status not-checked" has "$tmp/user-unchecked.html" 'data-c2pa-status="not-checked"'
check "AC3 not-checked sentence" has "$tmp/user-unchecked.html" "Not checked. The file was uploaded before the plugin was active."

# --- AC5: external share link, not logged in ---
check "AC5 share link page returns 200" eq "$(view /dev/null "$tmp/share.html" "$r_valid" "$share_key")" "200"
check "AC5 share link shows the resource" has "$tmp/share.html" 'id="previewimage"'
check "AC5 share link shows no panel" not has "$tmp/share.html" "data-c2pa-status"
check "AC5 share link page shows no error" not page_has_error "$tmp/share.html"

# --- AC8: viewing changed nothing ---
check "AC8 no row of c2pa_check_verification changed" eq "$(table_digest c2pa_check_verification '')" "$verification_before"
check "AC8 no row of resource changed (except new_hit_count)" eq "$(table_digest resource new_hit_count)" "$resource_before"
check "AC8 no filestore file changed outside tmp/" eq "$(filestore_listing)" "$files_before"
new_log="$(new_log_lines "$log_start")"
check "AC8 no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
