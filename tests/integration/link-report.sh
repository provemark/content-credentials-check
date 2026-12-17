#!/usr/bin/env bash
# SPEC-031 AC6 against the development ResourceSpace in docker/: the report
# of a collection says, per kind, how many of its resources share a serial
# number or a signer certificate with another resource in it, and the
# largest group; one that shares only with a resource outside it is not
# counted; the CSV has a column with the kinds of each resource; no
# fingerprint is in the page or the CSV; the library's report counts the
# same way over the library, compared with a count made here from the rows.
# The setup page says nothing of comparing while the key is usable (AC7 is a
# unit test: changing $scramble_key here would change ResourceSpace's own
# sessions).
#
# Usage: tests/integration/link-report.sh
# Needs on the host: ImageMagick 7, ExifTool, c2patool, openssl.
# Leaves behind: the uploaded test resources and their rows. The test's
# collection is removed. The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
report_url="$rs_url/plugins/$plugin/pages/report.php"
collection=""
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "     got: '$1'"; return 1; }; }
has() { grep -qF -- "$2" "$1" || { echo "     not in $(basename "$1"): '$2'"; return 1; }; }
hasnt() { ! grep -qF -- "$2" "$1" || { echo "     in $(basename "$1"): '$2'"; return 1; }; }
hasnt_re() { ! grep -qE -- "$2" "$1" || { echo "     in $(basename "$1"): $(grep -oE -- "$2" "$1" | head -1)"; return 1; }; }

cleanup() {
    if [ -n "$collection" ]; then
        rs_sql "DELETE FROM collection_resource WHERE collection = $collection; DELETE FROM collection WHERE ref = $collection"
    fi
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
# the key's id as the plugin derives it in ResourceSpace; never the key
key_id() {
    # shellcheck disable=SC2016 # PHP code
    docker exec -u www-data "$rs_app" php -r '
        include "/var/www/html/include/boot.php";
        require_once "/var/www/html/plugins/c2pa_check/include/linkability.php";
        $key = c2pa_check_link_key($GLOBALS["scramble_key"] ?? null);
        echo $key === null ? "none" : $key["id"];'
}
count() { grep -oE "data-count=\"$2\">[0-9]+<" "$1" | grep -oE '[0-9]+' | head -1; }
# the CSV's last cell of a resource's line
shares_of() { grep -E "^$2," "$1" | tr -d '\r' | awk -F, '{ print $NF }'; }

# --- the files of this run ---
run_id="$(openssl rand -hex 4 | tr 'a-f' 'A-F')"
organisation="C2PA_ResourceSpace TEST $run_id"
# shellcheck source-path=SCRIPTDIR source=../lib/link-files.sh
. "$root/tests/lib/link-files.sh"
make_signer
make c1 "ZQ-TEST-$run_id-A" no
make c2 "ZQ-TEST-$run_id-A" yes   # and the certificate of c5
make c3 "ZQ-TEST-$run_id-A" no
make c4 "ZQ-TEST-$run_id-B" no    # shares only with o, outside the collection
make c5 "ZQ-TEST-$run_id-C" yes
make o "ZQ-TEST-$run_id-B" no

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
log_start="$(log_lines)"
id="$(key_id)"

c1="$(upload "$tmp/c1.jpg")"; c2="$(upload "$tmp/c2.jpg")"; c3="$(upload "$tmp/c3.jpg")"
c4="$(upload "$tmp/c4.jpg")"; c5="$(upload "$tmp/c5.jpg")"; o="$(upload "$tmp/o.jpg")"
check "setup: c2 has a body number and a certificate" eq \
    "$(rs_sql "SELECT GROUP_CONCAT(kind ORDER BY kind) FROM c2pa_check_link WHERE resource = $c2")" \
    "serial_body,signer_certificate"
rs_sql "INSERT INTO collection (name, user, created) SELECT 'C2PA link report test', ref, NOW() FROM user WHERE username = '$username'"
collection="$(rs_sql "SELECT MAX(ref) FROM collection WHERE name = 'C2PA link report test'")"
for r in "$c1" "$c2" "$c3" "$c4" "$c5"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
done

# --- AC6: the report of the collection ---
curl -s -b "$admin_jar" -o "$tmp/collection.html" "$report_url?collection=$collection&language=en"
curl -s -b "$admin_jar" -o "$tmp/collection-nl.html" "$report_url?collection=$collection&language=nl"
curl -s -b "$admin_jar" -o "$tmp/collection.csv" "$report_url?collection=$collection&format=csv&review=all"
check "AC6 the collection's report opened" has "$tmp/collection.html" "data-c2pa-collection=\"$collection\""
check "AC6 the section" has "$tmp/collection.html" 'data-c2pa-same-report="ok"'
check "AC6 in this collection" has "$tmp/collection.html" \
    'Resources that share a serial number or a signer certificate with another resource in this collection.'
check "AC6 serial numbers: 3 resources, c4 not counted" eq "$(count "$tmp/collection.html" same-serial)" "3"
check "AC6 serial numbers: largest group 3" eq "$(count "$tmp/collection.html" same-serial-largest)" "3"
check "AC6 certificates: 2 resources" eq "$(count "$tmp/collection.html" same-certificate)" "2"
check "AC6 certificates: largest group 2" eq "$(count "$tmp/collection.html" same-certificate-largest)" "2"
check "AC9 in Dutch" has "$tmp/collection-nl.html" \
    'Bestanden die een serienummer of het certificaat van een ondertekenaar delen met een ander bestand in deze collectie.'
check "AC6 the CSV's header" eq "$(head -1 "$tmp/collection.csv" | tr -d '\r')" \
    "resource,verdict,personal_data,map_position_copied,checked_at,level,reviewed_at,shares"
check "AC6 CSV c1" eq "$(shares_of "$tmp/collection.csv" "$c1")" "serial_body"
check "AC6 CSV c2" eq "$(shares_of "$tmp/collection.csv" "$c2")" "serial_body signer_certificate"
check "AC6 CSV c4, sharing only outside" eq "$(shares_of "$tmp/collection.csv" "$c4")" ""
check "AC6 CSV c4 is listed" eq "$(grep -cE "^$c4," "$tmp/collection.csv")" "1"
check "AC6 CSV c5" eq "$(shares_of "$tmp/collection.csv" "$c5")" "signer_certificate"
check "AC6 CSV: only the collection" eq "$(grep -cE "^$o," "$tmp/collection.csv")" "0"

# --- AC6: the report of the library, against a count made from the rows ---
start=$(date +%s)
curl -s -b "$admin_jar" -o "$tmp/library.html" "$report_url?language=en"
echo "# the library's report: $(( $(date +%s) - start )) s"
curl -s -b "$admin_jar" -o "$tmp/library.csv" "$report_url?format=csv&review=all"
rs_sql "SELECT l.resource, l.kind, l.hash FROM c2pa_check_link l JOIN resource r ON r.ref = l.resource
    WHERE r.ref > 0 AND r.archive <> 3 AND l.key_id = '$id'" > "$tmp/rows.tsv"
python3 -I - "$tmp/rows.tsv" > "$tmp/oracle.txt" <<'EOF'
import sys
from collections import defaultdict
groups = defaultdict(set)
for line in open(sys.argv[1]):
    resource, kind, value = line.split()
    groups[(kind, value)].add(resource)
for what, kinds in (('serial', ('serial_body', 'serial_lens')), ('certificate', ('signer_certificate',))):
    shared = [g for (kind, _), g in groups.items() if kind in kinds and len(g) > 1]
    print(what, len(set().union(*shared)) if shared else 0, max(map(len, shared), default=0))
EOF
check "AC6 the library: in the library" has "$tmp/library.html" 'with another resource in the library.'
check "AC6 the library: as counted from the rows" eq \
    "$(printf 'serial %s %s\ncertificate %s %s' "$(count "$tmp/library.html" same-serial)" \
        "$(count "$tmp/library.html" same-serial-largest)" "$(count "$tmp/library.html" same-certificate)" \
        "$(count "$tmp/library.html" same-certificate-largest)")" "$(cat "$tmp/oracle.txt")"
check "AC6 the library's CSV: c4 shares with o" eq "$(shares_of "$tmp/library.csv" "$c4")" "serial_body"
check "AC6 the library's CSV: o" eq "$(shares_of "$tmp/library.csv" "$o")" "serial_body"

# --- AC6: no fingerprint ---
for f in collection.html collection.csv library.html library.csv; do
    for r in "$c2" "$c4"; do
        for h in $(rs_sql "SELECT hash FROM c2pa_check_link WHERE resource = $r"); do
            check "AC6 no fingerprint of $r in $f" hasnt "$tmp/$f" "$h"
        done
    done
    check "AC6 no serial number in $f" hasnt "$tmp/$f" "ZQ-TEST-$run_id"
    check "AC6 no key's id in $f" hasnt "$tmp/$f" "$id"
done
for f in collection.html collection-nl.html library.html; do
    check "$f shows no error" hasnt_re "$tmp/$f" "Sorry, an error has occurred|Fatal error|Warning:|Notice:"
done

# --- AC7: with a usable key the setup page says nothing of it ---
curl -s -b "$admin_jar" -o "$tmp/setup.html" "$rs_url/plugins/$plugin/pages/setup.php?language=en"
check "AC7 the setup page opened" has "$tmp/setup.html" 'data-operational='
check "AC7 nothing about comparing being off" hasnt "$tmp/setup.html" 'data-c2pa-same-off'

new_log="$(new_log_lines "$log_start")"
check "no PHP message in the error log" eq "$(grep -cE 'PHP|c2pa' <<< "$new_log")" "0"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
