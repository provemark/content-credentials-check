#!/usr/bin/env bash
# SPEC-001 amendment 2, AC13 against the development ResourceSpace in docker/:
# the plugin's rows stay while a resource is in the deleted state and go when
# ResourceSpace removes it from the database. Which tables a final deletion
# changes is compared with a final deletion while the plugin is deactivated:
# the only extra tables may be the plugin's own.
#
# Usage: tests/integration/delete-resource.sh
# Leaves behind: one uploaded test resource and its rows (the "other"
# resource), and the rows of the resource deleted while the plugin was
# deactivated. The plugin ends deactivated.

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

upload() {
    local ref code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$1" -o /dev/null -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$1") into $ref returned HTTP $code"
    echo "$ref"
}
delete() { rs_api "function=delete_resource&param1=$1"; }
rows() {
    echo "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_verification WHERE resource = $1")" \
        "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_privacy WHERE resource = $1")" \
        "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_review WHERE resource = $1")" \
        "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_link WHERE resource = $1")" # SPEC-031 AC8
}
resource_exists() { rs_sql "SELECT COUNT(*) FROM resource WHERE ref = $1"; }
plugin_rows_of() {
    rs_sql "SELECT * FROM c2pa_check_verification WHERE resource = $1; SELECT * FROM c2pa_check_privacy WHERE resource = $1; SELECT * FROM c2pa_check_review WHERE resource = $1; SELECT * FROM c2pa_check_link WHERE resource = $1"
}
# "<table> <checksum>" for every table of the database, sorted. For table
# user, the columns last_active and logged_in are left out: ResourceSpace
# updates them on any signed-in request (measured: they changed after one
# API call, with the plugin deactivated and without the hook).
checksums() {
    local tables user_columns
    tables="$(rs_sql "SET SESSION group_concat_max_len = 16777216; SELECT GROUP_CONCAT(table_name ORDER BY table_name) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_name <> 'user'")"
    user_columns="$(rs_sql "SET SESSION group_concat_max_len = 16777216; SELECT GROUP_CONCAT(CONCAT('IFNULL(\`', column_name, '\`, \'\')') ORDER BY ordinal_position)
        FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'user'
        AND column_name NOT IN ('last_active', 'logged_in')")"
    {
        rs_sql "CHECKSUM TABLE $tables" | awk '{ sub(/^[^.]*\./, "", $1); print $1, $2 }'
        echo "user $(rs_sql "SET SESSION group_concat_max_len = 16777216; SELECT MD5(GROUP_CONCAT(CONCAT_WS(0x1f, $user_columns) ORDER BY ref SEPARATOR 0x1e)) FROM user")"
    } | sort
}
# the tables whose checksum differs between two checksum listings
changed() { join "$1" "$2" | awk '$2 != $3 { print $1 }' | sort; }
# a final deletion (twice delete_resource), with the tables it changed in $2
final_delete() {
    delete "$1" >/dev/null
    checksums > "$tmp/before"
    delete "$1" >/dev/null
    checksums > "$tmp/after"
    changed "$tmp/before" "$tmp/after" > "$2"
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
log_start="$(log_lines)"

r_del="$(upload "$images/D-signed-personal.jpg")"
r_off="$(upload "$images/C-signed.jpg")"
r_other="$(upload "$images/B-exif-personal.jpg")"
# SPEC-022 AC8: a mark for each, as a review stores it
for ref in "$r_del" "$r_off" "$r_other"; do
    rs_sql "INSERT INTO c2pa_check_review (resource, file_sha256, places, verdict, reviewed_by, reviewed_at)
        SELECT resource, file_sha256, '', status, 1, NOW() FROM c2pa_check_verification WHERE resource = $ref"
done
check "rows exist for the resource to delete" eq "$(rows "$r_del")" "1 1 1 3"
other_before="$(plugin_rows_of "$r_other")"

# --- first deletion: moved to the deleted state, rows stay ---
delete "$r_del" >/dev/null
check "AC13 first deletion keeps the resource (deleted state)" \
    eq "$(rs_sql "SELECT archive FROM resource WHERE ref = $r_del")" "3"
check "AC13 rows remain in the deleted state" eq "$(rows "$r_del")" "1 1 1 3"

# --- reference: a final deletion with the plugin deactivated ---
rs_set_plugin "$admin_jar" deactivate "$plugin"
final_delete "$r_off" "$tmp/changed-off"
check "reference resource is gone" eq "$(resource_exists "$r_off")" "0"
check "reference keeps its rows (plugin was off)" eq "$(rows "$r_off")" "1 1 1 1"

# --- final deletion with the plugin active ---
rs_set_plugin "$admin_jar" activate "$plugin"
# r_del is already in the deleted state: one more call removes it
checksums > "$tmp/before"
delete "$r_del" >/dev/null
checksums > "$tmp/after"
changed "$tmp/before" "$tmp/after" > "$tmp/changed-on"
check "AC13 resource is gone" eq "$(resource_exists "$r_del")" "0"
check "AC13 rows are gone after the final deletion" eq "$(rows "$r_del")" "0 0 0 0"
check "AC13 rows of another resource unchanged" eq "$(plugin_rows_of "$r_other")" "$other_before"
{ cat "$tmp/changed-off"; printf '%s\n' c2pa_check_link c2pa_check_privacy c2pa_check_review c2pa_check_verification; } | sort -u > "$tmp/allowed"
extra="$(comm -23 "$tmp/changed-on" "$tmp/allowed" | tr '\n' ' ')"
check "AC13 no table changed beyond the reference and the plugin's tables" eq "$extra" ""
[ -n "$extra" ] && echo "     extra tables: $extra"
echo "     reference deletion changed: $(tr '\n' ' ' < "$tmp/changed-off")"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
