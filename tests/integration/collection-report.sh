#!/usr/bin/env bash
# SPEC-020 against the development ResourceSpace in docker/: the
# report of one collection holds exactly its resources, compared with the
# database; a collection that does not exist or may not be opened gives a
# sentence and nothing else; the report of the library stays the same; the
# menu with a collection's actions has an item that opens the report.
#
# Usage: tests/integration/collection-report.sh
# Leaves behind: the uploaded test resources and their rows. The test's
# collections and user group are removed. The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
# shellcheck source-path=SCRIPTDIR source=../lib/report.sh
. "$root/tests/lib/report.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
report_url="$rs_url/plugins/$plugin/pages/report.php"
group_name='C2PA test administrators (fictitious)'
collection=""
empty=""
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }

remove_group() {
    rs_sql "UPDATE user SET usergroup = 2 WHERE username = 'c2pa_test_user';
            DELETE FROM usergroup WHERE name = '$group_name'"
}
cleanup() {
    local c
    for c in $collection $empty; do
        rs_sql "DELETE FROM collection_resource WHERE collection = $c AND resource < 0"
        rs_sql "DELETE FROM external_access_keys WHERE collection = $c"
        rs_api "function=delete_collection&param1=$c" >/dev/null
    done
    remove_group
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
get() { curl -s -b "$1" -o "$2" -w '%{http_code}' "$3"; }
new_collection() { rs_api "function=create_collection&param1=$1" | tr -dc '0-9'; }
tables_sum() {
    rs_sql "CHECKSUM TABLE resource, collection, collection_resource, c2pa_check_verification, c2pa_check_privacy" \
        | cut -f2 | tr '\n' ' '
}
# json <json> <python expression on d>
json() { python3 -I -c 'import sys, json; d = json.loads(sys.argv[1]); print(eval(sys.argv[2]))' "$1" "$2"; }

# same <page json> <csv file> <expected json> [level]
same() {
    python3 -I - "$1" "$2" "$3" "${4:-}" <<'EOF'
import sys, csv, json
got, exp, level = json.loads(sys.argv[1]), json.loads(sys.argv[3]), sys.argv[4]
want = {k: exp[k] for k in ("in_scope", "checked", "not_checked", "without_file", "map")}
for v, n in exp["verdict"].items(): want["verdict-" + v] = n
for v, n in exp["level"].items(): want["level-" + v] = n
for c, d in exp["cat"].items():
    want[c + "-file"] = d["file"]; want[c + "-credentials"] = d["credentials"]
rows = [r for r in exp["list"] if level in ("", r[5])]
assert got["counts"] == want, {k: (want.get(k), got["counts"].get(k)) for k in want if got["counts"].get(k) != want[k]}
assert got["total"] == len(rows), (got["total"], len(rows))
assert got["rows"] == [r[:4] for r in rows[:1000]], "rows"
if sys.argv[2]:
    # without SPEC-031's column, last: tests/integration/link-report.sh tests it
    assert [r[:7] for r in csv.reader(open(sys.argv[2], newline=""))][1:] == rows, "CSV"
EOF
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
log_start="$(log_lines)"

# --- the collection: A, B, D, an invalid file, one low, one deleted, one not yet checked ---
docker exec -i "$rs_app" exiftool -q -XMP-dc:Title=changed -o - - < "$images/C-signed.jpg" > "$tmp/C-altered.jpg"
r_a="$(upload "$images/A-plain.jpg")"
r_b="$(upload "$images/B-exif-personal.jpg")"
r_d="$(upload "$images/D-signed-personal.jpg")"
r_inv="$(upload "$tmp/C-altered.jpg")"
r_low="$(upload "$images/C-signed.jpg")"
r_del="$(upload "$images/B-exif-personal.jpg")"
r_out="$(upload "$images/B-exif-personal.jpg")"
rs_set_plugin "$admin_jar" deactivate "$plugin"
r_new="$(upload "$images/B-exif-personal.jpg")"
rs_set_plugin "$admin_jar" activate "$plugin"
deleted="$(docker exec -u www-data "$rs_app" php -r \
    'include "/var/www/html/include/boot.php"; echo (int) $resource_deletion_state;')"
rs_sql "UPDATE c2pa_check_privacy SET findings = '[{\"category\":\"rights\",\"where\":\"file\",\"item\":\"x\"}]'
            WHERE resource = $r_low;
        UPDATE resource SET archive = $deleted WHERE ref = $r_del"
collection="$(new_collection c2pa_test_collection)"
empty="$(new_collection c2pa_test_empty)"
check "setup: two collections" test -n "$collection" -a -n "$empty" -a "$collection" != "$empty"
for r in "$r_a" "$r_b" "$r_d" "$r_inv" "$r_low" "$r_del" "$r_new"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
done
# twice, and a ref that is not a resource of the library
rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r_b), ($collection, -1)"
rs_sql "UPDATE collection SET name = '<b>Test</b> & set' WHERE ref = $collection"
in_collection="r.ref IN ($r_a, $r_b, $r_d, $r_inv, $r_low, $r_del, $r_new)"
sum_before="$(tables_sum)"
get "$admin_jar" "$tmp/library-1.html" "$report_url" >/dev/null
get "$admin_jar" "$tmp/library-1.csv" "$report_url?format=csv" >/dev/null

# --- AC1 ---
exp="$(expected "$in_collection")"
check "AC1 the test's own count: 6 resources, 1 not yet checked, 4 listed" \
    eq "$(json "$exp" '(d["in_scope"], d["not_checked"], len(d["list"]))')" "(6, 1, 4)"
c_url="$report_url?collection=$collection"
check "AC1 the page returns 200" eq "$(get "$admin_jar" "$tmp/c.html" "$c_url")" "200"
curl -s -b "$admin_jar" -D "$tmp/c.headers" -o "$tmp/c.csv" "$c_url&format=csv"
check "AC1 summary, list, total and CSV of the collection" same "$(parse_page "$tmp/c.html")" "$tmp/c.csv" "$exp"
for level in high medium low; do
    get "$admin_jar" "$tmp/l.html" "$c_url&level=$level" >/dev/null
    get "$admin_jar" "$tmp/l.csv" "$c_url&format=csv&level=$level" >/dev/null
    check "AC1 level=$level within the collection" same "$(parse_page "$tmp/l.html")" "$tmp/l.csv" "$exp" "$level"
done
check "AC1 a resource outside the collection is not on the page" not grep -q "data-resource=\"$r_out\"" "$tmp/c.html"

# --- AC3 ---
check "AC3 the CSV's file name" grep -qi "filename=\"c2pa-check-report-collection-$collection.csv\"" "$tmp/c.headers"
check "AC3 a link to a level keeps the collection" \
    grep -q "report.php?collection=$collection&amp;level=high\"" "$tmp/c.html"
check "AC3 the link to the CSV keeps the collection" \
    grep -q "report.php?format=csv&amp;collection=$collection\"" "$tmp/c.html"
check "AC3 a link to the report of the library" \
    grep -qE 'href="[^"]*pages/report.php">Report of the whole library<' "$tmp/c.html"

# --- AC5, AC10 ---
check "AC5 one not yet checked" grep -q 'data-c2pa-collection-not-checked="1"' "$tmp/c.html"
check "AC10 the name is text" grep -qF '<bdi>&lt;b&gt;Test&lt;/b&gt; &amp; set</bdi>' "$tmp/c.html"
own="$(rs_sql "SELECT c.ref FROM collection c JOIN user u ON u.ref = c.user WHERE u.username = 'admin' AND c.name = 'Default Collection' LIMIT 1")"
get "$admin_jar" "$tmp/own.html" "$report_url?collection=$own&language=nl" >/dev/null
check "AC10 a name that ResourceSpace gives, in Dutch" grep -qF "<bdi>Standard collectie</bdi> ($own)" "$tmp/own.html"
check "AC10 the name is not in the CSV" not grep -q 'Test' "$tmp/c.csv"

# --- AC6 ---
get "$admin_jar" "$tmp/empty.html" "$report_url?collection=$empty" >/dev/null
check "AC6 an empty collection says so" grep -q 'This collection holds no resources itself.' "$tmp/empty.html"
check "AC6 ... and not that nothing needs attention" not grep -q 'No resource needs attention' "$tmp/empty.html"

# --- AC4 ---
sentence='This collection does not exist, or you may not open it.'
refused() {  # refused <jar> <query>
    get "$1" "$tmp/refused.html" "$report_url?$2" >/dev/null
    get "$1" "$tmp/refused.csv" "$report_url?$2&format=csv" >/dev/null
    local f
    for f in "$tmp/refused.html" "$tmp/refused.csv"; do
        grep -qF "$sentence" "$f" || return 1
        ! grep -qE 'data-count=|data-resource=|resource,verdict' "$f" || return 1
    done
}
for value in collection= collection=0 collection=-1 collection=abc "collection=${collection}x" collection=999999999 \
        'collection[]=1' "collection=$collection%20OR%201"; do
    check "AC4 $value: the sentence and no report" refused "$admin_jar" "$value"
done
# An administrator who may not open this collection: permission a, not h or R
remove_group
rs_sql "INSERT INTO usergroup (name, permissions) VALUES ('$group_name', 's,a,f*')"
rs_test_user_login "$user_jar"
rs_sql "UPDATE user SET usergroup = (SELECT ref FROM usergroup WHERE name = '$group_name') WHERE username = 'c2pa_test_user'"
check "AC4 the other administrator gets the report of the library" \
    bash -c 'curl -s -b "$1" "$2" | grep -q data-count=' _ "$user_jar" "$report_url"
check "AC4 another's collection: the sentence and no report" refused "$user_jar" "collection=$collection"
check "AC4 another's collection: not its name" not grep -q 'Test&lt;' "$tmp/refused.html"

# --- AC7: the menu ---
item="<option value=\"c2pa_check_report\" data-url=\"/plugins/c2pa_check/pages/report.php?collection=$collection\">Content Credentials report<"
menus=("pages/search.php?search=!collection$collection" "pages/collections.php?collection=$collection"
    "pages/ajax/load_actions.php?actiontype=collection&ref=$collection&page=collection_manage")
options() { tr '\n' ' ' < "$1" | grep -oE '<option value="[^"]*"' | sort; }
for page in "${menus[@]}"; do
    get "$admin_jar" "$tmp/menu.html" "$rs_url/$page" >/dev/null
    check "AC7 ${page%%\?*}: an administrator finds the item" grep -qF "$item" "$tmp/menu.html"
    check "AC7 ${page%%\?*}: ... once" eq "$(grep -cF "$item" "$tmp/menu.html")" "1"
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    get "$admin_jar" "$tmp/menu-off.html" "$rs_url/$page" >/dev/null
    rs_set_plugin "$admin_jar" activate "$plugin"
    check "AC7 ${page%%\?*}: ResourceSpace has its own items" test -n "$(options "$tmp/menu-off.html")"
    check "AC7 ${page%%\?*}: they stay as they are" eq \
        "$(options "$tmp/menu.html" | grep -v c2pa_check_report)" "$(options "$tmp/menu-off.html")"
done
get "$admin_jar" "$tmp/menu-all.html" "$rs_url/pages/search.php?search=" >/dev/null
check "AC7 not in the actions of a search" not grep -q 'value="c2pa_check_report"' "$tmp/menu-all.html"
# a public collection, which the other user may open
rs_sql "UPDATE collection SET type = 4 WHERE ref = $collection"
remove_group
for page in "${menus[@]}"; do
    get "$user_jar" "$tmp/menu.html" "$rs_url/$page" >/dev/null
    check "AC7 ${page%%\?*}: a user sees a menu" test -n "$(options "$tmp/menu.html")"
    check "AC7 ${page%%\?*}: a user does not find it" not grep -q 'c2pa_check_report' "$tmp/menu.html"
done
# shellcheck disable=SC2016 # PHP code
key="$(docker exec -u www-data "$rs_app" php -r '
    include "/var/www/html/include/boot.php";
    $userref = 1; $usergroup = 3; $userpermissions = ["a", "g", "s", "v", "x"];
    echo generate_collection_access_key((int) $argv[1], 0, "share@example.test", 0);' "$collection")"
check "AC7 setup: a share key" test -n "$key"
curl -s -o "$tmp/shared.html" "$rs_url/pages/search.php?search=!collection$collection&k=$key"
check "AC7 the share link shows the collection" grep -q "ref=$r_b" "$tmp/shared.html"
check "AC7 the share link does not show the item" not grep -q 'c2pa_check_report' "$tmp/shared.html"
get "$admin_jar" "$tmp/ajax.html" "$c_url&ajax=true" >/dev/null
check "AC7 the report opens the way the menu opens it" grep -q "data-c2pa-collection=\"$collection\"" "$tmp/ajax.html"
rs_sql "UPDATE collection SET type = 0 WHERE ref = $collection"

# --- AC8 ---
get "$user_jar" "$tmp/user.html" "$c_url" >/dev/null
check "AC8 user: no report" not grep -qE 'data-count=|data-resource=|c2pa-collection' "$tmp/user.html"
get "$user_jar" "$tmp/user.csv" "$c_url&format=csv" >/dev/null
check "AC8 user: no CSV" not grep -q 'resource,verdict' "$tmp/user.csv"
curl -s -o "$tmp/anon.html" "$c_url"
check "AC8 no session: no report" not grep -qE 'data-count=|data-resource=|c2pa-collection' "$tmp/anon.html"

# --- AC2 ---
get "$admin_jar" "$tmp/library-2.html" "$report_url" >/dev/null
get "$admin_jar" "$tmp/library-2.csv" "$report_url?format=csv" >/dev/null
check "AC2 the report of the library is the same" \
    eq "$(parse_page "$tmp/library-1.html")" "$(parse_page "$tmp/library-2.html")"
check "AC2 its CSV too" cmp -s "$tmp/library-1.csv" "$tmp/library-2.csv"
check "AC2 it equals the database" same "$(parse_page "$tmp/library-2.html")" "$tmp/library-2.csv" "$(expected)"
check "AC2 it shows no collection" not grep -q 'data-c2pa-collection' "$tmp/library-2.html"
# a cookie is not a choice: ResourceSpace's getval() would read it
cp "$admin_jar" "$tmp/cookie.txt"
printf 'localhost\tFALSE\t/\tFALSE\t0\tcollection\t%s\n' "$collection" >> "$tmp/cookie.txt"
get "$tmp/cookie.txt" "$tmp/cookie.html" "$report_url" >/dev/null
check "AC2 a cookie named collection changes nothing" \
    eq "$(parse_page "$tmp/cookie.html")" "$(parse_page "$tmp/library-2.html")"
check "AC8 nothing was written" eq "$(tables_sum)" "$sum_before"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
