#!/usr/bin/env bash
# SPEC-027 steps 3 to 5 against the development ResourceSpace in docker/:
# the choice "clean", and the download of one original of a file to review
# as a checked copy, by a user and through a share link; blocked when no
# copy passes; a collection's zip with checked copies, also shared and made
# by an offline job; what the resource page and the setup page say;
# nothing left behind.
#
# Usage: tests/integration/clean-download.sh
# Needs on the host: ImageMagick 7 and ExifTool (to make a TIFF of two pages
# and to read the copies).
# Offline jobs are switched on, and the field "Named person(s)" made writable, for a moment (AC5).
# Leaves behind: six test resources. Restores the settings (profile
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
ckey="c2pa$(openssl rand -hex 3)"
persons_read_only="$(rs_sql "SELECT read_only FROM resource_type_field WHERE ref = 29")"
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
    rs_sql "DELETE FROM user_preferences WHERE user IS NULL AND usergroup IS NULL AND parameter = 'offline_job_queue'"
    clear_cache preferences
    rs_sql "UPDATE resource_type_field SET read_only = $persons_read_only WHERE ref = 29"
    rs_sql "DELETE FROM external_access_keys WHERE access_key IN ('$key', '$ckey')"
    [ -n "$collection" ] && rs_api "function=delete_collection&param1=$collection" >/dev/null
    [ -n "$collection" ] && rs_sql "DELETE FROM user_collection WHERE collection = $collection"
    rm -rf "$tmp"
}
trap cleanup EXIT

# clear_cache <name>: one of ResourceSpace's query caches, which SQL here does not clear
clear_cache() {
    docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php'; clear_query_cache('$1');"
}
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
# is_copy <file> <resource>: another file of the original's pixels, without the original's personal
# data and Content Credentials, and without anything ResourceSpace writes (XMP, IPTC)
is_copy() {
    [ -n "$(pixels "$1")" ] && [ "$(pixels "$1")" = "$(pixels "$tmp/orig-$2")" ] \
        && ! grep -aq -e 'Test Person' -e 'jumb' -e 'c2pa' "$1" \
        && [ -z "$(exiftool -s3 -GPSLatitude -Artist -SerialNumber "$1")" ] \
        && [ "$(exiftool -s -G1 -a -u "$1" | grep -cE '^\[(XMP[^]]*|IPTC|GPS|MakerNotes|Canon|Photoshop|IFD1|JUMBF|C2PA)\]')" = 0 ]
}
# get <cookie-jar|-> <resource> <ext> [extra query]: "<HTTP code> original|copy|blocked-page|other".
# The headers go to $tmp/headers.
get() {
    local jar=() code what
    [ "$1" != - ] && jar=(-b "$1")
    code="$(curl -s ${jar[@]+"${jar[@]}"} -D "$tmp/headers" -o "$tmp/got" -w '%{http_code}' \
        "$rs_url/pages/download.php?ref=$2&size=&ext=$3${4:-}")"
    if [ "$(sha "$tmp/got")" = "$(sha "$tmp/orig-$2")" ]; then what=original
    elif grep -q 'cannot be downloaded until it has been reviewed' "$tmp/got"; then what=blocked-page
    elif is_copy "$tmp/got" "$2"; then what=copy
    else what=other; fi
    echo "$code $what"
}
name() { tr -d '\r' < "$tmp/headers" | sed -nE 's/^[Cc]ontent-[Dd]isposition:.*filename="?([^";]*)"?.*/\1/p'; }
# what is left in ResourceSpace's temporary folder of copies and of ExifTool's own files
left() {
    docker exec "$rs_app" sh -c "ls /var/www/html/filestore/tmp | grep -cE '^c2pa_check_|_exiftool_tmp$'"
}
# zipped <cookie-jar|-> [k] [size]: a collection's zip, with ResourceSpace asked to write its fields
# into the files; prints what it holds, as in_zip
zipped() {
    local args=() url="$rs_url/pages/collection_download.php"
    if [ "$1" = - ]; then
        url="$url?collection=$collection&k=$2"; args=(-c "$tmp/k.txt" -b "$tmp/k.txt" -d "k=$2")
    else
        args=(-b "$1" --data-urlencode "CSRFToken=$(rs_csrf "$1" pages/home.php)")
    fi
    curl -s -L -o "$tmp/c.zip" "$url" "${args[@]}" \
        -d "collection=$collection&submitted=yes&size=${3:-original}&write_metadata_on_download=yes"
    in_zip
}
# in_zip: what $tmp/c.zip holds of r_high, r_clear, r_pages and r_gif, each as none, original,
# copy, written (with ResourceSpace's fields in it) or other; "no zip" when it is none
in_zip() {
    rm -rf "$tmp/x"; mkdir "$tmp/x"
    unzip -qo "$tmp/c.zip" -d "$tmp/x" 2>/dev/null || { echo "no zip"; return; }
    echo "$(entry "$r_high") $(entry "$r_clear") $(entry "$r_pages") $(entry "$r_gif")"
}
entry() {
    local file
    file="$(find "$tmp/x" -type f -name "RS${1}_*" | head -1)"
    if [ -z "$file" ]; then echo none
    elif [ "$(sha "$file")" = "$(sha "$tmp/orig-$1")" ]; then echo original
    elif is_copy "$file" "$1"; then echo copy
    elif grep -aq c2pa-field-marker "$file"; then echo written
    else echo other; fi
}
# counted <cookie-jar|-> [k]: what the page of the collection's download says: "<copies> <left out>"
counted() {
    local jar=() url="$rs_url/pages/collection_download.php?collection=$collection"
    if [ "$1" = - ]; then url="$url&k=$2"; else jar=(-b "$1"); fi
    curl -s ${jar[@]+"${jar[@]}"} -o "$tmp/cpage.html" "$url"
    echo "$(attribute cleaned) $(attribute left-out)"
}
attribute() { grep -oE "data-c2pa-$1=\"[0-9]+\"" "$tmp/cpage.html" | sed -E 's/.*="(.*)"/\1/' | grep . || echo none; }
# warning <cookie-jar|-> <resource> [extra query]: the line above the download options of the
# resource page: copy, to-review, not-checked, none, or no-page
warning() {
    local jar=()
    [ "$1" != - ] && jar=(-b "$1")
    curl -s ${jar[@]+"${jar[@]}"} -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$2${3:-}"
    grep -q 'id="RecordDownloadTabContainer"' "$tmp/view.html" || { echo no-page; return; }
    grep -oE 'data-c2pa-download-warning="[a-z-]+"' "$tmp/view.html" | sed -E 's/.*="(.*)"/\1/' | grep . || echo none
}
# before the download options
first() {
    python3 -I -c 'import sys; h = open(sys.argv[1]).read()
w, o = h.find("data-c2pa-download-warning"), h.find("id=\"RecordDownloadTabContainer\"")
sys.exit(0 if 0 <= w < o else 1)' "$tmp/view.html"
}
form_token() { tr '\n' ' ' < "$1" | sed -nE 's/.*pages\/review.php">[^>]*name="CSRFToken" value="([^"]*)".*/\1/p'; }
shown() { tr '\n' ' ' < "$1" | sed -nE 's/.*name="shown" value="([0-9a-f]{64})".*/\1/p'; }

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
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
# a format that cannot be cleaned; not yet checked, so to review
magick -size 32x24 'gradient:#2b5876-#4e4376' "$tmp/other.gif"
r_gif="$(upload "$tmp/other.gif")"
rs_sql "DELETE FROM c2pa_check_privacy WHERE resource IN ($r_new, $r_gif)"
# a marker in a field that ResourceSpace writes into a file of a collection when asked (XMP:PersonInImage)
for r in "$r_high" "$r_clear" "$r_pages" "$r_gif"; do
    rs_api "function=update_field&param1=$r&param2=29&param3=c2pa-field-marker" >/dev/null
done
rs_sql "INSERT INTO external_access_keys (resource, access_key, user, usergroup, access, expires, date)
    VALUES ($r_high, '$key', 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
collection="$(rs_api 'function=create_collection&param1=c2pa_clean' | tr -dc '0-9')"
for r in "$r_high" "$r_clear" "$r_pages" "$r_gif"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
    rs_sql "INSERT INTO external_access_keys (resource, access_key, collection, user, usergroup, access, expires, date)
        VALUES ($r, '$ckey', $collection, 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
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
cp "$tmp/other.gif" "$tmp/orig-$r_gif"
paths="$(docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    foreach ([[$r_high, 'jpg'], [$r_clear, 'jpg'], [$r_new, 'jpg'], [$r_pages, 'tif'], [$r_big, 'jpg']] as [\$r, \$e]) {
        echo get_resource_path(\$r, true, '', false, \$e), ' '; }")"
# shellcheck disable=SC2086 # several paths
store() { docker exec "$rs_app" sha256sum $paths | cut -d' ' -f1; }
store_before="$(store)"
left_before="$(left)"
pstatus() { rs_sql "SELECT IFNULL((SELECT status FROM c2pa_check_privacy WHERE resource = $1), 'none')"; }
check "precondition: the scans" eq \
    "$(pstatus "$r_high") $(pstatus "$r_clear") $(pstatus "$r_new") $(pstatus "$r_pages") $(pstatus "$r_big") $(pstatus "$r_gif")" \
    "done done none done done none"
check "precondition: the TIFF has two pages" eq "$(magick identify "$tmp/pages.tif" | wc -l | tr -d ' ')" "2"

# --- AC1: the setting ---
check "AC1 clean is saved" eq "$(save "$admin_jar" c2pa_check_guard=clean)" "200"
check "AC1 ... and stored, the others kept" eq "$(stored)" \
    '{"c2pa_check_profile":"general", "c2pa_check_unchanged":"off", "c2pa_check_guard":"clean", "c2pa_check_link":"off"}'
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

# --- AC7: what the user and the administrator read ---
copy_en='This file is downloaded as a copy without personal data in its metadata and without Content Credentials.'
check "AC7 user: the resource page says the original is a copy" eq "$(warning "$user_jar" "$r_high")" "copy"
check "AC7 ... in those words, before the download options" grep -qF "$copy_en" "$tmp/view.html"
check "AC7 ... before the download options" first
check "AC7 ... in Dutch" grep -qF \
    'Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata en zonder Content Credentials.' \
    <<< "$(curl -s -b "$user_jar" "$rs_url/pages/view.php?ref=$r_high&language=nl")"
check "AC7 share link made by an administrator: the same" eq "$(warning - "$r_high" "&k=$key")" "copy"
check "AC7 user: a file not yet checked, the same" eq "$(warning "$user_jar" "$r_new")" "copy"
check "AC7 user: a format that cannot be cleaned, the warning of block" eq "$(warning "$user_jar" "$r_gif")" "not-checked"
check "AC7 user: a file that is clear, nothing" eq "$(warning "$user_jar" "$r_clear")" "none"
check "AC7 administrator: the warning of block" eq "$(warning "$admin_jar" "$r_high")" "to-review"
# as HTML: the apostrophe escaped
clean_en="With Clean, JPEG, PNG, WebP and TIFF files of one page are downloaded as a copy without metadata and \
without Content Credentials; other files are blocked, and so is a file whose copy does not pass the plugin&#039;s \
check. Personal data in the image itself stays."
curl -s -b "$admin_jar" -o "$tmp/setup.html" "$setup_url"
check "AC7 the setup page says what clean does" grep -qF "<p data-c2pa-guard-clean>$clean_en</p>" "$tmp/setup.html"
check "AC7 ... and names the ways not stopped" grep -q 'data-c2pa-guard-gaps' "$tmp/setup.html"
check "AC7 ... in Dutch" grep -qF '<p data-c2pa-guard-clean>Met Opschonen worden JPEG-, PNG-, WebP- en TIFF-bestanden' \
    <<< "$(curl -s -b "$admin_jar" "$setup_url?language=nl")"

# --- AC4: when it fails ---
check "AC4 a TIFF of two pages: blocked, with the page" eq "$(get "$user_jar" "$r_pages" tif)" "403 blocked-page"
check "AC4 ... the administrator gets the original" eq "$(get "$admin_jar" "$r_pages" tif)" "200 original"
check "AC4 not yet checked: a copy" eq "$(get "$user_jar" "$r_new" jpg)" "200 copy"

# --- AC5: a collection ---
# ResourceSpace writes no field into a file while each is read-only, as all are here: one is not, for now
rs_sql "UPDATE resource_type_field SET read_only = 0 WHERE ref = 29"
# the TIFF of two pages is counted as a copy: that it fails the check is only known when the zip is made
check "AC5 user: the page counts the copies and the files left out" eq "$(counted "$user_jar")" "2 1"
check "AC5 ... in those words" grep -q \
    'Files downloaded as a copy without personal data in their metadata: 2.' "$tmp/cpage.html"
check "AC5 ... in Dutch" grep -q 'Bestanden die worden gedownload als kopie zonder persoonsgegevens in de metadata: 2.' \
    <<< "$(curl -s -b "$user_jar" "$rs_url/pages/collection_download.php?collection=$collection&language=nl")"
check "AC5 user: the zip holds a checked copy, the others as without this spec" eq \
    "$(zipped "$user_jar")" "copy written none none"
# r_high and r_clear have no size scr, r_pages has; r_clear's original takes its place
check "AC5 user: another size of a file to review is left out, as with block; no copy takes its place" eq \
    "$(zipped "$user_jar" "" "scr&use_original=yes")" "none written none none"
check "AC5 shared collection: the page" eq "$(counted - "$ckey")" "2 1"
check "AC5 shared collection: the zip" eq "$(zipped - "$ckey")" "copy written none none"
check "AC5 administrator: no line" eq "$(counted "$admin_jar")" "none none"
check "AC5 administrator: every file, as without this spec" eq "$(zipped "$admin_jar")" \
    "written written written written"
# An offline job makes the zip, with the user's rights; the user fetches it later. Switched on as
# ResourceSpace's system configuration page does, for this section only.
rs_sql "INSERT INTO user_preferences (user, usergroup, parameter, value) VALUES (NULL, NULL, 'offline_job_queue', '1')"
clear_cache preferences
messages="$(rs_sql "SELECT IFNULL(MAX(ref), 0) FROM message")"
curl -s -L -o /dev/null -b "$user_jar" "$rs_url/pages/collection_download.php" \
    --data-urlencode "CSRFToken=$(rs_csrf "$user_jar" pages/home.php)" \
    -d "collection=$collection&submitted=yes&size=original&write_metadata_on_download=yes"
docker exec -u www-data "$rs_app" php /var/www/html/pages/tools/offline_jobs.php >/dev/null 2>&1
url="$(rs_sql "SELECT m.url FROM message m JOIN user_message um ON um.message = m.ref
    JOIN user u ON u.ref = um.user WHERE u.username = 'c2pa_test_user' AND m.ref > $messages
    AND m.url LIKE '%userfile=%' ORDER BY m.ref DESC LIMIT 1")"
check "AC5 offline job: the job made the zip" test -n "$url"
code="$(curl -s -b "$user_jar" -o "$tmp/c.zip" -w '%{http_code}' "$rs_url$url")"
check "AC5 offline job: the zip holds a checked copy" eq "$code $(in_zip)" "200 copy written none none"
rs_sql "DELETE FROM user_preferences WHERE user IS NULL AND usergroup IS NULL AND parameter = 'offline_job_queue'"
clear_cache preferences
rs_sql "UPDATE resource_type_field SET read_only = $persons_read_only WHERE ref = 29"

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
