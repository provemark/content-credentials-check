#!/usr/bin/env bash
# SPEC-033 step 3 against the development ResourceSpace in docker/: from the
# report to "Review together", to a group of 101, its first hundred with
# their pictures, and the next one; marking the ticked ones, what is refused,
# undoing; who may; what the page says under each download setting.
#
# Usage: tests/integration/review-many.sh
# Leaves behind: two test resources, the test user "c2pa_test_user". The
# hundred copies it makes of one (rows, without files), its marks and its
# collection are removed; the download setting ends
# off. The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
many_url="$rs_url/plugins/$plugin/pages/review_many.php"
location='[{"category":"location","where":"file","item":"x"}]'
made="c2pa_test_together_copy"   # the title of the copies
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
collection=""
refs=""
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "       got: ${1:0:300}"; echo "       not: ${2:0:300}"; return 1; }; }
has() { grep -qF -- "$2" "$1" || { echo "       not in $(basename "$1"): $2"; return 1; }; }
not() { ! "$@"; }
number() { grep -oE -- "$2" "$1" | wc -l | tr -d ' '; }

put_table_back() {
    if [ -n "$(rs_sql "SHOW TABLES LIKE 'c2pa_test_aside_review'")" ]; then
        rs_sql "DROP TABLE IF EXISTS c2pa_check_review; RENAME TABLE c2pa_test_aside_review TO c2pa_check_review"
    fi
}
put_column_back() {
    if [ -n "$(rs_sql "SHOW COLUMNS FROM c2pa_check_review LIKE 'c2pa_test_aside'")" ]; then
        rs_sql "ALTER TABLE c2pa_check_review DROP COLUMN IF EXISTS together;
            ALTER TABLE c2pa_check_review RENAME COLUMN c2pa_test_aside TO together"
    fi
}
# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    put_column_back
    put_table_back
    [ -n "$refs" ] && rs_sql "DELETE FROM c2pa_check_review WHERE resource IN ($refs)"
    for table in c2pa_check_verification c2pa_check_privacy; do
        rs_sql "DELETE t FROM $table t JOIN resource r ON r.ref = t.resource WHERE r.field8 = '$made'"
    done
    rs_sql "DELETE FROM resource WHERE field8 = '$made'"
    [ -n "$collection" ] && rs_api "function=delete_collection&param1=$collection" >/dev/null
    save off >/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

save() { # the download setting
    curl -s -b "$admin_jar" -o /dev/null -w '%{http_code}' "$rs_url/plugins/$plugin/pages/setup.php" \
        --data-urlencode "c2pa_check_guard=$1" --data-urlencode "c2pa_check_profile=general" \
        --data-urlencode "CSRFToken=$(rs_csrf "$admin_jar" pages/home.php)"
}
get() { curl -s -b "$1" -o "$tmp/$2" "$3"; }
field() { grep -oE "name=\"$2\" value=\"[^\"]*\"" "$tmp/$1" | head -1 | sed -E 's/.*value="([^"]*)"/\1/'; }
boxes() { grep -oE 'name="ticked\[\]" value="[^"]+"' "$tmp/$1" | sed -E 's/.*value="([^"]*)"/\1/'; }
# send <jar> <token> <field=value>...: the form; prints the code and where it leads, and follows to $tmp/answer.html
send() {
    local jar="$1" token="$2" args=() out f; shift 2
    for f in "$@"; do args+=(--data-urlencode "$f"); done
    [ -n "$token" ] && args+=(--data-urlencode "CSRFToken=$token")
    out="$(curl -s -b "$jar" -o "$tmp/sent.html" -w '%{http_code} %{redirect_url}' "$many_url" "${args[@]}")"
    [[ "$out" == 302* ]] && get "$jar" answer.html "${out#* }&language=en"
    echo "$out"
}
marks() { rs_sql "SELECT COUNT(*) FROM c2pa_check_review WHERE resource IN ($refs)"; }
others() {
    rs_sql "CHECKSUM TABLE resource_node, collection_resource, c2pa_check_verification, c2pa_check_privacy, c2pa_check_link"
    rs_sql "SELECT * FROM c2pa_check_review WHERE resource NOT IN ($refs) ORDER BY resource" | shasum
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
rs_test_user_login "$user_jar"
save off >/dev/null

# --- a collection with 101 resources of one group and one of another ---
upload() {
    local ref
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$root/tests/fixtures/images/B-exif-personal.jpg" -o /dev/null
    echo "$ref"
}
source="$(upload)"
other="$(upload)"
rs_sql "UPDATE c2pa_check_privacy SET findings = '$location' WHERE resource = $source;
    UPDATE c2pa_check_privacy SET findings = '${location//location/rights}' WHERE resource = $other;
    UPDATE resource SET geo_lat = NULL, geo_long = NULL WHERE ref IN ($source, $other)"
# a hundred more as the plugin would have them: rows only, without files
rs_sql "INSERT INTO resource (resource_type, creation_date, archive, access, created_by, file_extension, has_image,
        preview_extension, field8)
    SELECT r.resource_type, NOW(), r.archive, r.access, r.created_by, r.file_extension, r.has_image, r.preview_extension,
        '$made' FROM resource r JOIN (SELECT ref FROM resource WHERE ref > 0 LIMIT 100) n WHERE r.ref = $source"
copies="$(rs_sql "SELECT ref FROM resource WHERE field8 = '$made' ORDER BY ref")"
for table in c2pa_check_verification c2pa_check_privacy; do
    columns="$(sed -E 's/,.*//' "$root/plugin/$plugin/dbstruct/table_$table.txt" | grep -vx resource | paste -sd, -)"
    rs_sql "INSERT INTO $table (resource, $columns) SELECT r.ref, $(sed -E 's/(^|,)/\1t./g' <<< "$columns")
        FROM resource r JOIN $table t ON t.resource = $source WHERE r.field8 = '$made'"
done
chosen="$source"$'\n'"$copies"
check "setup: 101 resources with a GPS location only" eq "$(wc -l <<< "$chosen" | tr -d ' ')" 101
refs="$(paste -sd, - <<< "$chosen"),$other"
first="$(head -1 <<< "$chosen")"; second="$(sed -n 2p <<< "$chosen")"; last="$(tail -1 <<< "$chosen")"
collection="$(rs_api 'function=create_collection&param1=c2pa_test_together' | tr -dc '0-9')"
rs_sql "INSERT INTO collection_resource (collection, resource)
    SELECT $collection, ref FROM resource WHERE ref IN ($refs)"
log_start="$(docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log')"
before="$(others)"
in="collection=$collection"

# --- from the report to the group ---
get "$admin_jar" report.html "$rs_url/plugins/$plugin/pages/report.php?$in&language=en"
link="$(grep -oE 'data-c2pa-many-link><a href="[^"]+"' "$tmp/report.html" | sed -E 's/.*href="([^"]+)"/\1/')"
check "the report links to it, with the collection" eq "$link" "/plugins/$plugin/pages/review_many.php?$in"
get "$admin_jar" groups.html "$rs_url$link&language=en"
check "AC1 two groups" eq "$(number "$tmp/groups.html" '<tr data-c2pa-group=')" 2
group="$(grep -oE '<tr data-c2pa-group="[0-9a-f]{16}" data-kinds="location" data-verdict="" data-map="no"' "$tmp/groups.html" \
    | grep -oE '[0-9a-f]{16}')"
link="$(grep -oE '<a href="[^"]+">GPS location</a>' "$tmp/groups.html" | sed -E 's/.*href="([^"]+)".*/\1/; s/&amp;/\&/g')"
check "AC1 a group is a link" eq "$link" "/plugins/$plugin/pages/review_many.php?$in&group=$group"

# --- AC2 ---
start="$(python3 -c 'import time; print(time.time())')"
get "$admin_jar" first.html "$rs_url$link&language=en"
python3 -c 'import sys, time; print("     a page of 100: %.2f s" % (time.time() - float(sys.argv[1])))' "$start"
check "AC2 a hundred boxes, the lowest numbers" eq "$(boxes first.html | cut -d- -f1)" "$(head -100 <<< "$chosen")"
check "AC2 a link back to the groups" has "$tmp/first.html" "review_many.php?$in\">All groups</a>"
check "AC2 none ticked" not grep -qE 'type="checkbox"[^>]*checked' "$tmp/first.html"
check "AC2 the total" has "$tmp/first.html" 'Showing 100 of 101.'
check "AC2 a hundred pictures, or that there is none" eq \
    "$(( $(number "$tmp/first.html" '<img src="[^"]*" alt="" loading="lazy">') + $(number "$tmp/first.html" 'No preview') ))" 100
picture="$(grep -oE '<img src="[^"]*" alt="" loading="lazy">' "$tmp/first.html" | head -1 | sed -E 's/.*src="([^"]*)".*/\1/; s/&amp;/\&/g')"
[[ "$picture" == http* ]] || picture="$rs_url$picture"
check "AC2 a picture is there" eq "$(curl -s -b "$admin_jar" -o /dev/null -w '%{http_code} %{content_type}' "$picture")" "200 image/jpeg"
check "AC2 with the download setting off no warning" not grep -q 'data-c2pa-many="download"' "$tmp/first.html"
get "$admin_jar" next.html "$rs_url$link&after=$(sed -n 100p <<< "$chosen")&language=en"
check "AC2 the next: the last one" eq "$(boxes next.html | cut -d- -f1)" "$last"
check "AC2 the setting block is saved" eq "$(save block)" 200
get "$admin_jar" block.html "$rs_url$link&language=en"
check "AC2 with block it says what marking does" has "$tmp/block.html" \
    'After this, users can download these originals as they are, with the data in them.'
save off >/dev/null

# --- AC3: marking two ---
token="$(field first.html CSRFToken)"
check "setup: the form has ResourceSpace's token" test -n "$token"
place=("$in" "group=$group" "after=0")
one="$(boxes first.html | sed -n 1p)"; two="$(boxes first.html | sed -n 2p)"
answer="$(send "$admin_jar" "$token" action=mark "${place[@]}" "ticked[]=$one" "ticked[]=$two")"
check "AC3 back to the same group" eq "${answer%%&at=*}" "302 $many_url?$in&group=$group"
check "AC3 two marks" eq "$(marks)" 2
check "AC3 the page says so" has "$tmp/answer.html" '2 marked as reviewed.'
check "AC3 and shows what is left" eq "$(boxes answer.html | cut -d- -f1)" "$(sed 1,2d <<< "$chosen")"
get "$admin_jar" view.html "$rs_url/pages/view.php?ref=$first&language=en"
check "AC3 the resource's page: reviewed" has "$tmp/view.html" 'data-c2pa-review="reviewed"'
check "AC8 together with one other" grep -qE 'Reviewed by [^<]+ on [0-9: -]{19}, together with 1 other\.' "$tmp/view.html"
check "AC9 nothing else changed" eq "$(others)" "$before"

# --- AC7: undoing it ---
undo=(action=undo "at=$(field answer.html at)" "marked=$(field answer.html marked)")
answer="$(send "$admin_jar" "$token" "${undo[@]}" "${place[@]}")"
check "AC7 undone" eq "$(marks)" 0
check "AC7 the page says so" has "$tmp/answer.html" '2 marks taken away.'
check "AC7 and shows them again" eq "$(boxes answer.html | head -1 | cut -d- -f1)" "$first"

# --- AC4: one changed since the page was shown ---
findings="$(rs_sql "SELECT findings FROM c2pa_check_privacy WHERE resource = $second")"
rs_sql "UPDATE c2pa_check_privacy SET findings = '[{\"category\":\"contact\",\"where\":\"file\",\"item\":\"x\"}]'
    WHERE resource = $second"
answer="$(send "$admin_jar" "$token" action=mark "${place[@]}" "ticked[]=$one" "ticked[]=$two")"
check "AC4 one mark" eq "$(marks)" 1
check "AC4 the page names the other" has "$tmp/answer.html" \
    "1 not marked, because they have changed since the page was shown: $second"
rs_sql "UPDATE c2pa_check_privacy SET findings = '${findings//\\/\\\\}' WHERE resource = $second;
    DELETE FROM c2pa_check_review WHERE resource = $first"

# --- AC5 ---
answer="$(send "$admin_jar" "$token" action=mark "${place[@]}")"
check "AC5 nothing ticked" has "$tmp/answer.html" 'Nothing was ticked.'
check "AC5 no token: refused" eq "$(send "$admin_jar" "" action=mark "${place[@]}" "ticked[]=$one")" "400 "
check "AC5 one bad entry: refused" eq \
    "$(send "$admin_jar" "$token" action=mark "${place[@]}" "ticked[]=$one" "ticked[]=$second-x")" "200 "
check "AC5 a place that is not one: refused" eq \
    "$(send "$admin_jar" "$token" action=mark "$in" "group=x" "after=0" "ticked[]=$one")" "200 "
user_token="$(rs_csrf "$user_jar" pages/home.php)"
check "AC5 a user: refused" eq "$(send "$user_jar" "$user_token" action=mark "${place[@]}" "ticked[]=$one")" "200 "
send "$tmp/none.txt" "$token" action=mark "${place[@]}" "ticked[]=$one" >/dev/null
curl -s -b "$admin_jar" -o /dev/null "$many_url?action=mark&group=$group&after=0&ticked%5B%5D=$one"
rs_set_plugin "$admin_jar" deactivate "$plugin"
send "$admin_jar" "$token" action=mark "${place[@]}" "ticked[]=$one" >/dev/null
rs_set_plugin "$admin_jar" activate "$plugin"
all=(); while IFS= read -r b; do all+=("ticked[]=$b"); done < <(boxes first.html; boxes next.html)
check "AC5 101 resources: refused" eq "$(send "$admin_jar" "$token" action=mark "${place[@]}" "${all[@]}")" "200 "
check "AC5 nothing was stored by any of these" eq "$(marks)" 0
get "$admin_jar" nogroup.html "$many_url?$in&group=0000000000000000&language=en"
check "AC5 a group that is not there" has "$tmp/nogroup.html" 'There is nothing to review in this group any more.'
get "$user_jar" user.html "$rs_url$link&language=en"
check "AC5 a user sees nothing of it" not grep -q 'ticked\|c2pa-check-many' "$tmp/user.html"

# --- AC3: a full page, and the last one after it ---
unset 'all[100]'
answer="$(send "$admin_jar" "$token" action=mark "${place[@]}" "${all[@]}")"
check "AC3 a hundred in one go" eq "$(marks)" 100
check "AC3 the last one is left" eq "$(boxes answer.html | cut -d- -f1)" "$last"
answer="$(send "$admin_jar" "$token" action=mark "${place[@]}" "ticked[]=$(boxes answer.html)")"
check "AC3 after the last the groups are shown" eq "$(number "$tmp/answer.html" '<tr data-c2pa-group=')" 1
check "AC3 ... with what was marked" has "$tmp/answer.html" '1 marked as reviewed.'

# --- AC8: the record ---
get "$admin_jar" view100.html "$rs_url/pages/view.php?ref=$first&language=en"
check "AC8 together with 99 others" has "$tmp/view100.html" ', together with 99 others.'
get "$admin_jar" alone.html "$rs_url/pages/view.php?ref=$last&language=en"
check "AC8 the last one was marked alone" grep -qE 'Reviewed by [^<]+ on [0-9: -]{19}\.<' "$tmp/alone.html"
officer="$rs_url/plugins/$plugin/pages/officer.php?$in&language=en"
get "$admin_jar" officer.html "$officer"
today="$(docker exec "$rs_app" date +%Y-%m-%d)"
check "AC8 the privacy officer's page: 101, of which 100 together" has "$tmp/officer.html" \
    "<td data-reviewed=\"101\">101</td><td>100</td><td>$today</td><td>$today</td>"
check "AC8 and its heading" has "$tmp/officer.html" '<th>Together with others</th>'
# an installation whose table does not have the column yet: both pages still work
rs_sql "ALTER TABLE c2pa_check_review RENAME COLUMN together TO c2pa_test_aside"
get "$admin_jar" oldview.html "$rs_url/pages/view.php?ref=$first&language=en"
get "$admin_jar" oldofficer.html "$officer"
put_column_back
check "AC8 without the column: reviewed, as before" grep -qE 'Reviewed by [^<]+ on [0-9: -]{19}\.<' "$tmp/oldview.html"
check "AC8 without the column: counted as one at a time" has "$tmp/oldofficer.html" \
    "<td data-reviewed=\"101\">101</td><td>0</td>"
rs_sql "DELETE FROM c2pa_check_review WHERE resource IN ($refs)"

for f in view100 alone officer oldview oldofficer report groups first next block answer view sent nogroup user; do
    check "$f page shows no error" \
        not grep -qE 'Sorry, an error has occurred|Fatal error|Warning:|Notice:' "$tmp/$f.html"
done
new="$(docker exec "$rs_app" sh -c "tail -n +$(( log_start + 1 )) /var/log/apache2/error.log")"
check "AC9 nothing in the error log" eq "$new" ""

# --- AC6 ---
rs_sql "RENAME TABLE c2pa_check_review TO c2pa_test_aside_review"
get "$admin_jar" unreadable.html "$rs_url$link&language=en"
check "AC6 it says so" has "$tmp/unreadable.html" 'The stored results could not be read.'
check "AC6 and offers nothing to tick" not grep -q 'ticked' "$tmp/unreadable.html"
put_table_back

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
