#!/usr/bin/env bash
# SPEC-024 against the development ResourceSpace in docker/: the plugin's
# searches find what the report says, limited by ResourceSpace's own rules;
# a search that is not answered finds nothing.
#
# What a search should find is worked out from the database by tests/lib/
# report.sh, and from what an ordinary search of ResourceSpace finds.
#
# Usage: tests/integration/search.sh
# Leaves behind: the uploaded test resources, the test user "c2pa_test_user".
# The plugin ends deactivated.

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
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
table_there() { [ -n "$(rs_sql "SHOW TABLES LIKE '$1'")" ]; }

if table_there c2pa_test_aside; then
    echo "FAIL - c2pa_test_aside exists, of a run that was cut off; nothing done"; exit 1
fi
put_table_back() {
    table_there c2pa_test_aside || return 0
    rs_sql "DROP TABLE IF EXISTS c2pa_check_privacy; RENAME TABLE c2pa_test_aside TO c2pa_check_privacy"
}
# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    put_table_back
    docker exec "$rs_app" rm -f /tmp/c2pa-test-search.php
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
tables_sum() {
    rs_sql "CHECKSUM TABLE resource, resource_node, c2pa_check_verification, c2pa_check_privacy, c2pa_check_review" \
        | cut -f2 | tr '\n' ' '
}

# search <user> <scenario> <search>...: what do_search() finds, as JSON
cat > "$tmp/search.php" <<'PHP'
<?php
[, $name, $scenario] = $argv;
include '/var/www/html/include/boot.php';
include_once '/var/www/html/include/do_search.php';
$GLOBALS['use_error_exception'] = true;
setup_user(get_user(ps_value('SELECT ref value FROM user WHERE username = ?', ['s', $name], 0)));
// the first query with a user makes ResourceSpace look for its debug setting, which ends
// the exception mode (ps_query()); on a page that has been done long before a search
ps_query('SELECT 1 x');
$archive = '0';
$restypes = '';
$editable = false;
$GLOBALS['archive_standard'] = false;
switch ($scenario) {
    case 'no-v': // may not see confidential resources
        $userpermissions = array_values(array_diff($userpermissions, ['v']));
        break;
    case 'own': // only resources of somebody who has none
        $resource_created_by_filter = [999999999];
        break;
    case 'type':
        $restypes = '2';
        break;
    case 'pending':
        $archive = '-1';
        break;
    case 'editable':
        $editable = true;
        break;
    case 'no-edit':
        $userpermissions = array_values(array_diff($userpermissions, ['e0']));
        $editable = true;
        break;
    case 'filter': // a search filter of the group; rolled back
        db_begin_transaction('c2pa_test');
        ps_query("INSERT INTO filter (name, filter_condition) VALUES ('c2pa test', 1)");
        $filter = sql_insert_id();
        ps_query('INSERT INTO filter_rule (filter) VALUES (?)', ['i', $filter]);
        $rule = sql_insert_id();
        $node = ps_value('SELECT rn.node value FROM resource_node rn JOIN c2pa_check_privacy p ON p.resource = rn.resource
            JOIN resource r ON r.ref = rn.resource WHERE r.archive = 0 AND p.findings LIKE ?
            GROUP BY rn.node ORDER BY COUNT(*) DESC, rn.node LIMIT 1', ['s', '%"location"%'], 0);
        ps_query('INSERT INTO filter_rule_node (filter_rule, node_condition, node) VALUES (?, 1, ?)', ['i', $rule, 'i', $node]);
        $usersearchfilter = $filter;
        break;
    case 'share':
        $k = 'abcdef1234';
        break;
    case 'disk':
        $usage = do_search($argv[3], '', 'relevance', '0', -1, 'desc', false, DEPRECATED_STARSEARCH, false, true);
        echo json_encode($usage);
        exit;
}
$found = [];
foreach (array_slice($argv, 3) as $search) {
    $result = do_search($search, $restypes, 'resourceid', $archive, -1, 'asc', false, DEPRECATED_STARSEARCH,
        false, false, '', false, false, true, $editable);
    $refs = is_array($result) ? array_map('intval', array_column($result, 'ref')) : ['not a list'];
    sort($refs);
    $found[$search] = $refs;
}
if ($scenario === 'filter') {
    db_rollback_transaction('c2pa_test');
}
echo json_encode((object) $found);
PHP
docker cp -q "$tmp/search.php" "$rs_app:/tmp/c2pa-test-search.php"
search() { docker exec -u www-data "$rs_app" php /tmp/c2pa-test-search.php "$@"; }

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"

# --- the library ---
docker exec -i "$rs_app" exiftool -q -XMP-dc:Title=changed -o - - < "$images/C-signed.jpg" > "$tmp/altered.jpg"
r_personal="$(upload "$images/B-exif-personal.jpg")"
r_hidden="$(upload "$images/B-exif-personal.jpg")"
r_pending="$(upload "$images/D-signed-personal.jpg")"
r_plain="$(upload "$images/A-plain.jpg")"
r_invalid="$(upload "$tmp/altered.jpg")"
r_expired="$(upload "$images/C-signed.jpg")"
r_low="$(upload "$images/A-plain.jpg")"
r_medium="$(upload "$images/A-plain.jpg")"
r_broken="$(upload "$images/A-plain.jpg")"
entry() { printf '{\\"category\\":\\"%s\\",\\"where\\":\\"file\\",\\"item\\":\\"x\\"}' "$1"; }
rs_sql "UPDATE resource SET access = 2 WHERE ref = $r_hidden;
    UPDATE resource SET archive = -1 WHERE ref = $r_pending;
    UPDATE c2pa_check_verification SET status = 'expired' WHERE resource = $r_expired;
    UPDATE c2pa_check_privacy SET findings = '[$(entry rights)]' WHERE resource = $r_low;
    UPDATE c2pa_check_privacy SET findings = '[$(entry rights),$(entry place)]' WHERE resource = $r_medium;
    UPDATE c2pa_check_privacy SET findings = '[$(entry location)' WHERE resource = $r_broken"
check "setup: the changed file does not verify" \
    eq "$(rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $r_invalid")" "invalid"
sum_before="$(tables_sum)"

# --- AC1, AC2: what is found ---
expected "" all > "$tmp/report.json"
for status in invalid expired; do
    rs_sql "SELECT v.resource FROM c2pa_check_verification v JOIN c2pa_check_privacy p ON p.resource = v.resource
        WHERE v.status = '$status'" > "$tmp/$status.txt"
done
# compare <name> <user> <scenario> <words>: every search finds exactly those
# of an ordinary search with <words> that the report has under it
compare() {
    local words="${4:+ $4}" kinds s
    kinds="location place device_serial person_name depicted_person contact rights maker_note embedded_image after_image file_name identity"
    kinds="$kinds earlier_signer action_text" # SPEC-028
    local all=("!c2pahigh$words" "!c2pamedium$words" "!c2palow$words" "!c2painvalid$words" "!c2paexpired$words")
    for s in $kinds; do all+=("!c2pakind:$s$words"); done
    search "$2" "$3" "${4:-}" "${all[@]}" > "$tmp/found.json"
    if python3 -I - "$tmp" "$4" <<'PY'
import sys, json, re
tmp, words = sys.argv[1:]
found = json.load(open(tmp + "/found.json"))
report = json.load(open(tmp + "/report.json"))["list"]
verdict = {s: {int(x) for x in open(f"{tmp}/{s}.txt").read().split()} for s in ("invalid", "expired")}
ordinary = set(found.pop(words))
problems, total = [], 0
for search, refs in found.items():
    name = search[5:].split(" ")[0]
    if name in verdict: want = verdict[name]
    elif name.startswith("kind:"): want = {r[0] for r in report if name[5:] in dict(p.split(":") for p in r[2].split(";") if p)}
    else: want = {r[0] for r in report if r[5] == name}
    want = {int(x) for x in want} & ordinary
    total += len(want)
    if set(refs) != want or len(refs) != len(set(refs)):
        problems.append((search, len(refs), len(want), sorted(set(refs) ^ want)[:5]))
print(f"# ordinary {len(ordinary)}, found {total} in {len(found)} searches")
if problems or len(found) != 19: print(problems); sys.exit(1)
PY
    then pass "$1"; else fail "$1"; fi
}
in_search() { # $1 resource, $2 user, $3 scenario, $4 search
    search "$2" "$3" "$4" | python3 -I -c 'import sys, json; sys.exit(int(sys.argv[1]) not in list(json.load(sys.stdin).values())[0])' "$1"
}
not_in_search() { ! in_search "$@"; }

compare "AC1 an administrator finds what the report has" "$username" plain ""
check "AC1 high" in_search "$r_personal" "$username" plain '!c2pahigh'
check "AC1 medium" in_search "$r_medium" "$username" plain '!c2pamedium'
check "AC1 medium is not low" not_in_search "$r_medium" "$username" plain '!c2palow'
check "AC1 low" in_search "$r_low" "$username" plain '!c2palow'
check "AC1 a kind below the highest level" in_search "$r_medium" "$username" plain '!c2pakind:rights'
check "AC1 nothing found, not found" not_in_search "$r_plain" "$username" plain '!c2pakind:location'
check "AC1 findings that cannot be read are not found" not_in_search "$r_broken" "$username" plain '!c2pahigh'
check "AC1 invalid" in_search "$r_invalid" "$username" plain '!c2painvalid'
check "AC1 expired" in_search "$r_expired" "$username" plain '!c2paexpired'
check "AC1 the source profile" eq "$(docker exec -u www-data "$rs_app" php -r '
    include "/var/www/html/include/boot.php"; include_once "/var/www/html/include/do_search.php";
    setup_user(get_user(ps_value("SELECT ref value FROM user WHERE username = ?", ["s", $argv[1]], 0)));
    $c2pa_check_profile = "source";
    $refs = array_column(do_search("!c2pahigh", "", "resourceid", "0", -1, "desc", false, 0, false, false, "", false, false, true), "ref");
    echo in_array((int) $argv[2], array_map("intval", $refs), true) ? "found" : "not found";' "$username" "$r_medium")" "found"

compare "AC2 with a further word" "$username" plain "test"
check "AC2 a confidential resource, with the right" in_search "$r_hidden" "$username" plain '!c2pahigh'
check "AC2 a confidential resource, without it" not_in_search "$r_hidden" "$username" no-v '!c2pahigh'
compare "AC2 without the right to confidential resources" "$username" no-v ""
compare "AC2 with a search filter" "$username" filter ""
compare "AC2 with only the resources of one user" "$username" own ""
compare "AC2 with a resource type" "$username" type ""
compare "AC2 in another workflow state" "$username" pending ""
check "AC2 a pending resource is not found by default" not_in_search "$r_pending" "$username" plain '!c2pahigh'
check "AC2 and is when asked for" in_search "$r_pending" "$username" pending '!c2pahigh'
compare "AC2 only what may be edited" "$username" editable ""
compare "AC2 without the right to edit" "$username" no-edit ""
check "AC2 ResourceSpace adds up the disk usage" eq "$(search "$username" disk '!c2pahigh' \
    | python3 -I -c 'import sys, json; r = json.load(sys.stdin); print(len(r) == 1 and int(r[0]["total_resources"]) > 0)')" "True"

# --- AC10: nothing, not everything ---
finds_nothing() { # user, scenario, searches
    search "$@" | python3 -I -c 'import sys, json; r = json.load(sys.stdin); sys.exit(not r or any(r.values()))'
}
finds_all() {
    search "$username" plain '' "$1" | python3 -I -c 'import sys, json; a, b = json.load(sys.stdin).values(); sys.exit(a != b or not a)'
}
check "AC10 another user finds nothing" finds_nothing c2pa_test_user plain '!c2pahigh' '!c2pakind:location' '!c2painvalid' '!c2pahigh test' '!c2paX'
check "AC10 a share link finds nothing" finds_nothing "$username" share '!c2pahigh' '!c2pakind:location'
check "AC10 an unknown search finds nothing" finds_nothing "$username" plain '!c2pakind:locatoin' '!C2PAHIGH' '!c2pa' '!c2pahigh,test' '!c2paunknown test'
check "AC10 a search of nobody's is left to ResourceSpace" finds_all '!nosuchthing'
rs_api 'function=do_search&param1=%21c2pahigh&param2=&param3=resourceid&param4=0&param5=-1' > "$tmp/api.json"
check "AC10 the API finds nothing" eq "$(python3 -I -c 'import sys, json; r = json.load(open(sys.argv[1])); print(len(r.get("data", r) if isinstance(r, dict) else r))' "$tmp/api.json")" "0"

# --- the pages ---
page() { curl -s -b "$1" -o "$tmp/$2" -w '%{http_code}' "$rs_url/pages/$3"; }
shown() { grep -oE 'ResourceShell[0-9]+' "$1" | sort -u | wc -l | tr -d ' '; }
check "AC1 the search page opens" eq "$(page "$admin_jar" high.html 'search.php?search=%21c2pahigh')" "200"
check "AC1 it shows a full page" eq "$(shown "$tmp/high.html")" "48"
page "$admin_jar" kind.html 'search.php?search=%21c2pakind%3Aperson_name&order_by=title&display=list' >/dev/null
check "AC1 a colon and underscore in the address" eq "$(( $(shown "$tmp/kind.html") > 0 ))" "1"
page "$user_jar" user.html 'search.php?search=%21c2pahigh' >/dev/null
check "AC10 another user's page shows none" eq "$(shown "$tmp/user.html")" "0"
page "$admin_jar" wrong.html 'search.php?search=%21c2pakind%3Alocatoin' >/dev/null
check "AC10 a misspelt kind shows none" eq "$(shown "$tmp/wrong.html")" "0"
edit='edit.php?order_by=resourceid&editsearchresults=true&archive=&restypes=&sort=desc&language=en&search='
selected() { grep -oE '[0-9]+ resources selected' "$1" | head -1; }
page "$admin_jar" edit.html "$edit%21c2pahigh" >/dev/null
check "AC2 edit all opens for exactly those found" eq "$(selected "$tmp/edit.html")" \
    "$(search "$username" plain '!c2pahigh' | python3 -I -c 'import sys, json; print(len(json.load(sys.stdin)["!c2pahigh"]))') resources selected"
page "$admin_jar" edit-wrong.html "$edit%21c2pakind%3Alocatoin" >/dev/null
check "AC10 edit all does not open for a misspelt kind" eq "$(selected "$tmp/edit-wrong.html")" ""

# --- AC5: the link in the report ---
report() { curl -s -b "$admin_jar" -o "$tmp/$1" "$rs_url/plugins/$plugin/pages/report.php?$2"; }
report level.html 'level=medium&language=en'
report level-nl.html 'level=high&language=nl'
report all.html 'language=en'
link="$(grep -oE '<a href="[^"]*">Show in ResourceSpace</a>' "$tmp/level.html" | cut -d'"' -f2)"
check "AC5 the link of a chosen level" eq "$link" "/pages/search.php?search=%21c2pamedium"
check "AC5 it opens the search" eq "$(page "$admin_jar" link.html "${link#/pages/}")" "200"
check "AC5 and finds resources" eq "$(( $(shown "$tmp/link.html") > 0 ))" "1"
check "AC5 it says what is not shown" grep -qF 'Archived resources, and others that a normal search leaves out, are not shown.' "$tmp/level.html"
check "AC5 the link in Dutch" grep -qF 'search=%21c2pahigh">Tonen in ResourceSpace</a>' "$tmp/level-nl.html"
check "AC5 no link without a level" eq "$(grep -c 'Show in ResourceSpace' "$tmp/all.html")" "0"
rs_sql "INSERT INTO collection (name, user, created) SELECT 'C2PA search test', ref, NOW() FROM user WHERE username = '$username'"
collection="$(rs_sql "SELECT MAX(ref) FROM collection WHERE name = 'C2PA search test'")"
rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r_personal)"
report collection.html "collection=$collection&level=high&language=en"
rs_sql "DELETE FROM collection_resource WHERE collection = $collection; DELETE FROM collection WHERE ref = $collection"
check "AC5 the report of a collection opened" grep -q "data-c2pa-collection=\"$collection\"" "$tmp/collection.html"
check "AC5 no link in it" eq "$(grep -c 'Show in ResourceSpace' "$tmp/collection.html")" "0"

# --- AC6: the title ---
title() { # $1 jar, $2 search, $3 language
    page "$1" title.html "search.php?language=$3&search=$2" >/dev/null
    grep -oE 'SearchBreadcrumbs"><a [^>]*>[^<]*' "$tmp/title.html" | head -1 | sed 's/.*>//'
}
check "AC6 the title of a level" eq "$(title "$admin_jar" '%21c2pahigh' en)" "Personal data: High"
check "AC6 in Dutch" eq "$(title "$admin_jar" '%21c2pahigh' nl)" "Persoonsgegevens: Hoog"
check "AC6 the title of a kind" eq "$(title "$admin_jar" '%21c2pakind%3Alocation' en)" "Personal data: GPS location"
check "AC6 the title of a verdict" eq "$(title "$admin_jar" '%21c2painvalid' en)" "Content Credentials: Do not verify"
check "AC6 with a further word" eq "$(title "$admin_jar" '%21c2pahigh+test' en)" "Personal data: High"
check "AC6 another search keeps its title" eq "$(title "$admin_jar" '%21locked' en)" "Locked resources"
check "AC10 no title for another user" eq "$(title "$user_jar" '%21c2pahigh' en)" ""

# --- AC2: a further word on the page itself ---
for q in '!c2pahigh' '!c2pakind:person_name'; do
    page "$admin_jar" word.html "search.php?per_page=240&search=$(printf '%s' "$q" | sed 's/!/%21/; s/:/%3A/')+test" >/dev/null
    check "AC2 $q with a further word, on the page" eq "$(shown "$tmp/word.html")" \
        "$(search "$username" plain "$q test" | python3 -I -c 'import sys, json; print(len(*json.load(sys.stdin).values()))')"
done

# --- AC9: nothing is changed ---
check "AC9 searching changed nothing" eq "$(tables_sum)" "$sum_before"

# --- AC7: a table cannot be read ---
rs_sql "RENAME TABLE c2pa_check_privacy TO c2pa_test_aside"
check "AC7 without a table nothing is found" finds_nothing "$username" plain '!c2pahigh' '!c2painvalid'
check "AC7 the page is shown" eq "$(page "$admin_jar" broken.html 'search.php?search=%21c2pahigh')" "200"
check "AC7 it shows none" eq "$(shown "$tmp/broken.html")" "0"
check "AC7 it shows no error" eq "$(grep -ciE 'Sorry, an error|Fatal error|Warning:|SQLSTATE' "$tmp/broken.html")" "0"
page "$admin_jar" ordinary.html 'search.php?search=' >/dev/null
check "AC7 an ordinary search works" eq "$(shown "$tmp/ordinary.html")" "48"
check "AC7 ResourceSpace did not add the table" eq "$(rs_sql "SHOW TABLES LIKE 'c2pa_check_privacy'")" ""
put_table_back
check "AC7 the table is back" in_search "$r_personal" "$username" plain '!c2pahigh'

check "no PHP error in the log" eq "$(new_log_lines "$log_start" | grep -c 'PHP ')" "0"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; exit 1; fi
