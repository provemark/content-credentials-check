#!/usr/bin/env bash
# SPEC-027 step 3 against the development ResourceSpace in docker/: the
# choice "clean", and the download of one original of a file to review as
# a checked copy, by a user and through a share link; blocked when no copy
# passes; nothing left behind.
#
# Usage: tests/integration/clean-download.sh
# Needs on the host: ImageMagick 7 and ExifTool (to make a TIFF of two pages
# and to read the copies).
# Leaves behind: five test resources. Restores the settings (profile
# General, unchanged downloads off, downloads off). The plugin ends
# deactivated.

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
setup_url="$rs_url/plugins/$plugin/pages/setup.php"
key="c2pa$(openssl rand -hex 3)"
collection=""
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "     got: '$1'"; return 1; }; }

# save <cookie-jar> <field=value>...: the setup form, with the token; prints the HTTP code
save() {
    local jar="$1" token args=(); shift
    token="$(rs_csrf "$jar" pages/home.php)"
    for field in "$@"; do args+=(--data-urlencode "$field"); done
    curl -s -b "$jar" -o "$tmp/saved.html" -w '%{http_code}' "$setup_url" "${args[@]}" \
        --data-urlencode "CSRFToken=$token"
}
stored() { rs_sql "SELECT IFNULL(config_json, '') FROM plugins WHERE name = '$plugin'"; }

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    rs_set_plugin "$admin_jar" activate "$plugin"
    save "$admin_jar" c2pa_check_profile=general c2pa_check_unchanged=off c2pa_check_guard=off >/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rs_sql "DELETE FROM external_access_keys WHERE access_key = '$key'"
    [ -n "$collection" ] && rs_api "function=delete_collection&param1=$collection" >/dev/null
    [ -n "$collection" ] && rs_sql "DELETE FROM user_collection WHERE collection = $collection"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
upload() {
    local ref
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -dc '0-9')"
    rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$1" -o /dev/null
    echo "$ref"
}
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }
pixels() { magick identify -format '%#' "$1" 2>/dev/null; }
# get <cookie-jar|-> <resource> <ext> [extra query]: "<HTTP code> original|copy|blocked-page|other";
# a copy is another file of the original's pixels, without the original's personal data and
# Content Credentials. The headers go to $tmp/headers.
get() {
    local jar=() code what
    [ "$1" != - ] && jar=(-b "$1")
    code="$(curl -s ${jar[@]+"${jar[@]}"} -D "$tmp/headers" -o "$tmp/got" -w '%{http_code}' \
        "$rs_url/pages/download.php?ref=$2&size=&ext=$3${4:-}")"
    if [ "$(sha "$tmp/got")" = "$(sha "$tmp/orig-$2")" ]; then what=original
    elif grep -q 'cannot be downloaded until an administrator has reviewed it' "$tmp/got"; then what=blocked-page
    elif [ -n "$(pixels "$tmp/got")" ] && [ "$(pixels "$tmp/got")" = "$(pixels "$tmp/orig-$2")" ] \
        && ! grep -aq -e 'Test Person' -e 'jumb' -e 'c2pa' "$tmp/got" \
        && [ -z "$(exiftool -s3 -GPSLatitude -Artist -SerialNumber "$tmp/got")" ]; then what=copy
    else what=other; fi
    echo "$code $what"
}
name() { tr -d '\r' < "$tmp/headers" | sed -nE 's/^[Cc]ontent-[Dd]isposition:.*filename="?([^";]*)"?.*/\1/p'; }
# what is left in ResourceSpace's temporary folder of copies and of ExifTool's own files
left() {
    docker exec "$rs_app" sh -c "ls /var/www/html/filestore/tmp | grep -cE '^c2pa_check_|_exiftool_tmp$'"
}
form_token() { tr '\n' ' ' < "$1" | sed -nE 's/.*pages\/review.php">[^>]*name="CSRFToken" value="([^"]*)".*/\1/p'; }
shown() { tr '\n' ' ' < "$1" | sed -nE 's/.*name="shown" value="([0-9a-f]{64})".*/\1/p'; }

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "0.1"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"

# a TIFF of two pages with a fictitious location and name: to review, but not one that can be cleaned
magick -size 64x48 'gradient:#2b5876-#4e4376' 'gradient:#4e4376-#2b5876' -compress none "$tmp/pages.tif"
exiftool -q -overwrite_original -GPSLatitude=52.4 -GPSLatitudeRef=N \
    '-Artist=Test Person (fictitious)' "$tmp/pages.tif"

r_high="$(upload "$images/D-signed-personal.jpg")"   # location: High; signed
r_clear="$(upload "$images/C-signed.jpg")"            # nothing
r_new="$(upload "$images/B-exif-personal.jpg")"       # its findings are taken away below
r_pages="$(upload "$tmp/pages.tif")"
# large enough that a download can be broken off part way
magick -size 3000x2000 -seed 1 plasma: -quality 95 "$tmp/big.jpg"
exiftool -q -overwrite_original -GPSLatitude=52.4 -GPSLatitudeRef=N "$tmp/big.jpg"
r_big="$(upload "$tmp/big.jpg")"
rs_sql "DELETE FROM c2pa_check_privacy WHERE resource = $r_new"
rs_sql "INSERT INTO external_access_keys (resource, access_key, user, usergroup, access, expires, date)
    VALUES ($r_high, '$key', 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
collection="$(rs_api 'function=create_collection&param1=c2pa_clean' | tr -dc '0-9')"
for r in "$r_high" "$r_clear"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
done
rs_sql "INSERT INTO user_collection (user, collection) SELECT ref, $collection FROM user WHERE username = 'c2pa_test_user'"
# ResourceSpace keeps the collections a user may open in a cache; SQL does not clear it
docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    clear_query_cache('collection_access' . $(rs_sql "SELECT ref FROM user WHERE username = 'c2pa_test_user'"));"
cp "$images/D-signed-personal.jpg" "$tmp/orig-$r_high"
cp "$images/C-signed.jpg" "$tmp/orig-$r_clear"
cp "$images/B-exif-personal.jpg" "$tmp/orig-$r_new"
cp "$tmp/pages.tif" "$tmp/orig-$r_pages"
cp "$tmp/big.jpg" "$tmp/orig-$r_big"
paths="$(docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    foreach ([[$r_high, 'jpg'], [$r_clear, 'jpg'], [$r_new, 'jpg'], [$r_pages, 'tif'], [$r_big, 'jpg']] as [\$r, \$e]) {
        echo get_resource_path(\$r, true, '', false, \$e), ' '; }")"
# shellcheck disable=SC2086 # several paths
store() { docker exec "$rs_app" sha256sum $paths | cut -d' ' -f1; }
store_before="$(store)"
left_before="$(left)"
pstatus() { rs_sql "SELECT IFNULL((SELECT status FROM c2pa_check_privacy WHERE resource = $1), 'none')"; }
check "precondition: the scans" eq \
    "$(pstatus "$r_high") $(pstatus "$r_clear") $(pstatus "$r_new") $(pstatus "$r_pages") $(pstatus "$r_big")" \
    "done done none done done"
check "precondition: the TIFF has two pages" eq "$(magick identify "$tmp/pages.tif" | wc -l | tr -d ' ')" "2"

# --- AC1: the setting ---
check "AC1 clean is saved" eq "$(save "$admin_jar" c2pa_check_guard=clean)" "200"
check "AC1 ... and stored, the others kept" eq "$(stored)" \
    '{"c2pa_check_profile":"general", "c2pa_check_unchanged":"off", "c2pa_check_guard":"clean"}'
check "AC1 the form shows it chosen" grep -q '<option value="clean" selected>Clean</option>' "$tmp/saved.html"
check "AC1 ... in Dutch" grep -q '<option value="clean" selected>Opschonen</option>' \
    <<< "$(curl -s -b "$admin_jar" "$setup_url?language=nl")"

# --- AC2: one original ---
check "AC2 administrator: the original" eq "$(get "$admin_jar" "$r_high" jpg)" "200 original"
admin_name="$(name)"
check "AC2 user: a checked copy" eq "$(get "$user_jar" "$r_high" jpg)" "200 copy"
check "AC2 ... under the original's file name" eq "$(name)" "$admin_name"
check "AC2 ... in which ExifTool finds no XMP, IPTC, GPS, maker note, thumbnail or manifest" eq \
    "$(exiftool -s -G1 -a -u "$tmp/got" | grep -cE '^\[(XMP[^]]*|IPTC|GPS|MakerNotes|Canon|Photoshop|IFD1|JUMBF|C2PA)\]')" "0"
check "AC2 ... also when shown in the page" eq "$(get "$user_jar" "$r_high" jpg "&noattach=true")" "200 copy"
check "AC2 share link made by an administrator: a copy" eq "$(get - "$r_high" jpg "&k=$key")" "200 copy"
code="$(curl -s -b "$user_jar" -o "$tmp/pre" -w '%{http_code}' "$rs_url/pages/download.php?ref=$r_high&size=pre&ext=jpg")"
check "AC2 user: another size is as with off" eq "$code $(file -b "$tmp/pre" | cut -d' ' -f1)" "200 JPEG"
check "AC2 user: a file that is clear" eq "$(get "$user_jar" "$r_clear" jpg)" "200 original"
save "$admin_jar" c2pa_check_unchanged=on >/dev/null
check "AC2 with SPEC-025's setting on as well: a copy" eq "$(get "$user_jar" "$r_high" jpg)" "200 copy"
save "$admin_jar" c2pa_check_unchanged=off >/dev/null

# --- AC4: when it fails ---
check "AC4 a TIFF of two pages: blocked, with the page" eq "$(get "$user_jar" "$r_pages" tif)" "403 blocked-page"
check "AC4 ... the administrator gets the original" eq "$(get "$admin_jar" "$r_pages" tif)" "200 original"
check "AC4 not yet checked: a copy" eq "$(get "$user_jar" "$r_new" jpg)" "200 copy"

# --- until step 4: a collection is as with block ---
token="$(rs_csrf "$user_jar" pages/home.php)"
curl -s -L -o "$tmp/c.zip" -b "$user_jar" "$rs_url/pages/collection_download.php" \
    --data-urlencode "CSRFToken=$token" -d "collection=$collection&submitted=yes&size=original"
check "a collection: the file to review is left out for now" eq \
    "$(unzip -Z1 "$tmp/c.zip" 2>/dev/null | grep -c "^RS${r_high}_")$(unzip -Z1 "$tmp/c.zip" 2>/dev/null | grep -c "^RS${r_clear}_")" "01"

# --- AC8: reviewed ---
curl -s -b "$admin_jar" -o "$tmp/marking.html" "$rs_url/pages/view.php?ref=$r_high"
curl -s -b "$admin_jar" -o /dev/null "$rs_url/plugins/$plugin/pages/review.php" \
    --data-urlencode "CSRFToken=$(form_token "$tmp/marking.html")" -d "ref=$r_high" -d "action=mark" \
    -d "shown=$(shown "$tmp/marking.html")"
check "AC8 precondition: marked" eq "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_review WHERE resource = $r_high")" "1"
check "AC8 reviewed: the user gets the original" eq "$(get "$user_jar" "$r_high" jpg)" "200 original"
rs_sql "UPDATE c2pa_check_review SET file_sha256 = REPEAT('0', 64) WHERE resource = $r_high"
check "AC8 a mark that no longer counts: the copy is back" eq "$(get "$user_jar" "$r_high" jpg)" "200 copy"
rs_sql "DELETE FROM c2pa_check_review WHERE resource = $r_high"

# --- AC6: nothing lasts ---
check "AC6 precondition: the large file is a copy as well" eq "$(get "$user_jar" "$r_big" jpg)" "200 copy"
# broken off: at most 50 kB a second, stopped after 1 second; then wait for PHP to notice
curl -s -o /dev/null --limit-rate 50k --max-time 1 -b "$user_jar" \
    "$rs_url/pages/download.php?ref=$r_big&size=&ext=jpg"
check "AC6 precondition: the download was broken off" eq "$?" "28"
sleep 10
check "AC6 no copy left in the temporary folder, also after a download broken off" eq "$(left)" "$left_before"
check "AC6 the originals in the filestore are the same" eq "$(store)" "$store_before"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
