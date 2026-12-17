#!/usr/bin/env bash
# SPEC-022 against the development ResourceSpace in docker/: an
# administrator marks a resource as reviewed on its page and takes the mark
# away; the mark no longer counts when there is something new; others cannot
# mark and see nothing of it; nothing changes but the plugin's own table.
#
# Usage: tests/integration/review.sh
# Leaves behind: two test resources, the test user "c2pa_test_user". The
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
report_url="$rs_url/plugins/$plugin/pages/report.php"
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }
has() { grep -qF -- "$2" "$1"; }

put_table_back() {
    if [ -n "$(rs_sql "SHOW TABLES LIKE 'c2pa_test_aside_review'")" ]; then
        rs_sql "DROP TABLE IF EXISTS c2pa_check_review; RENAME TABLE c2pa_test_aside_review TO c2pa_check_review"
    fi
}
# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    put_table_back
    [ -n "${collection:-}" ] && rs_api "function=delete_collection&param1=$collection" >/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
send() { # $1 file, $2 resource
    local code
    code="$(rs_api "function=upload_multipart&param1=$2&param2=0&param3=0" -F "file=@$1" -o /dev/null -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$1") into $2 returned HTTP $code"
}
upload() {
    local ref
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    send "$1" "$ref"
    echo "$ref"
}
page() { # $1 jar, $2 resource, $3 file name, $4 language
    curl -s -b "$1" -o "$tmp/$3" "$rs_url/pages/view.php?ref=$2&language=${4:-en}"
}
form_token() { # the CSRF token of the review form; ResourceSpace prints it on lines of its own
    tr '\n' ' ' < "$1" | sed -nE 's/.*pages\/review.php">[^>]*name="CSRFToken" value="([^"]*)".*/\1/p'
}
shown() { tr '\n' ' ' < "$1" | sed -nE 's/.*name="shown" value="([0-9a-f]{64})".*/\1/p'; }
post() { # $1 jar, $2 file for the answer, then curl arguments; prints "<code> <location>"
    local jar="$1" out="$2"; shift 2
    curl -s -b "$jar" -o "$tmp/$out" -w '%{http_code} %{redirect_url}' "$rs_url/plugins/$plugin/pages/review.php" "$@"
}
send_form() { # $1 the page with the form, $2 action
    post "$admin_jar" answer.html --data-urlencode "CSRFToken=$(form_token "$tmp/$1")" -d "ref=$ref" -d "action=$2" \
        -d "shown=$(shown "$tmp/$1")"
}
json_rows() { parse_page "$1" | python3 -I -c 'import sys, json; print(*[r[0] for r in json.load(sys.stdin)["rows"]])'; }
marks() { rs_sql "SELECT COUNT(*) FROM c2pa_check_review WHERE resource = $1"; }
others() {
    rs_sql "CHECKSUM TABLE resource_node, resource_log, resource_dimensions, collection, collection_resource, plugins,
        usergroup, resource_type_field, node, c2pa_check_verification, c2pa_check_privacy"
    rs_sql "SELECT MD5(GROUP_CONCAT(CONCAT_WS(',', ref, archive, access, file_extension, geo_lat, file_checksum)))
        FROM resource WHERE ref = $ref"
    docker exec "$rs_app" sh -c "sha256sum '$path'"
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"
ref="$(upload "$images/D-signed-personal.jpg")"
plain="$(upload "$images/C-signed.jpg")"
path="$(docker exec -u www-data "$rs_app" php -r 'include "/var/www/html/include/boot.php";
    echo get_resource_path((int) $argv[1], true, "", false, "jpg");' "$ref")"

# --- AC1: marking ---
page "$admin_jar" "$ref" open.html
check "AC1 nobody has reviewed it" has "$tmp/open.html" 'data-c2pa-review="open"'
check "AC1 the button" has "$tmp/open.html" 'value="Mark as reviewed"'
check "AC1 setup: the form has ResourceSpace's token" test -n "$(form_token "$tmp/open.html")"
page "$admin_jar" "$ref" open-nl.html nl
check "AC1 the button in Dutch" has "$tmp/open-nl.html" 'value="Markeer als beoordeeld"'
page "$admin_jar" "$plain" plain.html
check "AC1 a resource that is not listed: the panel" has "$tmp/plain.html" 'data-c2pa-status="valid"'
check "AC1 ... has no button" not has "$tmp/plain.html" 'data-c2pa-review'
before="$(others)"
answer="$(send_form open.html mark)"
check "AC1 back to the page" eq "$answer" "302 $rs_url/pages/view.php?ref=$ref"
check "AC1 one mark" eq "$(marks "$ref")" "1"
check "AC9 nothing else changed" eq "$(others)" "$before"
page "$admin_jar" "$ref" done.html
check "AC1 reviewed by whom and when" \
    grep -qE 'Reviewed by [^<]+ on 20[0-9]{2}-[0-9]{2}-[0-9]{2} [0-9:]{8}\.' "$tmp/done.html"
check "AC1 the mark can be taken away" has "$tmp/done.html" 'value="Take the mark away"'
check "AC1 no button to mark" not has "$tmp/done.html" 'value="Mark as reviewed"'

# --- AC5: who sees it, and who may ---
page "$user_jar" "$ref" user.html
check "AC5 user: the panel" has "$tmp/user.html" 'data-c2pa-status='
check "AC5 user: nothing of marks" not grep -q 'c2pa-review\|c2pa-check-review\|Reviewed by' "$tmp/user.html"
answer="$(send_form done.html remove)"
check "AC2 back to the page" eq "$answer" "302 $rs_url/pages/view.php?ref=$ref"
check "AC2 the mark is gone" eq "$(marks "$ref")" "0"
page "$admin_jar" "$ref" open.html
check "AC2 the page is as before" has "$tmp/open.html" 'data-c2pa-review="open"'
state="$(shown "$tmp/open.html")"
token="$(form_token "$tmp/open.html")"
form=(-d "ref=$ref" -d "action=mark" -d "shown=$state")
user_token="$(rs_csrf "$user_jar" pages/home.php)"
check "AC5 setup: a token of the user" test -n "$user_token"
post "$user_jar" a1.html --data-urlencode "CSRFToken=$user_token" "${form[@]}" >/dev/null
check "AC5 user: refused" eq "$(marks "$ref")" "0"
post "$tmp/none.txt" a2.html --data-urlencode "CSRFToken=$token" "${form[@]}" >/dev/null
check "AC5 no session: refused" eq "$(marks "$ref")" "0"
check "AC5 no token: refused" eq "$(post "$admin_jar" a3.html "${form[@]}")" "400 "
check "AC5 no token: no mark" eq "$(marks "$ref")" "0"
curl -s -b "$admin_jar" -o "$tmp/a4.html" \
    "$rs_url/plugins/$plugin/pages/review.php?ref=$ref&action=mark&shown=$state"
check "AC5 GET: refused" eq "$(marks "$ref")" "0"
for bad in abc 0 -1 99999999 "$ref x"; do
    post "$admin_jar" a5.html --data-urlencode "CSRFToken=$token" --data-urlencode "ref=$bad" \
        -d "action=mark" -d "shown=$state" >/dev/null
    check "AC5 resource '$bad': refused" eq "$(marks "$ref")" "0"
    check "AC5 resource '$bad': no error shown" not grep -qE 'Fatal error|Warning:|Notice:' "$tmp/a5.html"
done
check "AC5 no mark of a resource that does not exist" eq "$(marks 99999999)" "0"
key="$(docker exec -u www-data "$rs_app" php -r '
    include "/var/www/html/include/boot.php";
    $userref = 1; $usergroup = 3; $userpermissions = ["a", "g", "s", "v", "x"];
    $k = substr(md5((string) mt_rand()), 0, 10);
    ps_query("INSERT INTO external_access_keys (resource, access_key, user, access, request_feedback, email, date)
        VALUES (?, ?, 1, 0, 0, ?, NOW())", ["i", (int) $argv[1], "s", $k, "s", "share@example.test"]);
    echo $k;' "$ref")"
curl -s -o "$tmp/shared.html" "$rs_url/pages/view.php?ref=$ref&k=$key"
check "AC5 share link: the resource" grep -q "ref=$ref\|RecordBox" "$tmp/shared.html"
check "AC5 share link: nothing of marks" not grep -q 'c2pa-review\|c2pa-check-review' "$tmp/shared.html"

# --- AC4: something changed after the page was shown ---
findings="$(rs_sql "SELECT findings FROM c2pa_check_privacy WHERE resource = $ref")"
rs_sql "UPDATE c2pa_check_privacy SET findings = '[{\"category\":\"contact\",\"where\":\"file\",\"item\":\"x\"}]'
    WHERE resource = $ref"
answer="$(send_form open.html mark)"
check "AC4 refused" eq "$(marks "$ref")" "0"
check "AC4 back to the page" eq "$answer" "302 $rs_url/pages/view.php?ref=$ref&c2pa_check_review=changed"
curl -s -b "$admin_jar" -o "$tmp/changed.html" "${answer#* }&language=en"
check "AC4 the page says so" has "$tmp/changed.html" 'This resource has changed since the page was shown. Look at it again.'
rs_sql "UPDATE c2pa_check_privacy SET findings = '${findings//\\/\\\\}' WHERE resource = $ref"

# --- AC3: something new after the review ---
send_form open.html mark >/dev/null
check "AC3 marked" eq "$(marks "$ref")" "1"
send "$images/D-signed-personal.jpg" "$ref"
page "$admin_jar" "$ref" same.html
check "AC3 the same file checked again: still reviewed" has "$tmp/same.html" 'data-c2pa-review="reviewed"'
send "$images/B-exif-personal.jpg" "$ref"
page "$admin_jar" "$ref" other.html
check "AC3 another file: needs review again" has "$tmp/other.html" 'data-c2pa-review="again"'
check "AC3 and says so" has "$tmp/other.html" 'Needs review again.'
check "AC3 the mark itself is left alone" eq "$(marks "$ref")" "1"
send_form other.html mark >/dev/null
page "$admin_jar" "$ref" marked.html
check "AC1 marked again" has "$tmp/marked.html" 'data-c2pa-review="reviewed"'
check "AC1 one mark, not two" eq "$(marks "$ref")" "1"

# --- AC6: the report and the CSV ---
collection="$(rs_api 'function=create_collection&param1=c2pa_test_review' | tr -dc '0-9')"
check "AC6 setup: a collection" test -n "$collection"
open="$(upload "$images/B-exif-personal.jpg")"
for r in "$ref" "$plain" "$open"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
done
at="$(rs_sql "SELECT reviewed_at FROM c2pa_check_review WHERE resource = $ref")"
# report <query> <the choice for expected()> [SQL condition]: the page and the CSV are what the database says
report() {
    curl -s -b "$admin_jar" -o "$tmp/report.html" "$report_url?$1&language=en"
    curl -s -b "$admin_jar" -o "$tmp/report.csv" "$report_url?$1&format=csv"
    python3 -I - "$(parse_page "$tmp/report.html")" "$(expected "${3:-}" "$2")" "$tmp/report.csv" <<'PY'
import sys, csv, json
got, exp = json.loads(sys.argv[1]), json.loads(sys.argv[2])
rows = exp["list"]
assert got["total"] == len(rows), (got["total"], len(rows))
assert got["rows"] == [r[:4] for r in rows[:1000]], "rows"
csv_rows = list(csv.reader(open(sys.argv[3], newline="")))
# SPEC-031's column last, tested by tests/integration/link-report.sh
assert csv_rows[0][-2:] == ["reviewed_at", "shares"] and [r[:7] for r in csv_rows[1:]] == rows, "CSV"
assert got["counts"]["checked"] == exp["checked"], "summary"
PY
}
those="r.ref IN ($ref, $plain, $open)"
in="collection=$collection"
check "AC6 library: to review, to begin with" report "" open
check "AC6 library: reviewed" report "review=reviewed" reviewed
check "AC6 library: all" report "review=all" all
check "AC6 collection: to review" report "$in" open "$those"
check "AC6 ... is the one without a mark" eq "$(sed 1d "$tmp/report.csv" | cut -d, -f1)" "$open"
check "AC6 ... counts" has "$tmp/report.html" '<strong data-c2pa-review-chosen="open">To review (1)</strong>'
check "AC6 ... the other choices keep the collection" has "$tmp/report.html" "?$in&amp;review=reviewed\">Reviewed (1)</a>"
check "AC6 collection: reviewed" report "$in&review=reviewed" reviewed "$those"
check "AC6 ... with the date, and not who" \
    grep -qE "^$ref,.*,$at,[a-z_ ]*"$'\r'"\$" "$tmp/report.csv" # SPEC-031's column last
check "AC6 collection: all" report "$in&review=all" all "$those"
check "AC6 collection: anything else is to review" report "$in&review=x" open "$those"
check "AC6 collection: a list is to review" report "$in&review[]=all" open "$those"
curl -s -b "$admin_jar" -o "$tmp/high.csv" "$report_url?$in&level=high&review=reviewed&format=csv"
check "AC6 with a level: the reviewed one is high" eq "$(sed 1d "$tmp/high.csv" | cut -d, -f1)" "$ref"
printf 'localhost\tFALSE\t/\tFALSE\t0\treview\tall\n' | cat "$admin_jar" - > "$tmp/cookie.txt"
curl -s -b "$tmp/cookie.txt" -o "$tmp/cookie.html" "$report_url?$in"
check "AC6 a cookie named review is not a choice" has "$tmp/cookie.html" 'data-c2pa-review-chosen="open"'

# --- AC8 ---
rs_sql "UPDATE c2pa_check_review SET reviewed_by = 99999999 WHERE resource = $ref"
page "$admin_jar" "$ref" former.html
check "AC8 a user who is gone" has "$tmp/former.html" 'Reviewed by a former user on'

for f in open open-nl plain "done" user same other marked former changed answer report; do
    check "$f page shows no error" \
        not grep -qE 'Sorry, an error has occurred|Fatal error|Warning:|Notice:' "$tmp/$f.html"
done
new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

# --- AC7: marks that cannot be read (ResourceSpace logs a failing query) ---
rs_sql "RENAME TABLE c2pa_check_review TO c2pa_test_aside_review"
page "$admin_jar" "$ref" unreadable.html
check "AC7 the panel without the marks" has "$tmp/unreadable.html" 'data-category="location"'
check "AC7 ... has no button" not has "$tmp/unreadable.html" 'data-c2pa-review'
curl -s -b "$admin_jar" -o "$tmp/report.html" "$report_url?$in&language=en"
curl -s -b "$admin_jar" -o "$tmp/report.csv" "$report_url?$in&format=csv"
check "AC7 the report says so" has "$tmp/report.html" 'It cannot be read which resources have been reviewed. All are shown.'
check "AC7 ... and lists everything" eq \
    "$(json_rows "$tmp/report.html")" "$ref $open"
check "AC7 the CSV too" eq "$(sed 1d "$tmp/report.csv" | cut -d, -f1 | tr '\n' ' ')" "$ref $open "
check "AC7 ... complete, with an empty column" eq "$(sed 1d "$tmp/report.csv" | awk -F, '$7 == ""' | wc -l | tr -d ' ')" "2"
check "AC7 a look adds no table" eq "$(rs_sql "SHOW TABLES LIKE 'c2pa_check_review'")" ""
put_table_back
check "AC7 the marks are back" eq "$(marks "$ref")" "1"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
