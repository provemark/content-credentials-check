#!/usr/bin/env bash
# SPEC-002 AC1-AC7, AC10 and AC11 against the development ResourceSpace in
# docker/. AC8 and AC9 are unit tests (tests/unit/VerificationTest.php,
# tests/unit/UploadHookTest.php); this script checks their visible side:
# no upload fails and nothing reaches the error log.
#
# Activates the plugin, uploads files through the API (create_resource,
# upload_multipart) and reads c2pa_check_verification. For AC7 it adds two
# lines to docker/config.php ($upload_then_process, $offline_job_queue) and
# removes them on exit.
#
# Usage: tests/integration/verify-on-upload.sh
# Leaves behind: the uploaded test resources and their rows. The plugin ends
# deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
config="$root/docker/config.php"
marker='// c2pa_check integration test AC7'
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
contains() { grep -qF -- "$2" <<< "$1"; }
not() { ! "$@"; }

config_block() {
    # add | remove the AC7 lines; prints nothing of config.php
    python3 -I - "$config" "$marker" "$1" <<'EOF'
import sys
path, marker, action = sys.argv[1:4]
text = open(path).read()
kept = "".join(l for l in text.splitlines(True) if marker not in l)
if action == "add":
    kept += f"\n$upload_then_process = true; {marker}\n$offline_job_queue = true; {marker}\n"
with open(path, "r+") as f:  # same inode: the file is bind-mounted
    f.seek(0); f.write(kept); f.truncate()
EOF
    sleep 3  # opcache.revalidate_freq is 2 s in the image: let Apache see the change
}

set_plugin() {
    local token
    token="$(rs_csrf "$admin_jar" pages/team/team_plugins.php)"
    curl -s -b "$admin_jar" -o "$tmp/plugins.html" "$rs_url/pages/team/team_plugins.php" \
        --data-urlencode "$1=$plugin" --data-urlencode "CSRFToken=$token"
}

cleanup() {
    config_block remove
    set_plugin deactivate
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }

# upload <file> [ref]: upload through the API, into a new resource unless a
# ref is given; prints the ref. Records a failed upload as a failed check.
upload() {
    local file="$1" ref="${2:-}" code
    [ -n "$ref" ] || ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$file" -o "$tmp/upload.out" -w '%{http_code}')"
    if [ "$code" != "204" ]; then
        fail "upload of $(basename "$file") into $ref returned HTTP $code"
    fi
    echo "$ref"
}

col() { rs_sql "SELECT IFNULL($2, 'NULL') FROM c2pa_check_verification WHERE resource = $1"; }
rows() { rs_sql "SELECT COUNT(*) FROM c2pa_check_verification WHERE resource = $1"; }
codes() {
    col "$1" failure_codes | python3 -I -c '
import sys, json
print(",".join(f["code"] for f in json.loads(sys.stdin.read())))'
}
stored_sha() {
    # shellcheck disable=SC2016 # PHP code
    docker exec -u www-data "$rs_app" php -r '
        include "/var/www/html/include/boot.php";
        $r = (int) $argv[1];
        $e = ps_value("SELECT file_extension value FROM resource WHERE ref = ?", ["i", $r], "");
        echo hash_file("sha256", get_resource_path($r, true, "", false, $e));' "$1"
}

# --- Test files: fixtures, and three made here ---
cp "$images/C-signed.jpg" "$images/A-plain.jpg" "$images/D-signed-personal.jpg" "$tmp/"
docker exec -i "$rs_app" exiftool -q -XMP-dc:Title=changed -o - - < "$images/C-signed.jpg" > "$tmp/C-altered.jpg"
python3 -I - "$images/C-signed.jpg" "$tmp/C-damaged.jpg" <<'EOF'
import sys
b = bytearray(open(sys.argv[1], "rb").read())
i = b.find(b"c2pa.signature")
b[i + 200] ^= 0xFF
open(sys.argv[2], "wb").write(b)
EOF
printf 'plain text, no credentials\n' > "$tmp/plain.txt"

# --- Start: plugin active, normal (synchronous) upload processing ---
config_block remove
rs_login "$admin_jar" "$username" "$password"
set_plugin activate
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
log_start="$(log_lines)"

# --- AC1: signed file ---
r="$(upload "$tmp/C-signed.jpg")"
check "AC1 one row" eq "$(rows "$r")" "1"
check "AC1 status valid" eq "$(col "$r" status)" "valid"
check "AC1 has_manifest 1" eq "$(col "$r" has_manifest)" "1"
check "AC1 format jpeg" eq "$(col "$r" format)" "jpeg"
check "AC1 failure codes: signingCredential.untrusted only" eq "$(codes "$r")" "signingCredential.untrusted"
check "AC1 file_sha256 is the fixture's" eq "$(col "$r" file_sha256)" "$(sha "$tmp/C-signed.jpg")"
check "AC1 verifier_version is the locked one" eq "$(col "$r" verifier_version)" "$(rs_locked_verifier_version)"
check "AC10 stored original unchanged (C)" eq "$(stored_sha "$r")" "$(sha "$tmp/C-signed.jpg")"

# --- AC2: no manifest ---
r="$(upload "$tmp/A-plain.jpg")"
check "AC2 status none" eq "$(col "$r" status)" "none"
check "AC2 has_manifest 0" eq "$(col "$r" has_manifest)" "0"
check "AC2 failure codes empty" eq "$(col "$r" failure_codes)" "[]"
check "AC10 stored original unchanged (A)" eq "$(stored_sha "$r")" "$(sha "$tmp/A-plain.jpg")"

# --- AC3: altered file ---
r="$(upload "$tmp/C-altered.jpg")"
check "AC3 status invalid" eq "$(col "$r" status)" "invalid"
check "AC3 failure codes contain assertion.dataHash.mismatch" contains "$(codes "$r")" "assertion.dataHash.mismatch"
check "AC10 stored original unchanged (altered)" eq "$(stored_sha "$r")" "$(sha "$tmp/C-altered.jpg")"

# --- AC4: damaged manifest ---
r="$(upload "$tmp/C-damaged.jpg")"
check "AC4 status invalid" eq "$(col "$r" status)" "invalid"
check "AC4 failure codes contain claimSignature.mismatch" contains "$(codes "$r")" "claimSignature.mismatch"
check "AC4 upload succeeded: previews made" eq "$(rs_sql "SELECT has_image FROM resource WHERE ref = $r")" "1"
check "AC10 stored original unchanged (damaged)" eq "$(stored_sha "$r")" "$(sha "$tmp/C-damaged.jpg")"

# --- AC5: unsupported format ---
r="$(upload "$tmp/plain.txt")"
check "AC5 status unsupported" eq "$(col "$r" status)" "unsupported"
check "AC5 has_manifest 0" eq "$(col "$r" has_manifest)" "0"
check "AC10 stored original unchanged (text)" eq "$(stored_sha "$r")" "$(sha "$tmp/plain.txt")"

# --- AC6: file replaced ---
r="$(upload "$tmp/C-signed.jpg")"
check "AC6 before: status valid" eq "$(col "$r" status)" "valid"
upload "$tmp/A-plain.jpg" "$r" >/dev/null
check "AC6 still one row" eq "$(rows "$r")" "1"
check "AC6 status none after replacement" eq "$(col "$r" status)" "none"
check "AC6 file_sha256 is A's" eq "$(col "$r" file_sha256)" "$(sha "$tmp/A-plain.jpg")"
check "AC10 stored original unchanged (replacement)" eq "$(stored_sha "$r")" "$(sha "$tmp/A-plain.jpg")"

# --- AC11: no personal data stored ---
r="$(upload "$tmp/D-signed-personal.jpg")"
check "AC11 status valid" eq "$(col "$r" status)" "valid"
# every column except the two that SPEC-016 stores the signer in
columns="$(rs_sql "SELECT GROUP_CONCAT(column_name) FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'c2pa_check_verification' AND column_name NOT IN ('signer_organization', 'signer_name')")"
row="$(rs_sql "SELECT $columns FROM c2pa_check_verification WHERE resource = $r")"
check "AC11 the row was read" contains "$row" "valid"
signer_cn="$(openssl x509 -in "$root/tests/fixtures/certs/test-signer-chain.pem" -noout -subject -nameopt multiline \
    | sed -n 's/^ *commonName *= *//p')"
for value in TEST-BODY-0001 TEST-LENS-0001 "Test Person" "52,24.0N" "52.4" "3,36.0E" "3.6" "$signer_cn"; do
    check "AC11 row does not contain '$value'" not contains "$row" "$value"
done

# --- AC7: deferred processing, hook fires twice ---
config_block add
r="$(upload "$tmp/C-signed.jpg")"
check "AC7 one row after the upload" eq "$(rows "$r")" "1"
first="$(col "$r" verified_at)"
jobs="$(rs_sql "SELECT COUNT(*) FROM job_queue WHERE type = 'upload_processing' AND JSON_VALUE(job_data, '\$.resource') = '$r' AND status = 1")"
check "AC7 an upload_processing job is queued" eq "$jobs" "1"
sleep 1
docker exec -u www-data "$rs_app" php /var/www/html/pages/tools/offline_jobs.php > "$tmp/jobs.out" 2>&1
check "AC7 the job ran" eq "$(rs_sql "SELECT COUNT(*) FROM job_queue WHERE type = 'upload_processing' AND JSON_VALUE(job_data, '\$.resource') = '$r' AND status = 1")" "0"
check "AC7 still one row after the job" eq "$(rows "$r")" "1"
check "AC7 verified again by the job" not eq "$(col "$r" verified_at)" "$first"
check "AC7 status valid" eq "$(col "$r" status)" "valid"
check "AC7 file_sha256 is C's" eq "$(col "$r" file_sha256)" "$(sha "$tmp/C-signed.jpg")"
check "AC10 stored original unchanged (deferred)" eq "$(stored_sha "$r")" "$(sha "$tmp/C-signed.jpg")"
config_block remove

# --- AC8 (visible side): nothing in the error log ---
new_log="$(new_log_lines "$log_start")"
check "AC8 no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
