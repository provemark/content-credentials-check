#!/usr/bin/env bash
# SPEC-023 against the development ResourceSpace in docker/: an
# administrator looks at the values found in a file; others cannot; nothing
# of it is kept.
#
# Usage: tests/integration/values.sh
# Leaves behind: three test resources, the test user "c2pa_test_user". The
# plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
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
not() { ! "$@"; }
has() { grep -qF -- "$2" "$1"; }

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    rs_sql "UPDATE user SET usergroup = 2 WHERE username = 'c2pa_test_user';
        DELETE FROM usergroup WHERE name = '$group_name'"
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
group_name='C2PA test administrators (fictitious)'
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
view() { # $1 jar, $2 resource, $3 file name, $4 language
    curl -s -b "$1" -o "$tmp/$3" "$rs_url/pages/view.php?ref=$2&language=${4:-en}"
}
form_token() {
    tr '\n' ' ' < "$1" | sed -nE 's/.*pages\/values.php"[^>]*>[^>]*name="CSRFToken" value="([^"]*)".*/\1/p'
}
values() { # $1 jar, $2 file for the answer, then curl arguments; prints the HTTP code
    local jar="$1" out="$2"; shift 2
    curl -s -b "$jar" -D "$tmp/headers" -o "$tmp/$out" -w '%{http_code}' \
        "$rs_url/plugins/$plugin/pages/values.php?language=en" "$@"
}
no_values() { not grep -qE 'TEST-BODY|TEST-LENS|Test Person|52 deg|52,24|c2pa-check-values"|Personal data in this file' "$1"; }
original() {
    docker exec -u www-data "$rs_app" php -r 'include "/var/www/html/include/boot.php";
        echo get_resource_path((int) $argv[1], true, "", false, "jpg");' "$1"
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"
ref="$(upload "$images/D-signed-personal.jpg")"
plain="$(upload "$images/C-signed.jpg")"
earlier="$(upload "$images/I-signed-ingredient.jpg")"
path="$(original "$ref")"

# --- AC1: the button and the page ---
view "$admin_jar" "$ref" view.html
view "$admin_jar" "$ref" view-nl.html nl
view "$admin_jar" "$plain" plain.html
check "AC1 the button" has "$tmp/view.html" '<input type="submit" value="Show the values">'
check "AC1 the button in Dutch" has "$tmp/view-nl.html" '<input type="submit" value="Waarden bekijken">'
check "AC1 no button when nothing was found" not has "$tmp/plain.html" 'pages/values.php'
check "AC8 the panel shows no value" not grep -q 'c2pa-check-values"' "$tmp/view.html"
token="$(form_token "$tmp/view.html")"
check "AC1 setup: the form has ResourceSpace's token" test -n "$token"

# what is there before: rows and files with a value in them, and the tables
kept() {
    # rows of the database with a value; the number of them per value
    docker exec "$rs_db" mariadb-dump --skip-extended-insert --skip-comments -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" \
        "$MYSQL_DATABASE" > "$tmp/dump.sql"
    local value
    for value in TEST-BODY-0001 TEST-LENS-0001 'Test Person (fictitious)' '52 deg 24' '52,24.0N'; do
        printf '%s: %s\n' "$value" "$(grep -cF -- "$value" "$tmp/dump.sql")"
    done
    docker exec "$rs_app" grep -rlE 'TEST-BODY-0001|TEST-LENS-0001|52 deg 24' \
        /tmp /var/tmp /var/log /var/www/html/filestore/tmp /var/lib/php 2>/dev/null | sort
}
tables() {
    rs_sql "CHECKSUM TABLE resource_node, resource_log, resource_dimensions, collection, collection_resource, plugins,
        usergroup, resource_type_field, node, c2pa_check_verification, c2pa_check_privacy, c2pa_check_review, resource"
    docker exec "$rs_app" sha256sum "$path"
}
kept > "$tmp/kept-before"
tables > "$tmp/tables-before"
check "AC6 setup: the dump was read" test -s "$tmp/dump.sql"

code="$(values "$admin_jar" values.html --data-urlencode "CSRFToken=$token" -d "ref=$ref")"
cp "$tmp/headers" "$tmp/values.headers"
curl -s -b "$admin_jar" -c "$tmp/cookies.txt" -o /dev/null --data-urlencode "CSRFToken=$token" -d "ref=$ref" \
    "$rs_url/plugins/$plugin/pages/values.php"
kept > "$tmp/kept-after"
tables > "$tmp/tables-after"
check "AC1 the page returns 200" eq "$code" "200"
for text in '<dt>IFD0:Artist</dt><dd><bdi>Test Person (fictitious)</bdi></dd>' \
    '<dt>ExifIFD:SerialNumber</dt><dd><bdi>TEST-BODY-0001</bdi></dd>' \
    '<dt>stds.exif/exifEX:BodySerialNumber</dt><dd><bdi>TEST-BODY-0001</bdi></dd>' \
    '<dt>stds.exif/exif:GPSLatitude</dt><dd><bdi>52,24.0N</bdi></dd>' \
    'Read from the file just now. Nothing on this page is kept.' "pages/view.php?ref=$ref\">Back to the resource"; do
    check "AC1 $text" has "$tmp/values.html" "$text"
done
check "AC9 north" has "$tmp/values.html" '<dt>GPS:GPSLatitude</dt><dd><bdi>52 deg 24&#039; 0.00&quot; North</bdi></dd>'
check "AC1 not what is not a finding" not has "$tmp/values.html" 'TestModel'
for text in 'has changed since' 'could not all be read' 'No personal data was found'; do
    check "AC4/AC7 not: $text" not has "$tmp/values.html" "$text"
done
values "$admin_jar" earlier.html --data-urlencode "CSRFToken=$token" -d "ref=$earlier" >/dev/null
check "AC1 the name of an earlier file" has "$tmp/earlier.html" '<bdi>portrait-test-person-fictitious.jpg</bdi>'
check "AC2 an embedded image is only said to be there" has "$tmp/earlier.html" 'Present; not shown here.'
values "$admin_jar" none.html --data-urlencode "CSRFToken=$token" -d "ref=$plain" >/dev/null
check "AC7 a file without any" has "$tmp/none.html" 'No personal data was found in this file.'

# --- AC6, AC8 ---
check "AC6 the database and the files hold no more values than before" cmp -s "$tmp/kept-before" "$tmp/kept-after"
check "AC6 the count finds values (the test itself)" grep -q '^Test Person (fictitious): [1-9]' "$tmp/kept-before"
check "AC6 no-store" grep -qi '^cache-control:.*no-store' "$tmp/values.headers"
check "AC6 no value in a cookie" not grep -qE 'TEST-BODY|Test%20Person|Test Person' "$tmp/cookies.txt"
check "AC6 no value in a header" not grep -qE 'TEST-BODY|Test Person' "$tmp/values.headers"
check "AC8 nothing else changed" cmp -s "$tmp/tables-before" "$tmp/tables-after"

# --- AC5 ---
code="$(values "$admin_jar" a1.html -d "ref=$ref")"
check "AC5 no token: refused" eq "$code" "400"
curl -s -b "$admin_jar" -o "$tmp/a2.html" "$rs_url/plugins/$plugin/pages/values.php?ref=$ref"
check "AC5 GET: permission denied" has "$tmp/a2.html" 'Permission denied'
user_token="$(rs_csrf "$user_jar" pages/home.php)"
check "AC5 setup: a token of the user" test -n "$user_token"
values "$user_jar" a3.html --data-urlencode "CSRFToken=$user_token" -d "ref=$ref" >/dev/null
view "$user_jar" "$ref" user.html
check "AC5 user: no button" not has "$tmp/user.html" 'values.php'
check "AC5 user: the panel" has "$tmp/user.html" 'data-c2pa-status='
values "$tmp/none.txt" a4.html --data-urlencode "CSRFToken=$token" -d "ref=$ref" >/dev/null
# an administrator with restricted access: permission a, not g
rs_sql "INSERT INTO usergroup (name, permissions) VALUES ('$group_name', 's,a,f*')"
rs_sql "UPDATE user SET usergroup = (SELECT ref FROM usergroup WHERE name = '$group_name') WHERE username = 'c2pa_test_user'"
view "$user_jar" "$ref" restricted.html
check "AC5 restricted access: sees the findings" has "$tmp/restricted.html" 'data-category="location"'
check "AC5 restricted access: no button" not has "$tmp/restricted.html" 'values.php'
values "$user_jar" a5.html --data-urlencode "CSRFToken=$user_token" -d "ref=$ref" >/dev/null
check "AC5 restricted access: permission denied" has "$tmp/a5.html" 'Permission denied'
i=5
for bad in abc 0 -1 99999999 "$ref x"; do
    i=$((i + 1))
    values "$admin_jar" "a$i.html" --data-urlencode "CSRFToken=$token" --data-urlencode "ref=$bad" >/dev/null
    check "AC5 resource '$bad': permission denied" has "$tmp/a$i.html" 'Permission denied'
done
for f in "$tmp"/a?.html "$tmp"/a1?.html; do
    check "AC5 no value in $(basename "$f")" no_values "$f"
done

# --- AC4, AC7 ---
docker exec "$rs_app" cp -p "$path" /tmp/c2pa_test_original.jpg
docker exec -i "$rs_app" sh -c "cat > '$path'" < "$images/B-exif-personal.jpg"
values "$admin_jar" changed.html --data-urlencode "CSRFToken=$token" -d "ref=$ref" >/dev/null
check "AC4 the file has changed" has "$tmp/changed.html" 'The file has changed since the last check.'
check "AC4 the values of the file as it is now" not has "$tmp/changed.html" 'stds.exif'
docker exec "$rs_app" mv "$path" "$path.aside"
values "$admin_jar" missing.html --data-urlencode "CSRFToken=$token" -d "ref=$ref" >/dev/null
check "AC7 the file is missing" has "$tmp/missing.html" 'The values could not all be read.'
check "AC7 ... and not that nothing was found" not has "$tmp/missing.html" 'No personal data was found'
docker exec "$rs_app" mv "$path.aside" "$path"
docker exec "$rs_app" cp -p /tmp/c2pa_test_original.jpg "$path"
docker exec "$rs_app" rm /tmp/c2pa_test_original.jpg
tables > "$tmp/tables-end"
check "AC8 the file is as it was" eq "$(tail -1 "$tmp/tables-end")" "$(tail -1 "$tmp/tables-before")"

for f in view view-nl plain values earlier none changed missing user restricted; do
    check "$f page shows no error" \
        not grep -qE 'Sorry, an error has occurred|Fatal error|Warning:|Notice:' "$tmp/$f.html"
done
new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
