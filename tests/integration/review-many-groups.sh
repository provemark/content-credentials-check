#!/usr/bin/env bash
# SPEC-033 step 2 against the development ResourceSpace in docker/: the page
# "Review together" has the resources to review in groups, for the library
# and for a collection; every group equals a count made here from the
# plugin's tables (tests/lib/report.sh), and together they are the report's
# "To review". Administrators only; nothing changes.
#
# Usage: tests/integration/review-many-groups.sh
# Leaves behind: three test resources, the test user "c2pa_test_user". The
# plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
# shellcheck source-path=SCRIPTDIR source=../lib/report.sh
. "$root/tests/lib/report.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
many_url="$rs_url/plugins/$plugin/pages/review_many.php"
report_url="$rs_url/plugins/$plugin/pages/report.php"
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
collection=""
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "       got: ${1:0:300}"; echo "       not: ${2:0:300}"; return 1; }; }
has() { grep -qF -- "$2" "$1"; }
not() { ! "$@"; }

put_table_back() {
    if [ -n "$(rs_sql "SHOW TABLES LIKE 'c2pa_test_aside_review'")" ]; then
        rs_sql "DROP TABLE IF EXISTS c2pa_check_review; RENAME TABLE c2pa_test_aside_review TO c2pa_check_review"
    fi
}
# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    put_table_back
    [ -n "$collection" ] && rs_api "function=delete_collection&param1=$collection" >/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

upload() {
    local ref code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$1" -o /dev/null -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$1") returned HTTP $code"
    echo "$ref"
}
get() { curl -s -b "$1" -o "$tmp/$2" "$3"; }
# the groups on a page, in its order, as JSON: [level, kinds, verdict, map, number]
page_groups() {
    python3 -I - "$tmp/$1" <<'PY'
import sys, re, json
text = open(sys.argv[1]).read()
rows = re.findall(r'<tr data-c2pa-group="[0-9a-f]{16}" data-kinds="([^"]*)" data-verdict="([^"]*)" data-map="([^"]*)">'
                  r'<td>(?:<span class="c2pa-check-level" data-c2pa-level="([a-z]+)">[^<]*</span>)?</td>'
                  r'.*?<td>(\d+)</td></tr>', text)
print(json.dumps([[l, k, v, m, int(n)] for k, v, m, l, n in rows]))
PY
}
# the same, from the tables, in the order of AC1 as far as the spec gives it
expected_groups() {
    expected "${1:-}" open | python3 -I -c '
import sys, json
groups = {}
for ref, verdict, places, mapped, at, level, reviewed in json.load(sys.stdin)["list"]:
    kinds = "+".join(p.split(":")[0] for p in places.split(";") if p)
    key = (level, kinds, verdict if verdict in ("invalid", "expired", "error") else "", mapped)
    groups[key] = groups.get(key, 0) + 1
print(json.dumps([list(k) + [n] for k, n in groups.items()]))'
}
# same_groups <page> <expected JSON>: the same groups, High first and within a level the largest first
same_groups() {
    python3 -I - "$(page_groups "$1")" "$2" <<'PY'
import sys, json
got, exp = json.loads(sys.argv[1]), json.loads(sys.argv[2])
assert sorted(got) == sorted(exp), ("groups", [g for g in got if g not in exp][:5], [g for g in exp if g not in got][:5])
order = [(["high", "medium", "low", ""].index(g[0]), -g[4]) for g in got]
assert order == sorted(order), "order"
assert got, "no group"
PY
}
total() { grep -oE 'data-count="many-total">[0-9]+' "$tmp/$1" | grep -oE '[0-9]+$'; }
to_review() { sed -nE 's/.*data-c2pa-review-chosen="open">To review \(([0-9]+)\).*/\1/p' "$tmp/$1"; }
tables() {
    rs_sql "CHECKSUM TABLE resource, resource_node, collection_resource, c2pa_check_verification, c2pa_check_privacy,
        c2pa_check_review, c2pa_check_link"
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
rs_test_user_login "$user_jar"
one="$(upload "$images/B-exif-personal.jpg")"
two="$(upload "$images/B-exif-personal.jpg")"
three="$(upload "$images/D-signed-personal.jpg")"
collection="$(rs_api 'function=create_collection&param1=c2pa_test_%26_together' | tr -dc '0-9')"
check "setup: a collection" test -n "$collection"
for r in "$one" "$two" "$three"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
done
log_start="$(docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log')"
before="$(tables)"

# --- AC1 ---
get "$admin_jar" library.html "$many_url?language=en"
check "AC1 the library: every group with its number" same_groups library.html "$(expected_groups)"
get "$admin_jar" report.html "$report_url?language=en"
check "AC1 together the report's To review" eq "$(total library.html)" "$(to_review report.html)"
those="r.ref IN ($one, $two, $three)"
get "$admin_jar" collection.html "$many_url?collection=$collection&language=en"
check "AC1 a collection: its groups" same_groups collection.html "$(expected_groups "$those")"
check "AC1 ... its three" eq "$(total collection.html)" 3
check "AC1 ... its name" has "$tmp/collection.html" '<bdi>c2pa_test_&amp;_together</bdi>'
check "AC1 ... its title" has "$tmp/collection.html" '<h1>Review together</h1>'
get "$admin_jar" dutch.html "$many_url?collection=$collection&language=nl"
check "AC11 in Dutch" has "$tmp/dutch.html" '<h1>Samen beoordelen</h1>'
check "AC9 looking changes nothing" eq "$(tables)" "$before"

# a mark takes a resource out of its group
rs_sql "INSERT INTO c2pa_check_review (resource, file_sha256, places, map_copied, verdict, reviewed_by, reviewed_at)
    SELECT m.resource, v.file_sha256, 'rights:file', 1, v.status, 1, NOW() FROM (SELECT $one resource) m
    JOIN c2pa_check_verification v ON v.resource = m.resource"
get "$admin_jar" again.html "$many_url?collection=$collection&language=en"
check "AC1 a mark that does not count: still to review" eq "$(total again.html)" 3
places="$(expected "r.ref = $one" all | python3 -I -c 'import sys, json; print(json.load(sys.stdin)["list"][0][2])')"
rs_sql "UPDATE c2pa_check_review SET places = '$places' WHERE resource = $one"
get "$admin_jar" marked.html "$many_url?collection=$collection&language=en"
check "AC1 a reviewed one is in no group" eq "$(total marked.html)" 2
check "AC1 ... the groups without it" same_groups marked.html "$(expected_groups "$those")"

# --- AC5 ---
for bad in 99999999 abc 0 -1 ""; do
    get "$admin_jar" bad.html "$many_url?collection=$bad&language=en"
    check "AC5 collection '$bad' is unavailable" has "$tmp/bad.html" 'This collection does not exist, or you may not open it.'
    check "AC5 ... and not the library" not has "$tmp/bad.html" 'data-c2pa-group'
done
get "$user_jar" user.html "$many_url?language=en"
check "AC5 a user sees nothing of it" not grep -q 'data-c2pa-group\|c2pa-check-many' "$tmp/user.html"
get "$tmp/none.txt" nobody.html "$many_url?language=en"
check "AC5 without a session nothing either" not grep -q 'data-c2pa-group\|c2pa-check-many' "$tmp/nobody.html"
for f in library collection dutch again marked bad user nobody; do
    check "$f page shows no error" \
        not grep -qE 'Sorry, an error has occurred|Fatal error|Warning:|Notice:' "$tmp/$f.html"
done
new="$(docker exec "$rs_app" sh -c "tail -n +$(( log_start + 1 )) /var/log/apache2/error.log")"
check "AC9 nothing in the error log" eq "$new" ""

# --- AC6: marks that cannot be read ---
rs_sql "RENAME TABLE c2pa_check_review TO c2pa_test_aside_review"
get "$admin_jar" unreadable.html "$many_url?language=en"
check "AC6 it says so" has "$tmp/unreadable.html" 'The stored results could not be read.'
check "AC6 and offers no group" not has "$tmp/unreadable.html" 'data-c2pa-group'
put_table_back

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
