#!/usr/bin/env bash
# SPEC-034 against the development ResourceSpace in docker/: the two
# permissions on the page of a user group, and what a user with one of them
# reads: the panel, the report and its CSV, that of a collection, the privacy
# officer's page, the searches; what a reviewer does: mark, together too, and
# see the values. What is refused, also through a share link. Downloads are
# for both as for any user.
#
# Usage: tests/integration/permissions.sh
# Leaves behind: two test resources and the test user "c2pa_test_user", in
# its old group. The plugin ends deactivated, with the download setting off.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
pages="$rs_url/plugins/$plugin/pages"
group_name="c2pa_test_permissions"
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
collection=""
key=""
refs="0"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "       got: ${1:0:300}"; echo "       not: ${2:0:300}"; return 1; }; }
has() { grep -qF -- "$2" "$1" || { echo "       not in $(basename "$1"): $2"; return 1; }; }
hasnt() { ! grep -qF -- "$2" "$1" || { echo "       in $(basename "$1"): $2"; return 1; }; }

remove_group() {
    rs_sql "UPDATE user SET usergroup = 2 WHERE username = 'c2pa_test_user';
        DELETE FROM usergroup WHERE name = '$group_name'"
}
# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    guard off
    remove_group
    rs_sql "DELETE FROM c2pa_check_review WHERE resource IN ($refs)"
    [ -n "$key" ] && rs_sql "DELETE FROM external_access_keys WHERE access_key = '$key'"
    [ -n "$collection" ] && rs_api "function=delete_collection&param1=$collection" >/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

get() { curl -s -b "$1" -o "$tmp/$2" "$3"; }
upload() {
    local ref
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$root/tests/fixtures/images/B-exif-personal.jpg" -o /dev/null
    echo "$ref"
}
group() { rs_sql "UPDATE usergroup SET permissions = '$base${1:+,$1}' WHERE name = '$group_name'"; } # another permission
# the plugin's part of a page, without the link that a reader does not get and the time it was made
part() {
    python3 -I -c '
import re, sys
text = open(sys.argv[1]).read()
start = text.find("<div class=\"BasicsBox c2pa-check-")
text = text[start:text.find("<!--End CentralSpaceFC-->", start)] if start >= 0 else "no part"
text = re.sub("<p data-c2pa-many-link>.*?</p>", "", text)
text = re.sub("data-c2pa-officer-made>[^<]*", "", text)
print(text)' "$tmp/$1"
}
base='s,g,f*,j*'   # search, full access to open resources, all fields, all featured collections

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
remove_group
rs_sql "INSERT INTO usergroup (name, permissions) VALUES ('$group_name', '$base')"
group_ref="$(rs_sql "SELECT ref FROM usergroup WHERE name = '$group_name'")"
rs_test_user_login "$user_jar"
rs_sql "UPDATE user SET usergroup = $group_ref WHERE username = 'c2pa_test_user'"
open="$(upload)"
closed="$(upload)"
refs="$open,$closed"
rs_sql "UPDATE resource SET access = 2 WHERE ref = $closed" # confidential
collection="$(rs_api 'function=create_collection&param1=c2pa_test_permissions' | tr -dc '0-9')"
rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $open), ($collection, $closed);
    UPDATE collection SET type = 4 WHERE ref = $collection" # public
log_start="$(docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log')"

# --- AC1: the page of the group ---
group_page="$rs_url/pages/admin/admin_group_permissions.php?ref=$group_ref"
box() { # the box of a permission on the saved page, without line breaks
    tr -d '\n' < "$tmp/group.html" | grep -oE "name=\"checked_$(printf %s "$1" | base64)\"[^>]*>" | tr -s ' '
}
give() { # give or take a permission as the page does
    curl -s -b "$admin_jar" -o /dev/null "$group_page" --data-urlencode "save=true" --data-urlencode "ajax=true" \
        --data-urlencode "permissions[0][permission]=$(printf %s "$1" | base64)" --data "permissions[0][reverse]=0" \
        --data "permissions[0][checked]=$2" --data-urlencode "CSRFToken=$(rs_csrf "$admin_jar" pages/home.php)"
}
stored() { rs_sql "SELECT permissions FROM usergroup WHERE ref = $group_ref"; }
get "$admin_jar" group.html "$group_page"
check "AC1 a heading" has "$tmp/group.html" '<th colspan="3" class="permheader">Content Credentials and personal data</th>'
for p in c2pa_report c2pa_review; do
    check "AC1 $p is there" test -n "$(box "$p")"
    check "AC1 $p is not ticked, and can be" test -z "$(box "$p" | grep -oE 'checked( |>)|disabled')"
    give "$p" true
    check "AC1 $p is stored" eq "$(stored | tr ',' '\n' | grep -cx "$p")" 1
    get "$admin_jar" group.html "$group_page"
    check "AC1 $p is ticked now" test -n "$(box "$p" | grep -oE ' checked')"
    give "$p" false
    check "AC1 $p is taken away" eq "$(stored | tr ',' '\n' | grep -cx "$p")" 0
done
group a
get "$admin_jar" group.html "$group_page"
check "AC1 with a: both ticked and fixed" eq "$(for p in c2pa_report c2pa_review; do box "$p"; done | grep -c 'disabled checked')" 2

# --- AC7: the menu under one's own name ---
menu() { # how often the link is in it
    get "$1" home.html "$rs_url/pages/user/user_home.php?language=en"
    grep -c 'data-c2pa-menu><a href="/plugins/c2pa_check/pages/report.php"' "$tmp/home.html"
}
check "AC7 the administrator has the link, once" eq "$(menu "$admin_jar")" 1
for p in c2pa_report c2pa_review; do
    group "$p"
    check "AC7 $p has the link, once" eq "$(menu "$user_jar")" 1
done
group ""
check "AC7 another user has not" eq "$(menu "$user_jar")" 0
check "AC7 and does have the menu" has "$tmp/home.html" 'login.php?logout=true'

# --- AC2, AC6: reading, next to what the administrator reads ---
rs_sql "INSERT INTO c2pa_check_review (resource, file_sha256, places, map_copied, verdict, reviewed_by, reviewed_at)
    SELECT v.resource, v.file_sha256,
        'location:file;place:file;device_serial:file;person_name:file;depicted_person:file;contact:file;rights:file',
        1, v.status, (SELECT ref FROM user WHERE username = '$username'), '2026-12-15 12:00:00'
        FROM c2pa_check_verification v WHERE v.resource = $open"
search="$rs_url/pages/search.php?language=en&order_by=resourceid&sort=DESC&search=$(python3 -I -c 'import urllib.parse; print(urllib.parse.quote("!c2pakind:location"))')"
views=("report|$pages/report.php?language=en&review=all" "csv|$pages/report.php?language=en&format=csv&review=all"
    "collection|$pages/report.php?language=en&collection=$collection&review=all"
    "collection-csv|$pages/report.php?language=en&collection=$collection&format=csv&review=all"
    "officer|$pages/officer.php?language=en" "officer-collection|$pages/officer.php?language=en&collection=$collection")
for v in "${views[@]}"; do get "$admin_jar" "admin-${v%%|*}.html" "${v#*|}"; done
get "$admin_jar" admin-view.html "$rs_url/pages/view.php?ref=$open&language=en"
get "$admin_jar" admin-search.html "$search"
check "setup: the newest first, both for the administrator" test -n "$(grep -F "ref=$open" "$tmp/admin-search.html")" -a \
    -n "$(grep -F "ref=$closed" "$tmp/admin-search.html")"
check "setup: the administrator can mark or take away" has "$tmp/admin-view.html" 'pages/review.php'
for p in c2pa_report c2pa_review; do
    group "$p"
    for v in "${views[@]}"; do
        n="${v%%|*}"
        get "$user_jar" "$n.html" "${v#*|}"
        if [[ "$n" = *csv ]]; then
            check "AC2 $p: $n has rows" test "$(wc -l < "$tmp/$n.html")" -gt 2
            check "AC2 $p: $n equals the administrator's" cmp -s "$tmp/$n.html" "$tmp/admin-$n.html"
        else
            check "AC2 $p: $n is there" grep -q 'data-count=' "$tmp/$n.html"
            check "AC2 $p: $n equals the administrator's" eq "$(part "$n.html")" "$(part "admin-$n.html")"
        fi
        check "AC7 $p: $n has no link to the setup page" hasnt "$tmp/$n.html" "$plugin/pages/setup.php"
    done
    if [ "$p" = c2pa_report ]; then
        check "AC2 $p: no link to review together" hasnt "$tmp/report.html" 'review_many.php'
    else
        check "AC3 $p: a link to review together" has "$tmp/report.html" 'review_many.php'
    fi
    check "AC6 $p: the confidential one is in the list, by number" has "$tmp/collection-csv.html" "$closed,"
    get "$user_jar" view.html "$rs_url/pages/view.php?ref=$open&language=en"
    check "AC2 $p: the kinds on the resource's page" has "$tmp/view.html" 'data-category="location"'
    check "AC2 $p: who may see it" has "$tmp/view.html" 'Shown only to those with permission for it.'
    check "AC2 $p: by whom it was reviewed" grep -qE 'Reviewed by [^<]+ on 2026-12-15 12:00:00\.' "$tmp/view.html"
    check "AC2 $p: buttons only to review" eq "$(grep -oE "$plugin/pages/[a-z_]+" "$tmp/view.html" | sort -u | tr '\n' ' ')" \
        "$([ "$p" = c2pa_report ] || echo "$plugin/pages/review $plugin/pages/values ")"
    get "$user_jar" closed.html "$rs_url/pages/view.php?ref=$closed&language=en"
    check "AC6 $p: the confidential resource does not open" hasnt "$tmp/closed.html" 'data-category'
    get "$user_jar" search.html "$search"
    check "AC2 $p: the search finds it" has "$tmp/search.html" "ref=$open"
    check "AC6 $p: the search leaves out the confidential one" hasnt "$tmp/search.html" "ref=$closed"
    get "$user_jar" menu.html "$rs_url/pages/ajax/load_actions.php?actiontype=collection&ref=$collection&page=collection_manage"
    check "AC2 $p: the report in the collection's menu" has "$tmp/menu.html" 'value="c2pa_check_report"'
done
rs_sql "UPDATE collection SET type = 0 WHERE ref = $collection" # the administrator's own
get "$user_jar" private.html "$pages/report.php?language=en&collection=$collection"
check "AC6 another's collection: no report" hasnt "$tmp/private.html" 'data-count='
rs_sql "UPDATE collection SET type = 4 WHERE ref = $collection"

# --- AC4: refused ---
check_refused() { # <name>: nothing of the plugin's reading pages
    local v n
    for v in "${views[@]}" "many|$pages/review_many.php" "setup|$pages/setup.php"; do
        n="${v%%|*}"
        get "$user_jar" "no-$n.html" "${v#*|}"
        check "AC4 $1: $n is refused" eq "$(grep -cE 'data-count=|resource,verdict|c2pa-check-|c2pa_check_guard' "$tmp/no-$n.html")" 0
    done
}
shown="$(grep -oE 'name="shown" value="[0-9a-f]+"' "$tmp/admin-view.html" | sed -E 's/.*value="([^"]+)"/\1/')"
post() { # <page> <field=value>...
    local page="$1" args=() f; shift
    for f in "$@"; do args+=(--data-urlencode "$f"); done
    curl -s -b "$user_jar" -o "$tmp/posted.html" "$pages/$page" "${args[@]}" \
        --data-urlencode "CSRFToken=$(rs_csrf "$user_jar" pages/home.php)"
}
marks() { rs_sql "SELECT * FROM c2pa_check_review WHERE resource IN ($refs)"; }
before="$(marks)"
group c2pa_report
for v in "many|$pages/review_many.php" "setup|$pages/setup.php"; do
    get "$user_jar" "no-${v%%|*}.html" "${v#*|}"
    check "AC4 c2pa_report: ${v%%|*} is refused" hasnt "$tmp/no-${v%%|*}.html" 'class="BasicsBox'
done
post review.php "ref=$open" action=remove "shown=$shown"
check "AC4 c2pa_report: the mark is not taken away" eq "$(marks)" "$before"
rs_sql "DELETE FROM c2pa_check_review WHERE resource = $open"
get "$admin_jar" admin-view.html "$rs_url/pages/view.php?ref=$open&language=en"
shown="$(grep -oE 'name="shown" value="[0-9a-f]+"' "$tmp/admin-view.html" | sed -E 's/.*value="([^"]+)"/\1/')"
check "setup: what the administrator's button sends" test -n "$shown"
post review.php "ref=$open" action=mark "shown=$shown"
check "AC4 c2pa_report: no mark is made" eq "$(marks)" ""
post review_many.php action=mark "group=0123456789abcdef" "ticked[]=$open-$shown"
check "AC4 c2pa_report: no mark is made together" eq "$(marks)" ""
post values.php "ref=$open"
check "AC4 c2pa_report: no value is shown" hasnt "$tmp/posted.html" 'data-category'
get "$user_jar" unmarked.html "$rs_url/pages/view.php?ref=$open&language=en"
check "AC2 without a mark: no empty part" hasnt "$tmp/unmarked.html" 'c2pa-check-review'

# --- AC3: reviewing ---
group c2pa_review
me="$(rs_sql "SELECT ref FROM user WHERE username = 'c2pa_test_user'")"
# ResourceSpace itself counts the visits to a resource's page
columns="$(rs_sql "SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'resource' AND column_name NOT IN ('hit_count', 'new_hit_count')" | paste -sd, -)"
others() {
    rs_sql "CHECKSUM TABLE resource_node, c2pa_check_verification, c2pa_check_privacy, c2pa_check_link"
    rs_sql "SELECT $columns FROM resource ORDER BY ref" | shasum
}
untouched="$(others)"
post review.php "ref=$open" action=mark "shown=$shown"
check "AC3 marked, with the reviewer's name" eq \
    "$(rs_sql "SELECT reviewed_by, together FROM c2pa_check_review WHERE resource = $open" | tr '\t' ' ')" "$me 1"
post review.php "ref=$closed" action=mark "shown=$shown"
check "AC3 not a resource that does not open" eq "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_review WHERE resource IN ($refs)")" 1
get "$admin_jar" marked.html "$rs_url/pages/view.php?ref=$open&language=en"
check "AC3 the administrator reads who" has "$tmp/marked.html" 'Reviewed by Test User (fictitious) on '
post review.php "ref=$open" action=remove "shown=$shown"
check "AC3 taken away" eq "$(marks)" ""
get "$user_jar" groups.html "$pages/review_many.php?language=en&collection=$collection"
many="$(grep -oE 'data-c2pa-group="[0-9a-f]{16}"' "$tmp/groups.html" | head -1 | grep -oE '[0-9a-f]{16}')"
get "$user_jar" many.html "$pages/review_many.php?language=en&collection=$collection&group=$many"
check "AC3 together: the one that opens" eq "$(grep -oE 'name="ticked\[\]" value="[0-9]+' "$tmp/many.html" | grep -oE '[0-9]+$')" "$open"
check "AC6 together: the confidential one is left out, and said so" has "$tmp/many.html" '1 not shown, because you may not open them.'
box="$(grep -oE 'name="ticked\[\]" value="[^"]+' "$tmp/many.html" | sed 's/.*"//')"
post review_many.php action=mark "collection=$collection" "group=$many" after=0 "ticked[]=$box"
check "AC3 together: marked" eq "$(rs_sql "SELECT reviewed_by FROM c2pa_check_review WHERE resource IN ($refs)")" "$me"
post values.php "ref=$open"
check "AC3 the values are shown" has "$tmp/posted.html" 'data-category="location"'
post values.php "ref=$closed"
check "AC3 not of a resource that does not open" hasnt "$tmp/posted.html" 'data-category'
check "AC9 nothing but the marks changed" eq "$(others)" "$untouched"
rs_sql "DELETE FROM c2pa_check_review WHERE resource IN ($refs)"

# --- AC5: downloads ---
guard() {
    curl -s -b "$admin_jar" -o /dev/null "$pages/setup.php" --data-urlencode "c2pa_check_guard=$1" \
        --data-urlencode "c2pa_check_profile=general" --data-urlencode "CSRFToken=$(rs_csrf "$admin_jar" pages/home.php)"
}
download() {
    curl -s -b "$1" -o "$tmp/got" "$rs_url/pages/download.php?ref=$open&size=&ext=jpg"
    if cmp -s "$tmp/got" "$original"; then echo original
    elif grep -q 'cannot be downloaded until it has been reviewed' "$tmp/got"; then echo blocked
    elif [ "$(head -c 2 "$tmp/got" | xxd -p)" = ffd8 ]; then echo copy
    else echo other; fi
}
original="$root/tests/fixtures/images/B-exif-personal.jpg"
warning() {
    get "$user_jar" warning.html "$rs_url/pages/view.php?ref=$open&language=en"
    grep -oE '<div class="c2pa-check-download-warning".*</strong></p></div>' "$tmp/warning.html"
}
for mode in block clean; do
    guard "$mode"
    want="$([ "$mode" = block ] && echo blocked || echo copy)"
    group ""
    text="$(warning)"
    check "AC5 $mode: any user" eq "$(download "$user_jar")" "$want"
    check "AC5 $mode: any user is told" test -n "$text"
    for p in c2pa_report c2pa_review; do
        group "$p"
        check "AC5 $mode: $p the same" eq "$(download "$user_jar")" "$want"
        check "AC5 $mode: $p is told the same" eq "$(warning)" "$text"
    done
    check "AC5 $mode: the administrator the original" eq "$(download "$admin_jar")" original
done
guard off

for p in "" "c2pa,C2PA_REPORT,c2pa_reports,C2PA_REVIEW"; do
    group "$p"
    check_refused "${p:-no permission}"
    get "$user_jar" view.html "$rs_url/pages/view.php?ref=$open&language=en"
    check "AC4 ${p:-no permission}: the panel without personal data" eq \
        "$(grep -cE 'data-category|data-c2pa-admin' "$tmp/view.html") $(grep -c 'data-c2pa-status' "$tmp/view.html")" "0 1"
    get "$user_jar" search.html "$search"
    check "AC4 ${p:-no permission}: the search finds nothing" hasnt "$tmp/search.html" "ref=$open"
done

# a share link made by someone who may read and review
group c2pa_report,c2pa_review
key="$(openssl rand -hex 5)"
rs_sql "INSERT INTO external_access_keys (resource, access_key, user, usergroup, access, expires, date)
    SELECT $open, '$key', ref, $group_ref, 0, NULL, NOW() FROM user WHERE username = 'c2pa_test_user'"
curl -s -o "$tmp/shared.html" "$rs_url/pages/view.php?ref=$open&k=$key&language=en"
check "AC4 the share link opens the resource" has "$tmp/shared.html" 'RecordBox'
check "AC4 the share link shows no panel" hasnt "$tmp/shared.html" 'data-c2pa-status'
for v in "${views[@]}"; do
    curl -s -o "$tmp/shared-page.html" "${v#*|}&k=$key&ref=$open"
    check "AC4 the share link does not open ${v%%|*}" eq \
        "$(grep -cE 'data-count=|resource,verdict' "$tmp/shared-page.html")" 0
done

# --- AC8: the plugin off ---
group ""
give c2pa_report true # through the page: ResourceSpace keeps what it read of a group
rs_set_plugin "$admin_jar" deactivate "$plugin"
get "$admin_jar" group.html "$group_page"
check "AC8 off: among the custom permissions" has "$tmp/group.html" 'data-custom_permissions_copy="c2pa_report"'
get "$user_jar" off.html "$pages/report.php?language=en"
check "AC8 off: does nothing" hasnt "$tmp/off.html" 'data-count='
rs_set_plugin "$admin_jar" activate "$plugin"

for f in home report officer collection groups many view search group admin-report; do
    check "$f page shows no error" eq "$(grep -cE 'Sorry, an error has occurred|Fatal error|Warning:|Notice:' "$tmp/$f.html")" 0
done
new="$(docker exec "$rs_app" sh -c "tail -n +$(( log_start + 1 )) /var/log/apache2/error.log")"
check "AC9 nothing in the error log" eq "$new" ""

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
