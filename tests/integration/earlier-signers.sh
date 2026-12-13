#!/usr/bin/env bash
# SPEC-028, AC4, AC5 (the row), AC7 and AC8, against the development
# ResourceSpace in docker/: fixture K (a parent signed by a test signer whose
# certificate names a fictitious person, and an action text, as ingredient)
# gives the earlier signer and the action text as findings at the
# ingredient's manifest, with rules version 7; no name or text is stored or
# logged; the stored original is unchanged. Fixture L (fixture I signed again with the
# parent's ingredient thumbnail redacted) gives no ingredient thumbnail at
# the earlier version (AC4).
#
# Usage: tests/integration/earlier-signers.sh
# Leaves behind: the uploaded test resources and their rows. The plugin ends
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
    for v in 'Test Person' 'fictitious' 'Retouched' 'C2PA_ResourceSpace TEST' 'jumbf' 'urn:'; do
        case "$text" in *"$v"*) echo "found: $v" >&2; return 1 ;; esac
    done
}

rs_login "$admin_jar" "$username" "$password"
rs_test_user_login "$user_jar"
rs_set_plugin "$admin_jar" activate "$plugin"
log_start="$(log_lines)"

# --- AC5: fixture K, the row ---
k="$(upload "$images/K-signed-earlier-signer.jpg")"
check "AC5 K is valid" eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $k")" "valid"
check "AC5 K scanned, manifests included" eq "$(pcol "$k" "CONCAT(status, '/', manifest_scanned)")" "done/1"
check "AC5 K rules_version 7" eq "$(pcol "$k" rules_version)" "7"
has_finding() {
    python3 -I -c 'import json,sys; sys.exit(json.loads(sys.argv[2]) not in json.loads(sys.argv[1]))' "$1" "$2"
}
for item in signer.organization signer.name; do
    check "AC5 K earlier_signer $item at the ingredient's manifest" has_finding "$(pcol "$k" findings)" \
        '{"category":"earlier_signer","where":"ingredient_manifest","item":"'"$item"'"}'
done
check "AC5 K action_text at the ingredient's manifest" has_finding "$(pcol "$k" findings)" \
    '{"category":"action_text","where":"ingredient_manifest","item":"action.description"}'
check "AC5 K the active signer is no finding" eq "$(pcol "$k" findings | grep -c '"earlier_signer","where":"manifest"')" 0

# --- AC4: fixture L, the parent's ingredient thumbnail redacted ---
l="$(upload "$images/L-signed-redacted-thumbnail.jpg")"
check "AC4 L is valid" eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $l")" "valid"
check "AC4 L scanned, manifests included" eq "$(pcol "$l" "CONCAT(status, '/', manifest_scanned)")" "done/1"
check "AC4 L no ingredient thumbnail at the earlier version" eq \
    "$(pcol "$l" findings | grep -c '"embedded_image","where":"ingredient_manifest","item":"ingredient.thumbnail"')" 0
check "AC4 L the earlier versions' own thumbnails remain" has_finding "$(pcol "$l" findings)" \
    '{"category":"embedded_image","where":"ingredient_manifest","item":"claim.thumbnail"}'
check "AC4 L stored original unchanged" eq "$(stored_sha "$l")" "$(sha "$images/L-signed-redacted-thumbnail.jpg")"

# --- AC7: a row of the former rules is checked once more by cron ---
k_findings="$(pcol "$k" findings)"
rs_sql "UPDATE c2pa_check_privacy SET rules_version = 6, findings = '[]' WHERE resource = $k"
docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron.out" 2>&1
check "AC7 cron completed" grep -q "All tasks complete" "$tmp/cron.out"
check "AC7 K has rules_version 7 again" eq "$(pcol "$k" rules_version)" "7"
check "AC7 K has its findings again" same_findings "$(pcol "$k" findings)" "$k_findings"

# --- AC8: no values ---
check "AC8 no name stored in the privacy row" no_values "$(row_text "$k")"
check "AC8 no redaction URI stored for L" no_values "$(row_text "$l")"
check "AC8 stored original unchanged" eq "$(stored_sha "$k")" "$(sha "$images/K-signed-earlier-signer.jpg")"
new_log="$(new_log_lines "$log_start")"
check "AC8 nothing of K in the error log" no_values "$new_log"
check "AC8 no PHP message in the error log" eq "$(printf '%s' "$new_log" | grep -cE 'PHP|c2pa')" 0

if [ "$fails" -gt 0 ]; then
    echo "$fails failed"; exit 1
fi
echo "all passed"
