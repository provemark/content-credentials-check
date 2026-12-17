#!/usr/bin/env bash
# SPEC-007 AC2-AC5 and AC7 against the development ResourceSpace in docker/:
# with a stand-in ExifTool that hangs, an upload and the setup page finish
# within the time limit, the privacy row says exiftool_timeout, the cron scan
# gets past a hanging file, failures stay exiftool_failed, and no stand-in
# process is left running.
#
# The stand-in (/tmp/c2pa-check-standin/exiftool in the container) passes
# every call to the real ExifTool, except:
#   - the plugin's own call (`-j -G0:1 -a -- <file>`, SPEC-014) on a file containing
#     C2PA-TEST-HANG: it sleeps; containing C2PA-TEST-FAIL: it exits 1;
#   - `-ver` while /tmp/c2pa-check-standin/hang-ver exists: it sleeps.
# Its sleep is `sleep 60.123`, so a left-over process can be counted.
# $exiftool_path and the test-only limits (2 seconds) are temporary marked
# lines in docker/config.php. The test files are fixture A with a marker
# appended after the end of the JPEG.
#
# Usage: tests/integration/exiftool-timeout.sh
# Leaves behind: the uploaded test resources and their rows. Restores
# config.php and removes the stand-in. The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
config="$root/docker/config.php"
marker='// c2pa_check integration test SPEC-007'
standin_dir=/tmp/c2pa-check-standin
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }
lt() { python3 -I -c 'import sys; sys.exit(0 if float(sys.argv[1]) < float(sys.argv[2]) else 1)' "$1" "$2"; }

# set_config "<PHP lines>" or "": replace the marked lines; prints nothing of config.php
set_config() {
    python3 -I - "$config" "$marker" "$1" <<'EOF'
import sys
path, marker, php = sys.argv[1:4]
text = open(path).read()
kept = "".join(l for l in text.splitlines(True) if marker not in l)
for line in filter(None, php.split("\n")):
    kept = kept.rstrip("\n") + f"\n{line} {marker}\n"
open(path, "w").write(kept)
EOF
    sleep 3  # opcache.revalidate_freq is 2 s in the image
}

kill_left() {
    # shellcheck disable=SC2016 # PHP code
    docker exec "$rs_app" php -r '
        foreach (glob("/proc/[0-9]*/cmdline") as $f) {
            if (@file_get_contents($f) === "sleep\x0060.123\x00") { posix_kill((int) basename(dirname($f)), 9); }
        }'
}
cleanup() {
    set_config ""
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    kill_left
    docker exec "$rs_app" rm -rf "$standin_dir"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }
left_running() {
    # shellcheck disable=SC2016 # PHP code
    docker exec "$rs_app" php -r '
        $n = 0;
        foreach (glob("/proc/[0-9]*/cmdline") as $f) { if (@file_get_contents($f) === "sleep\x0060.123\x00") { $n++; } }
        echo $n;'
}
upload_timed() {  # upload_timed <file>: prints "<ref> <seconds>"
    local ref start end code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    start="$(python3 -I -c 'import time; print(time.time())')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$1" -o /dev/null -w '%{http_code}')"
    end="$(python3 -I -c 'import time; print(time.time())')"
    [ "$code" = "204" ] || fail "upload of $(basename "$1") into $ref returned HTTP $code"
    echo "$ref $(python3 -I -c 'import sys; print(round(float(sys.argv[2]) - float(sys.argv[1]), 2))' "$start" "$end")"
}
upload() { local out; out="$(upload_timed "$1")"; echo "${out% *}"; }
privacy() { rs_sql "SELECT CONCAT(status, ' ', IFNULL(error, '-')) FROM c2pa_check_privacy WHERE resource = $1"; }
verdict() { rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $1"; }
rows() {
    echo "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_verification WHERE resource = $1")" \
        "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_privacy WHERE resource = $1")"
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

# --- the stand-in and the test files ---
docker exec "$rs_app" mkdir -p "$standin_dir"
docker exec -i "$rs_app" sh -c "cat > $standin_dir/exiftool" <<'EOF'
#!/bin/sh
# Stand-in ExifTool for tests/integration/exiftool-timeout.sh (SPEC-007).
if [ "$1" = "-ver" ] && [ -e /tmp/c2pa-check-standin/hang-ver ]; then
    exec sleep 60.123
fi
if [ "$1 $2 $3 $4" = "-j -G0:1 -a --" ]; then
    if grep -q C2PA-TEST-HANG "$5"; then exec sleep 60.123; fi
    if grep -q C2PA-TEST-FAIL "$5"; then exit 1; fi
fi
exec /usr/bin/exiftool "$@"
EOF
docker exec "$rs_app" chmod 755 "$standin_dir" "$standin_dir/exiftool"
{ cat "$images/A-plain.jpg"; printf 'C2PA-TEST-HANG'; } > "$tmp/A-hang.jpg"
{ cat "$images/A-plain.jpg"; printf 'C2PA-TEST-FAIL'; } > "$tmp/A-fail.jpg"

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
# shellcheck disable=SC2016 # PHP code
set_config "\$exiftool_path = '$standin_dir';
define('C2PA_CHECK_TEST_EXIFTOOL_TIMEOUT', 2);
define('C2PA_CHECK_TEST_VERSION_TIMEOUT', 2);"
log_start="$(log_lines)"

# --- AC1 with the stand-in: a normal file is checked as usual ---
r_a="$(upload "$images/A-plain.jpg")"
check "AC1 normal file: privacy done" eq "$(privacy "$r_a")" "done -"

# --- AC2: upload of a file that makes ExifTool hang ---
out="$(upload_timed "$tmp/A-hang.jpg")"; r_hang="${out% *}"; secs="${out#* }"
check "AC2 upload answered within 2 + 5 seconds (took $secs s)" lt "$secs" 7
check "AC2 the resource has its file" eq "$(stored_sha "$r_hang")" "$(sha "$tmp/A-hang.jpg")"
check "AC2 verification row as usual" eq "$(verdict "$r_hang")" "none"
check "AC2 privacy row: exiftool_timeout" eq "$(privacy "$r_hang")" "error exiftool_timeout"
sleep 1
check "AC2 no stand-in process left" eq "$(left_running)" "0"

# --- AC5: a failing ExifTool stays exiftool_failed ---
r_fail="$(upload "$tmp/A-fail.jpg")"
check "AC5 failing ExifTool: exiftool_failed" eq "$(privacy "$r_fail")" "error exiftool_failed"

# --- AC3: a hanging version check ---
docker exec "$rs_app" touch "$standin_dir/hang-ver"
start="$(python3 -I -c 'import time; print(time.time())')"
curl -s -b "$admin_jar" -o "$tmp/setup.html" "$rs_url/plugins/$plugin/pages/setup.php"
secs="$(python3 -I -c 'import sys, time; print(round(time.time() - float(sys.argv[1]), 2))' "$start")"
check "AC3 setup page loaded within 2 + 5 seconds (took $secs s)" lt "$secs" 7
check "AC3 ExifTool check failed" grep -q 'data-check="exiftool" data-ok="no"' "$tmp/setup.html"
reason="$(docker exec "$rs_app" php -r 'include "/var/www/html/plugins/c2pa_check/languages/en.php"; echo $lang["c2pa_check_reason_timed_out"];')"
check "AC3 reason: '$reason'" grep -qF "$reason" "$tmp/setup.html"
check "AC3 plugin not operational" grep -q 'data-operational="no"' "$tmp/setup.html"
r_nover="$(upload "$images/A-plain.jpg")"
check "AC3 upload while the version check hangs writes no plugin row" eq "$(rows "$r_nover")" "0 0"
docker exec "$rs_app" rm -f "$standin_dir/hang-ver"
sleep 1
check "AC3 no stand-in process left" eq "$(left_running)" "0"

# --- AC4: the cron scan gets past a hanging file ---
rs_set_plugin "$admin_jar" deactivate "$plugin"
s_1="$(upload "$images/A-plain.jpg")"
s_hang="$(upload "$tmp/A-hang.jpg")"
s_3="$(upload "$images/B-exif-personal.jpg")"
rs_set_plugin "$admin_jar" activate "$plugin"
docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$tmp/cron.out" 2>&1
check "AC4 the resource before it is checked" eq "$(privacy "$s_1")" "done -"
check "AC4 the hanging resource: exiftool_timeout" eq "$(privacy "$s_hang")" "error exiftool_timeout"
check "AC4 the resource after it is checked" eq "$(privacy "$s_3")" "done -"
check "AC4 cron completed" grep -q "All tasks complete" "$tmp/cron.out"
sleep 1
check "AC4 no stand-in process left" eq "$(left_running)" "0"

# --- AC7 ---
check "AC7 stored original of the hanging file unchanged" eq "$(stored_sha "$s_hang")" "$(sha "$tmp/A-hang.jpg")"
check "AC7 no path stored in the privacy rows" \
    eq "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_privacy WHERE CONCAT_WS(' ', findings, error) REGEXP '/tmp/|/var/|filestore|C2PA-TEST'")" "0"
new_log="$(new_log_lines "$log_start")"
check "AC7 no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
