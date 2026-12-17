#!/usr/bin/env bash
# SPEC-009 AC1-AC3, AC6 and AC7 against the development ResourceSpace in docker/:
# a row from another verifier version is checked again by ResourceSpace's
# cron job (batch/cron.php) and then left alone; an error row records the
# installed version, so a missing original is retried once per version.
#
# A first cron run checks whatever the database still holds from earlier
# runs, so that the runs measured here start from a settled library.
#
# Usage: tests/integration/recheck.sh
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
moved=""
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }

original_path() {
    # shellcheck disable=SC2016 # PHP code
    docker exec -u www-data "$rs_app" php -r '
        include "/var/www/html/include/boot.php";
        $r = (int) $argv[1];
        $e = ps_value("SELECT file_extension value FROM resource WHERE ref = ?", ["i", $r], "");
        echo get_resource_path($r, true, "", false, $e);' "$1"
}

cleanup() {
    if [ -n "$moved" ]; then
        docker exec "$rs_app" mv "/tmp/c2pa-check-recheck-$moved" "$(original_path "$moved")"
    fi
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
# the rows without resource number and times, to compare a re-check with an upload
content() {
    rs_sql "SELECT status, has_manifest, format, failure_codes, error, file_sha256, file_size, verifier_version
            FROM c2pa_check_verification WHERE resource = $1;
            SELECT status, findings, manifest_scanned, error, exiftool_version FROM c2pa_check_privacy WHERE resource = $1"
}
times() {
    rs_sql "SELECT CONCAT(v.verified_at, ' ', p.scanned_at) FROM c2pa_check_verification v
            JOIN c2pa_check_privacy p USING (resource) WHERE resource = $1"
}
cron_run() {
    docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron-$1.out" 2>&1
}

version="$(rs_locked_verifier_version)"
rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"

# --- settle what earlier runs left behind ---
cron_run settle
check "settled: no row from another version left" eq \
    "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_verification v JOIN resource r ON r.ref = v.resource
               WHERE TRIM(IFNULL(r.file_extension, '')) <> '' AND r.archive <> 3
               AND (v.verifier_version IS NULL OR v.verifier_version <> '$version')")" "0"
log_start="$(log_lines)"

# --- AC1: a TIFF row as v0.12.1 stored it ---
ref_e="$(upload "$images/E-signed.tif")"
r_old="$(upload "$images/E-signed.tif")"
rs_sql "UPDATE c2pa_check_verification
        SET status = 'unsupported', has_manifest = 0, format = 'unknown',
            failure_codes = '[{\"code\":\"general.error\",\"url\":\"\"}]', verifier_version = '0.12.1',
            verified_at = '2026-01-01 00:00:00'
        WHERE resource = $r_old;
        UPDATE c2pa_check_privacy SET scanned_at = '2026-01-01 00:00:00' WHERE resource = $r_old"
check "AC1 before: the row reads unsupported, 0.12.1" eq \
    "$(rs_sql "SELECT CONCAT(status, ' ', verifier_version) FROM c2pa_check_verification WHERE resource = $r_old")" "unsupported 0.12.1"

# --- AC3: a missing original whose error row has no version (before SPEC-009) ---
r_missing="$(upload "$images/C-signed.jpg")"
docker exec "$rs_app" mv "$(original_path "$r_missing")" "/tmp/c2pa-check-recheck-$r_missing"
moved="$r_missing"
rs_sql "UPDATE c2pa_check_verification
        SET status = 'error', has_manifest = 0, format = NULL, failure_codes = NULL, error = 'file_missing',
            file_sha256 = NULL, file_size = NULL, verifier_version = NULL
        WHERE resource = $r_missing"

# --- AC6: the setup page names the two outdated resources ---
outdated_on_page() {
    curl -s -b "$admin_jar" "$rs_url/plugins/c2pa_check/pages/setup.php" \
        | grep -oE 'data-c2pa-outdated="[^"]*"' || true
}
check "AC6 setup page: 2 resources checked with another version" eq "$(outdated_on_page)" 'data-c2pa-outdated="2"'

# --- AC2: a resource with current rows ---
r_current="$(upload "$images/D-signed-personal.jpg")"
current_times="$(times "$r_current")"
sleep 1

cron_run recheck
check "AC1 the TIFF row is checked again like an upload" eq "$(content "$r_old")" "$(content "$ref_e")"
check "AC1 it reads valid, tiff, the installed version" eq \
    "$(rs_sql "SELECT CONCAT(status, ' ', format, ' ', verifier_version) FROM c2pa_check_verification WHERE resource = $r_old")" "valid tiff $version"
check "AC1 its privacy row was written again" not eq \
    "$(rs_sql "SELECT scanned_at FROM c2pa_check_privacy WHERE resource = $r_old")" "2026-01-01 00:00:00"
check "AC2 a resource with current rows is untouched" eq "$(times "$r_current")" "$current_times"
check "AC3 the missing original's error row records the installed version" eq \
    "$(rs_sql "SELECT CONCAT(status, ' ', error, ' ', verifier_version) FROM c2pa_check_verification WHERE resource = $r_missing")" \
    "error file_missing $version"
check "AC4 cron completed" grep -q "All tasks complete" "$tmp/cron-recheck.out"
check "no PHP error in the cron output" not grep -qiE "fatal|warning:|notice:|deprecated:" "$tmp/cron-recheck.out"

check "AC6 setup page after the run: no line" eq "$(outdated_on_page)" ""

# --- AC2/AC3: the next run leaves them alone ---
old_times="$(times "$r_old")"
missing_times="$(times "$r_missing")"
sleep 1
cron_run again
check "AC2 a re-checked resource is not selected again" eq "$(times "$r_old")" "$old_times"
check "AC3 the missing original is not retried in the next run" eq "$(times "$r_missing")" "$missing_times"

# --- AC7: originals unchanged, nothing in the log ---
docker exec "$rs_app" mv "/tmp/c2pa-check-recheck-$r_missing" "$(original_path "$r_missing")"
moved=""
check "AC7 the re-checked original is unchanged" eq \
    "$(docker exec "$rs_app" sha256sum "$(original_path "$r_old")" | cut -d' ' -f1)" "$(sha "$images/E-signed.tif")"
new_log="$(new_log_lines "$log_start")"
php_log="$(grep -E 'PHP|c2pa' <<< "$new_log" || true)"
check "AC7 no new PHP error-log entries" eq "$php_log" ""
[ -n "$php_log" ] && echo "$php_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
