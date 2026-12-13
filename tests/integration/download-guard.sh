#!/usr/bin/env bash
# SPEC-026 steps 2 to 4 against the development ResourceSpace in docker/:
# the setting; the warning above the download options of a file with
# personal data of level High that nobody has reviewed; blocking the
# download of its original, and leaving it out of a collection; what the
# setup page says.
#
# One table of the plugin is renamed for a moment (AC7), and offline jobs are
# switched on for a moment (AC5).
#
# Usage: tests/integration/download-guard.sh
# Leaves behind: four test resources. Restores the table and the settings
# (profile General, unchanged downloads off, warning off). The plugin ends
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
collection=""
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "     got: '$1'"; return 1; }; }
not() { ! "$@"; }

# save <cookie-jar> <field=value>...: the setup form, with the token; prints the HTTP code
save() {
    local jar="$1" token args=(); shift
    token="$(rs_csrf "$jar" pages/home.php)"
    for field in "$@"; do args+=(--data-urlencode "$field"); done
    curl -s -b "$jar" -o "$tmp/saved.html" -w '%{http_code}' "$setup_url" "${args[@]}" \
        --data-urlencode "CSRFToken=$token"
}
stored() { rs_sql "SELECT IFNULL(config_json, '') FROM plugins WHERE name = '$plugin'"; }
away() { [ -n "$(rs_sql "SHOW TABLES LIKE 'c2pa_check_privacy_away'")" ]; }

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    if away; then rs_sql "RENAME TABLE c2pa_check_privacy_away TO c2pa_check_privacy"; fi
    rs_set_plugin "$admin_jar" activate "$plugin"
    save "$admin_jar" c2pa_check_profile=general c2pa_check_unchanged=off c2pa_check_guard=off >/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rs_sql "DELETE FROM user_preferences WHERE user IS NULL AND usergroup IS NULL AND parameter = 'offline_job_queue'"
    clear_cache preferences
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
# warning <cookie-jar|-> <resource> [extra query]: to-review, not-checked, none, or no-page
warning() {
    local jar=()
    [ "$1" != - ] && jar=(-b "$1")
    curl -s ${jar[@]+"${jar[@]}"} -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$2${3:-}"
    grep -q 'id="RecordDownloadTabContainer"' "$tmp/view.html" || { echo no-page; return; }
    grep -oE 'data-c2pa-download-warning="[a-z-]+"' "$tmp/view.html" | sed -E 's/.*="(.*)"/\1/' | grep . || echo none
}
says() { grep -qF "$1" "$tmp/view.html"; }
# before the download options
first() {
    python3 -I -c 'import sys; h = open(sys.argv[1]).read()
w, o = h.find("data-c2pa-download-warning"), h.find("id=\"RecordDownloadTabContainer\"")
sys.exit(0 if 0 <= w < o else 1)' "$tmp/view.html"
}
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }
# get <cookie-jar|-> <resource> [extra query]: "<HTTP code> original|blocked-page|other"
get() {
    local jar=() code what
    [ "$1" != - ] && jar=(-b "$1")
    code="$(curl -s ${jar[@]+"${jar[@]}"} -o "$tmp/got" -w '%{http_code}' \
        "$rs_url/pages/download.php?ref=$2&size=&ext=jpg${3:-}")"
    if [ "$(sha "$tmp/got")" = "$(sha "$tmp/orig-$2")" ]; then what=original
    elif grep -q 'cannot be downloaded until an administrator has reviewed it' "$tmp/got"; then what=blocked-page
    else what=other; fi
    echo "$code $what"
}
# zipped <cookie-jar|-> [k]: the resources in a collection's zip, as high, note, clear, new; "no zip" otherwise
zipped() {
    local args=() url="$rs_url/pages/collection_download.php"
    if [ "$1" = - ]; then
        url="$url?collection=$collection&k=$2"; args=(-c "$tmp/k.txt" -b "$tmp/k.txt" -d "k=$2")
    else
        args=(-b "$1" --data-urlencode "CSRFToken=$(rs_csrf "$1" pages/home.php)")
    fi
    curl -s -L -o "$tmp/c.zip" "$url" "${args[@]}" -d "collection=$collection&submitted=yes&size=original"
    in_zip
}
# in_zip: the resources in $tmp/c.zip, as zipped prints them
in_zip() {
    local r out=""
    rm -rf "$tmp/x"; mkdir "$tmp/x"
    unzip -qo "$tmp/c.zip" -d "$tmp/x" 2>/dev/null || { echo "no zip"; return; }
    for r in "$r_high" "$r_note" "$r_clear" "$r_new"; do
        if [ -n "$(find "$tmp/x" -type f -name "RS${r}_*")" ]; then out="$out $r"; fi
    done
    out="${out// $r_high/ high}"; out="${out// $r_note/ note}"; out="${out// $r_clear/ clear}"; out="${out// $r_new/ new}"
    echo "${out# }"
}
# left_out <cookie-jar|-> [k]: what the page of the collection's download says: a number, unknown or none
left_out() {
    local jar=() url="$rs_url/pages/collection_download.php?collection=$collection"
    if [ "$1" = - ]; then url="$url&k=$2"; else jar=(-b "$1"); fi
    curl -s ${jar[@]+"${jar[@]}"} -o "$tmp/cpage.html" "$url"
    grep -oE 'data-c2pa-left-out="[a-z0-9]+"' "$tmp/cpage.html" | sed -E 's/.*="(.*)"/\1/' | grep . || echo none
}
form_token() { tr '\n' ' ' < "$1" | sed -nE 's/.*pages\/review.php">[^>]*name="CSRFToken" value="([^"]*)".*/\1/p'; }
shown() { tr '\n' ' ' < "$1" | sed -nE 's/.*name="shown" value="([0-9a-f]{64})".*/\1/p'; }

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "0.1"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"

r_high="$(upload "$images/D-signed-personal.jpg")"   # location: High in both profiles
r_note="$(upload "$images/H-maker-note.jpg")"        # maker note: Low in General, High in Source protection
r_clear="$(upload "$images/C-signed.jpg")"            # nothing
r_new="$(upload "$images/B-exif-personal.jpg")"       # its findings are taken away below
rs_sql "DELETE FROM c2pa_check_privacy WHERE resource = $r_new"
rs_sql "INSERT INTO external_access_keys (resource, access_key, user, usergroup, access, expires, date)
    VALUES ($r_high, '$key', 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
collection="$(rs_api 'function=create_collection&param1=c2pa_guard' | tr -dc '0-9')"
for r in "$r_high" "$r_note" "$r_clear" "$r_new"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
    rs_sql "INSERT INTO external_access_keys (resource, access_key, collection, user, usergroup, access, expires, date)
        VALUES ($r, '$ckey', $collection, 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
done
rs_sql "INSERT INTO user_collection (user, collection) SELECT ref, $collection FROM user WHERE username = 'c2pa_test_user'"
# ResourceSpace keeps the collections a user may open in a cache for 30 minutes ('collection_access'
# and the user) and clears it when its own functions share a collection; SQL did here.
docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    clear_query_cache('collection_access' . $(rs_sql "SELECT ref FROM user WHERE username = 'c2pa_test_user'"));"
cp "$images/D-signed-personal.jpg" "$tmp/orig-$r_high"
cp "$images/H-maker-note.jpg" "$tmp/orig-$r_note"
cp "$images/C-signed.jpg" "$tmp/orig-$r_clear"
cp "$images/B-exif-personal.jpg" "$tmp/orig-$r_new"
paths="$(docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    foreach ([$r_high, $r_note, $r_clear, $r_new] as \$r) { echo get_resource_path(\$r, true, '', false, 'jpg'), ' '; }")"
# shellcheck disable=SC2086 # several paths
store() { docker exec "$rs_app" sha256sum $paths | cut -d' ' -f1; }
store_before="$(store)"
pstatus() { rs_sql "SELECT IFNULL((SELECT status FROM c2pa_check_privacy WHERE resource = $1), 'none')"; }
check "precondition: the scans" eq "$(pstatus "$r_high") $(pstatus "$r_note") $(pstatus "$r_clear") $(pstatus "$r_new")" \
    "done done done none"

# --- AC1: the setting ---
save "$admin_jar" c2pa_check_profile=general c2pa_check_unchanged=on c2pa_check_guard=off >/dev/null
check "AC1 saved as warn: 200" eq "$(save "$admin_jar" c2pa_check_guard=warn)" "200"
check "AC1 warn is chosen" grep -q '<option value="warn" selected>' "$tmp/saved.html"
check "AC1 stored as warn" grep -qE '"c2pa_check_guard" *: *"warn"' <<< "$(stored)"
check "AC1 ... with the other settings kept" grep -qE '"c2pa_check_unchanged" *: *"on"' <<< "$(stored)"
save "$admin_jar" c2pa_check_unchanged=off >/dev/null
check "AC1 saving another setting keeps it" grep -qE '"c2pa_check_guard" *: *"warn"' <<< "$(stored)"
before="$(stored)"
save "$user_jar" c2pa_check_guard=off >/dev/null
check "AC1 a user cannot save" eq "$(stored)" "$before"
curl -s -b "$admin_jar" -o /dev/null "$setup_url" -d c2pa_check_guard=off
check "AC1 nor without the token" eq "$(stored)" "$before"
curl -s -b "$admin_jar" -o /dev/null "$setup_url?c2pa_check_guard=off"
check "AC1 nor with a GET" eq "$(stored)" "$before"
save "$admin_jar" c2pa_check_guard=nonsense >/dev/null
check "AC1 nor something that is not a choice" eq "$(stored)" "$before"
curl -s -b "$admin_jar" -o "$tmp/setup.html" "$setup_url?language=nl"
check "AC1 in Dutch" grep -q '<option value="warn" selected>Waarschuwen</option>' "$tmp/setup.html"

# --- AC9: what the administrator reads ---
gaps='<p data-c2pa-guard-gaps>These ways to a file are not stopped: '
first='<p data-c2pa-downloads-unchanged-first>Files with intact Content Credentials are downloaded unchanged'
save "$admin_jar" c2pa_check_guard=warn c2pa_check_unchanged=off >/dev/null
check "AC9 warn: the ways not stopped" grep -qF "$gaps" "$tmp/saved.html"
check "AC9 unchanged downloads off: no line in the section" not grep -qF "$first" "$tmp/saved.html"
save "$admin_jar" c2pa_check_guard=block c2pa_check_unchanged=on >/dev/null
check "AC9 block: the ways not stopped" grep -qF "$gaps" "$tmp/saved.html"
check "AC9 unchanged downloads on: the line in the section" \
    grep -qF '<h2>Downloads and Content Credentials</h2>'"$first" "$tmp/saved.html"
curl -s -b "$admin_jar" -o "$tmp/setup.html" "$setup_url?language=nl"
check "AC9 in Dutch: the ways not stopped" grep -qF '<p data-c2pa-guard-gaps>Deze wegen naar een bestand' "$tmp/setup.html"
check "AC9 in Dutch: the line in the section" \
    grep -qF '<p data-c2pa-downloads-unchanged-first>Bestanden met geldige Content Credentials' "$tmp/setup.html"
save "$admin_jar" c2pa_check_guard=off c2pa_check_unchanged=off >/dev/null
check "AC9 off: neither" not grep -qE 'data-c2pa-(guard-gaps|downloads-unchanged-first)' "$tmp/saved.html"

# --- AC2: off ---
save "$admin_jar" c2pa_check_guard=off >/dev/null
check "AC2 off: no warning for an administrator" eq "$(warning "$admin_jar" "$r_high")" "none"
check "AC2 off: none for a user" eq "$(warning "$user_jar" "$r_high")" "none"
check "AC2 off: none with a share link" eq "$(warning - "$r_high" "&k=$key")" "none"
check "AC2 off: none when not checked" eq "$(warning "$admin_jar" "$r_new")" "none"

# --- AC3: warn ---
save "$admin_jar" c2pa_check_guard=warn >/dev/null
check "AC3 administrator: to review" eq "$(warning "$admin_jar" "$r_high")" "to-review"
check "AC3 ... before the download options" first
check "AC3 ... says it has not been reviewed" \
    says 'This file contains personal data of level High and has not been reviewed.'
check "AC3 user: to review" eq "$(warning "$user_jar" "$r_high")" "to-review"
check "AC3 ... says only that it may hold personal data" \
    says 'This file may contain personal data. Check what is in it before you share it.'
check "AC3 ... not the level" not says 'level High'
check "AC3 share link made by an administrator: to review" eq "$(warning - "$r_high" "&k=$key")" "to-review"
check "AC3 ... read as a user" says 'This file may contain personal data.'
check "AC3 ... not as an administrator" not says 'has not been reviewed'
check "AC3 Dutch" eq "$(warning "$user_jar" "$r_high" "&language=nl")" "to-review"
check "AC3 ... in Dutch" says 'Dit bestand kan persoonsgegevens bevatten. Kijk wat erin staat voordat u het deelt.'
check "AC3 nothing personal: no warning" eq "$(warning "$admin_jar" "$r_clear")" "none"
check "AC3 a maker note in General: no warning" eq "$(warning "$admin_jar" "$r_note")" "none"
save "$admin_jar" c2pa_check_profile=source >/dev/null
check "AC3 ... in Source protection: to review" eq "$(warning "$admin_jar" "$r_note")" "to-review"
save "$admin_jar" c2pa_check_profile=general >/dev/null
save "$admin_jar" c2pa_check_guard=block >/dev/null
check "AC3 block warns as well" eq "$(warning "$user_jar" "$r_high")" "to-review"
save "$admin_jar" c2pa_check_guard=warn >/dev/null
check "AC3 warn: the download is as with off" eq "$(get "$user_jar" "$r_high")" "200 original"

# --- AC4: block, one original ---
save "$admin_jar" c2pa_check_guard=block >/dev/null
check "AC4 user: blocked, with the page" eq "$(get "$user_jar" "$r_high")" "403 blocked-page"
check "AC4 ... shown in the page as well" eq "$(get "$user_jar" "$r_high" "&noattach=true")" "403 blocked-page"
check "AC4 share link made by an administrator: blocked" eq "$(get - "$r_high" "&k=$key")" "403 blocked-page"
check "AC4 Dutch" grep -q 'Dit bestand kan pas worden gedownload' \
    <<< "$(curl -s -b "$user_jar" "$rs_url/pages/download.php?ref=$r_high&size=&ext=jpg&language=nl")"
check "AC4 administrator: the original" eq "$(get "$admin_jar" "$r_high")" "200 original"
code="$(curl -s -b "$user_jar" -o "$tmp/pre" -w '%{http_code}' "$rs_url/pages/download.php?ref=$r_high&size=pre&ext=jpg")"
check "AC4 user: another size is as with off" eq "$code $(file -b "$tmp/pre" | cut -d' ' -f1)" "200 JPEG"
check "AC4 user: a file that is clear" eq "$(get "$user_jar" "$r_clear")" "200 original"
check "AC4 user: a maker note in General" eq "$(get "$user_jar" "$r_note")" "200 original"
save "$admin_jar" c2pa_check_unchanged=on >/dev/null
check "AC4 with SPEC-025's setting on as well: blocked" eq "$(get "$user_jar" "$r_high")" "403 blocked-page"
check "AC4 ... and the administrator gets the original unchanged" eq "$(get "$admin_jar" "$r_high")" "200 original"
save "$admin_jar" c2pa_check_unchanged=off >/dev/null

# --- AC5: block, a collection ---
check "AC5 user: the page says how many are left out" eq "$(left_out "$user_jar")" "2"
check "AC5 ... in those words" grep -q 'Files left out until an administrator has reviewed them: 2.' "$tmp/cpage.html"
check "AC5 user: left out of the zip" eq "$(zipped "$user_jar")" "note clear"
check "AC5 shared collection: the page" eq "$(left_out - "$ckey")" "2"
check "AC5 shared collection: left out of the zip" eq "$(zipped - "$ckey")" "note clear"
# An offline job makes the zip; the user fetches it later from pages/download.php, which then holds
# the user's number where it holds a resource's otherwise. Offline jobs are switched on as
# ResourceSpace's system configuration page does, for this section only.
rs_sql "INSERT INTO user_preferences (user, usergroup, parameter, value) VALUES (NULL, NULL, 'offline_job_queue', '1')"
clear_cache preferences
messages="$(rs_sql "SELECT IFNULL(MAX(ref), 0) FROM message")"
curl -s -L -o /dev/null -b "$user_jar" "$rs_url/pages/collection_download.php" \
    --data-urlencode "CSRFToken=$(rs_csrf "$user_jar" pages/home.php)" \
    -d "collection=$collection&submitted=yes&size=original"
docker exec -u www-data "$rs_app" php /var/www/html/pages/tools/offline_jobs.php >/dev/null 2>&1
url="$(rs_sql "SELECT m.url FROM message m JOIN user_message um ON um.message = m.ref
    JOIN user u ON u.ref = um.user WHERE u.username = 'c2pa_test_user' AND m.ref > $messages
    AND m.url LIKE '%userfile=%' ORDER BY m.ref DESC LIMIT 1")"
check "AC5 offline job: the job made the zip" test -n "$url"
code="$(curl -s -b "$user_jar" -o "$tmp/c.zip" -w '%{http_code}' "$rs_url$url")"
check "AC5 offline job: the user gets the zip, without the files to review" eq "$code $(in_zip)" "200 note clear"
rs_sql "DELETE FROM user_preferences WHERE user IS NULL AND usergroup IS NULL AND parameter = 'offline_job_queue'"
clear_cache preferences
check "AC5 administrator: no line" eq "$(left_out "$admin_jar")" "none"
check "AC5 administrator: every file" eq "$(zipped "$admin_jar")" "high note clear new"
save "$admin_jar" c2pa_check_guard=warn >/dev/null
check "AC5 warn: no line" eq "$(left_out "$user_jar")" "none"
check "AC5 warn: every file" eq "$(zipped "$user_jar")" "high note clear new"
save "$admin_jar" c2pa_check_guard=block >/dev/null

# --- AC6: reviewed ---
warning "$admin_jar" "$r_high" >/dev/null
cp "$tmp/view.html" "$tmp/marking.html"
curl -s -b "$admin_jar" -o /dev/null "$rs_url/plugins/$plugin/pages/review.php" \
    --data-urlencode "CSRFToken=$(form_token "$tmp/marking.html")" -d "ref=$r_high" -d "action=mark" \
    -d "shown=$(shown "$tmp/marking.html")"
check "AC6 precondition: marked" eq "$(rs_sql "SELECT COUNT(*) FROM c2pa_check_review WHERE resource = $r_high")" "1"
check "AC6 reviewed: no warning for an administrator" eq "$(warning "$admin_jar" "$r_high")" "none"
check "AC6 ... nor for a user" eq "$(warning "$user_jar" "$r_high")" "none"
check "AC6 ... nor with a share link" eq "$(warning - "$r_high" "&k=$key")" "none"
check "AC6 block: the user gets the original" eq "$(get "$user_jar" "$r_high")" "200 original"
check "AC6 block: the share link as well" eq "$(get - "$r_high" "&k=$key")" "200 original"
check "AC6 block: in the zip" eq "$(zipped "$user_jar")" "high note clear"
check "AC6 block: the page counts one" eq "$(left_out "$user_jar")" "1"
rs_sql "UPDATE c2pa_check_review SET file_sha256 = REPEAT('0', 64) WHERE resource = $r_high"
check "AC6 a mark that no longer counts: the warning is back" eq "$(warning "$user_jar" "$r_high")" "to-review"
check "AC6 ... and the block" eq "$(get "$user_jar" "$r_high")" "403 blocked-page"
rs_sql "DELETE FROM c2pa_check_review WHERE resource = $r_high"

# --- AC7, with warn: not known ---
check "AC7 not checked: says so" eq "$(warning "$user_jar" "$r_new")" "not-checked"
check "AC7 ... in those words" says 'This file has not been checked for personal data yet.'
check "AC7 block: not checked is blocked" eq "$(get "$user_jar" "$r_new")" "403 blocked-page"
rs_sql "RENAME TABLE c2pa_check_privacy TO c2pa_check_privacy_away"
check "AC7 without the table: not checked, and the page is there" eq "$(warning "$user_jar" "$r_high")" "not-checked"
check "AC7 ... also for an administrator" eq "$(warning "$admin_jar" "$r_clear")" "not-checked"
check "AC7 ... block: a clear file is blocked as well" eq "$(get "$user_jar" "$r_clear")" "403 blocked-page"
left_out "$user_jar" >/dev/null
check "AC7 ... the collection: ResourceSpace says nothing can be downloaded" \
    grep -q 'You do not have access to download any of the resources in this collection' "$tmp/cpage.html"
check "AC7 ... and sends no zip" eq "$(zipped "$user_jar")" "no zip"
check "AC7 ... the administrator still gets the original" eq "$(get "$admin_jar" "$r_clear")" "200 original"
rs_sql "RENAME TABLE c2pa_check_privacy_away TO c2pa_check_privacy"
check "AC7 the table is back" eq "$(warning "$user_jar" "$r_high")" "to-review"
check "AC7 ... and the clear file too" eq "$(get "$user_jar" "$r_clear")" "200 original"

# --- AC8: nothing lasts ---
check "AC8 the originals in the filestore are the same" eq "$(store)" "$store_before"
check "AC8 no file left behind for the files left out" eq \
    "$(docker exec "$rs_app" sh -c 'ls /tmp | grep -c c2pa_check_left_out')" "0"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
