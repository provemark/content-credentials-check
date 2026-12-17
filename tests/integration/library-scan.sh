#!/usr/bin/env bash
# SPEC-006 AC1-AC4 and AC10 (scan) against the development ResourceSpace in
# docker/: resources that were there before the plugin are checked when
# ResourceSpace's cron job (batch/cron.php, hook "cron") runs, with the same
# rows an upload produces; what is already checked, in the deleted state or
# without a file is left alone; a missing original does not stop the run; a
# budget of 0 starts nothing.
#
# The budget of 0 uses the test-only constant C2PA_CHECK_TEST_SCAN_BUDGET in a
# temporary marked line in docker/config.php.
#
# Usage: tests/integration/library-scan.sh
# Leaves behind: the uploaded test resources and their rows. Restores
# config.php. The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
config="$root/docker/config.php"
marker='// c2pa_check integration test SPEC-006'
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }

# set_config "<PHP line>" or "": replace the marked line; prints nothing of config.php
set_config() {
    python3 -I - "$config" "$marker" "$1" <<'EOF'
import sys
path, marker, php = sys.argv[1:4]
text = open(path).read()
kept = "".join(l for l in text.splitlines(True) if marker not in l)
if php:
    kept = kept.rstrip("\n") + f"\n{php} {marker}\n"
open(path, "w").write(kept)
EOF
    sleep 3  # opcache.revalidate_freq is 2 s in the image
}

cleanup() {
    set_config ""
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
rows() {
    echo "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_verification WHERE resource = $1")" \
        "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_privacy WHERE resource = $1")"
}
# the rows without resource number and times, to compare a scan with an upload
content() {
    rs_sql "SELECT status, has_manifest, format, failure_codes, error, file_sha256, file_size, verifier_version
            FROM c2pa_check_verification WHERE resource = $1;
            SELECT status, findings, manifest_scanned, error, exiftool_version FROM c2pa_check_privacy WHERE resource = $1"
}
cron_run() {
    docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron-$1.out" 2>&1
}
original_path() {
    # shellcheck disable=SC2016 # PHP code
    docker exec -u www-data "$rs_app" php -r '
        include "/var/www/html/include/boot.php";
        $r = (int) $argv[1];
        $e = ps_value("SELECT file_extension value FROM resource WHERE ref = ?", ["i", $r], "");
        echo get_resource_path($r, true, "", false, $e);' "$1"
}
stored_sha() { docker exec "$rs_app" sha256sum "$(original_path "$1")" | cut -d' ' -f1; }

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
log_start="$(log_lines)"

# --- with the plugin active: references, one checked, one half-checked ---
ref_a="$(upload "$images/A-plain.jpg")"
ref_b="$(upload "$images/B-exif-personal.jpg")"
ref_c="$(upload "$images/C-signed.jpg")"
ref_d="$(upload "$images/D-signed-personal.jpg")"
r_done="$ref_d"
done_times="$(rs_sql "SELECT v.verified_at, p.scanned_at FROM c2pa_check_verification v JOIN c2pa_check_privacy p USING (resource) WHERE resource = $r_done")"
r_half="$(upload "$images/C-signed.jpg")"
rs_sql "DELETE FROM c2pa_check_privacy WHERE resource = $r_half"
check "half-checked resource has a verification row only" eq "$(rows "$r_half")" "1 0"

# --- with the plugin deactivated: the existing library ---
rs_set_plugin "$admin_jar" deactivate "$plugin"
r_a="$(upload "$images/A-plain.jpg")"
r_b="$(upload "$images/B-exif-personal.jpg")"
r_missing="$(upload "$images/C-signed.jpg")"
r_c="$(upload "$images/C-signed.jpg")"
r_d="$(upload "$images/D-signed-personal.jpg")"
r_deleted="$(upload "$images/C-signed.jpg")"
rs_api "function=delete_resource&param1=$r_deleted" >/dev/null
r_nofile="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
docker exec "$rs_app" mv "$(original_path "$r_missing")" "/tmp/c2pa-check-missing-$r_missing"
for r in "$r_a" "$r_b" "$r_missing" "$r_c" "$r_d" "$r_deleted" "$r_nofile"; do
    check "resource $r has no rows before the scan" eq "$(rows "$r")" "0 0"
done
check "the deleted resource is in the deleted state" eq "$(rs_sql "SELECT archive FROM resource WHERE ref = $r_deleted")" "3"
check "the resource without a file has no extension" eq "$(rs_sql "SELECT IFNULL(file_extension, '') FROM resource WHERE ref = $r_nofile")" ""

# --- a budget of 0 starts nothing ---
rs_set_plugin "$admin_jar" activate "$plugin"
set_config "define('C2PA_CHECK_TEST_SCAN_BUDGET', 0);"
cron_run budget0
check "AC3 budget 0: nothing checked" eq "$(rows "$r_a")" "0 0"
set_config ""

# --- the scan ---
cron_run scan
check "AC1 A checked like an upload" eq "$(content "$r_a")" "$(content "$ref_a")"
check "AC1 B checked like an upload" eq "$(content "$r_b")" "$(content "$ref_b")"
check "AC1 C checked like an upload" eq "$(content "$r_c")" "$(content "$ref_c")"
check "AC1 D checked like an upload" eq "$(content "$r_d")" "$(content "$ref_d")"
check "AC1 rows are not empty (D valid, B findings)" \
    eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $r_d")" "valid"
check "AC2 a checked resource is untouched" \
    eq "$(rs_sql "SELECT v.verified_at, p.scanned_at FROM c2pa_check_verification v JOIN c2pa_check_privacy p USING (resource) WHERE resource = $r_done")" "$done_times"
check "AC2 a half-checked resource gets both rows" eq "$(rows "$r_half")" "1 1"
check "AC2 the deleted resource is not checked" eq "$(rows "$r_deleted")" "0 0"
check "AC2 the resource without a file is not checked" eq "$(rows "$r_nofile")" "0 0"
check "AC4 the missing original gives error rows" \
    eq "$(rs_sql "SELECT CONCAT(v.error, ' ', p.error) FROM c2pa_check_verification v JOIN c2pa_check_privacy p USING (resource) WHERE resource = $r_missing")" "file_missing file_missing"
check "AC4 the next resource after it was checked" eq "$(rows "$r_c")" "1 1"
check "AC4 cron completed" grep -q "All tasks complete" "$tmp/cron-scan.out"
check "AC4 no PHP error in the cron output" not grep -qiE "fatal|warning:|notice:|deprecated:" "$tmp/cron-scan.out"

# --- restored from the deleted state: checked on a later run ---
rs_sql "UPDATE resource SET archive = 0 WHERE ref = $r_deleted"
cron_run restored
check "AC2 a restored resource is checked on a later run" eq "$(rows "$r_deleted")" "1 1"

# --- AC10: originals unchanged ---
docker exec "$rs_app" mv "/tmp/c2pa-check-missing-$r_missing" "$(original_path "$r_missing")"
for pair in "A-plain $r_a" "B-exif-personal $r_b" "C-signed $r_missing" "C-signed $r_c" "D-signed-personal $r_d"; do
    f="${pair% *}"; r="${pair#* }"
    check "AC10 resource $r ($f): stored original unchanged" eq "$(stored_sha "$r")" "$(sha "$images/$f.jpg")"
done

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
