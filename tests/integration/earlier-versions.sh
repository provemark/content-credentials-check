#!/usr/bin/env bash
# SPEC-015, AC4 (the row), AC6 and AC7, against the development
# ResourceSpace in docker/: fixture I (Content Credentials with a signed
# parent as ingredient) gives exactly the expected findings with rules
# version 4; no title, file name or thumbnail reference is stored or
# logged; the stored original is unchanged.
#
# Usage: tests/integration/earlier-versions.sh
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
    local file="$1" ref code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$file" -o "$tmp/upload.out" -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$file") into $ref returned HTTP $code"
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
# the stored findings, compared with the expected list as JSON
same_findings() {
    python3 -I -c 'import json,sys; sys.exit(json.loads(sys.argv[1]) != json.loads(sys.argv[2]))' "$1" "$2"
}
row_text() { rs_sql "SELECT CONCAT_WS('|', status, findings, manifest_scanned, IFNULL(error, ''), exiftool_version) FROM c2pa_check_privacy WHERE resource = $1"; }
no_values() {
    local text="$1" v
    for v in 'portrait' 'fictitious' 'I-signed' 'jumbf' 'image/jpeg' 'urn:'; do
        case "$text" in *"$v"*) echo "found: $v" >&2; return 1 ;; esac
    done
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

# --- AC4: fixture I ---
i="$(upload "$images/I-signed-ingredient.jpg")"
check "AC4 I is valid" eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $i")" "valid"
check "AC4 I scanned, manifests included" eq "$(pcol "$i" "CONCAT(status, '/', manifest_scanned)")" "done/1"
check "AC4 I rules_version 4" eq "$(pcol "$i" rules_version)" "4"
i_expected='[
 {"category":"embedded_image","where":"manifest","item":"ingredient.thumbnail"},
 {"category":"file_name","where":"ingredient_manifest","item":"claim.title"},
 {"category":"embedded_image","where":"ingredient_manifest","item":"claim.thumbnail"}]'
check "AC4 I findings exactly as expected" same_findings "$(pcol "$i" findings)" "$i_expected"

# --- AC7: no values ---
check "AC7 no title, file name or reference stored" no_values "$(row_text "$i")"
check "AC7 stored original unchanged" eq "$(stored_sha "$i")" "$(sha "$images/I-signed-ingredient.jpg")"
new_log="$(new_log_lines "$log_start")"
check "AC7 nothing of I in the error log" no_values "$new_log"
check "AC7 no PHP message in the error log" eq "$(printf '%s' "$new_log" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
