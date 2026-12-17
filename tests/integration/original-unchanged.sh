#!/usr/bin/env bash
# SPEC-025 AC1 to AC8 against the development ResourceSpace in docker/: with
# the plugin's setting on, originals with intact Content Credentials are
# downloaded unchanged while ResourceSpace is set to remove or write
# metadata; every other file is handled as without the plugin.
#
# Configurations are temporary marked lines in docker/config.php. One table
# of the plugin is renamed for a moment (AC6). AC7 runs ResourceSpace's own
# process_collection_download() in a PHP process in the container.
#
# Usage: tests/integration/original-unchanged.sh
# Leaves behind: four test resources. Restores config.php, the table and the
# setting (off). The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
config="$root/docker/config.php"
marker='// c2pa_check integration test SPEC-025'
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
setup_url="$rs_url/plugins/$plugin/pages/setup.php"
key="c2pa$(openssl rand -hex 3)"
collection=""
title_read_only="$(rs_sql "SELECT read_only FROM resource_type_field WHERE ref = 8")"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }
does() { "$@"; }

# set_config "<PHP lines>": replace the marked lines; prints nothing of config.php
set_config() {
    python3 -I - "$config" "$marker" "$1" <<'PY'
import sys
path, marker, php = sys.argv[1:4]
text = open(path).read()
kept = "".join(l for l in text.splitlines(True) if marker not in l)
if php:
    kept = kept.rstrip("\n") + "\n" + "".join(f"{s.strip()}; {marker}\n" for s in php.split(";") if s.strip())
open(path, "w").write(kept)
PY
    sleep 3  # opcache.revalidate_freq is 2 s in the image: let Apache see the change
}
# save <cookie-jar> <field=value>...: the form, with the token; prints the HTTP code
save() {
    local jar="$1" token args=(); shift
    token="$(rs_csrf "$jar" pages/home.php)"
    for field in "$@"; do args+=(--data-urlencode "$field"); done
    curl -s -b "$jar" -o "$tmp/saved.html" -w '%{http_code}' "$setup_url" "${args[@]}" \
        --data-urlencode "CSRFToken=$token"
}
stored() { rs_sql "SELECT IFNULL(config_json, '') FROM plugins WHERE name = '$plugin'"; }
hide_table() { rs_sql "RENAME TABLE c2pa_check_verification TO c2pa_check_verification_away"; }
show_table() { rs_sql "RENAME TABLE c2pa_check_verification_away TO c2pa_check_verification"; }
away() { [ -n "$(rs_sql "SHOW TABLES LIKE 'c2pa_check_verification_away'")" ]; }

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    set_config ""
    rs_sql "UPDATE resource_type_field SET read_only = $title_read_only WHERE ref = 8"
    if away; then show_table; fi
    rs_set_plugin "$admin_jar" activate "$plugin"
    save "$admin_jar" c2pa_check_profile=general c2pa_check_unchanged=off >/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rs_sql "DELETE FROM external_access_keys WHERE access_key = '$key'"
    [ -n "$collection" ] && rs_api "function=delete_collection&param1=$collection" >/dev/null
    docker exec "$rs_app" rm -f /tmp/c2pa_unchanged.php /tmp/c2pa_unchanged_alt.jpg
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }
upload() {
    local ref
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -dc '0-9')"
    [ -n "$1" ] && rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$1" -o /dev/null
    echo "$ref"
}
# how <resource> [extra query] [cookies: yes|no]: unchanged, changed, or the HTTP code
how() {
    local code jar=()
    [ "${3:-yes}" = yes ] && jar=(-b "$admin_jar")
    code="$(curl -s ${jar[@]+"${jar[@]}"} -o "$tmp/got" -w '%{http_code}' \
        "$rs_url/pages/download.php?ref=$1&size=&ext=jpg${2:-}")"
    if [ "$code" != 200 ]; then echo "HTTP $code"
    elif [ "$(sha "$tmp/got")" = "$(sha "$tmp/$1")" ]; then echo unchanged
    else echo changed; fi
}
# zipped [write]: for each resource of the collection, in the order of valid, invalid, none
zipped() {
    local args=() r f out=""
    [ "${1:-}" = write ] && args=(-d write_metadata_on_download=yes)
    curl -s -L -b "$admin_jar" -o "$tmp/c.zip" "$rs_url/pages/collection_download.php" \
        --data-urlencode "CSRFToken=$(rs_csrf "$admin_jar" pages/home.php)" \
        -d "collection=$collection&submitted=yes&size=original" ${args[@]+"${args[@]}"}
    rm -rf "$tmp/x"; mkdir "$tmp/x"
    unzip -qo "$tmp/c.zip" -d "$tmp/x" || { echo "no zip"; return; }
    for r in "$r_valid" "$r_invalid" "$r_none"; do
        f="$(find "$tmp/x" -type f -name "RS${r}_*")"
        if [ -z "$f" ]; then out="$out missing"
        elif [ "$(sha "$f")" = "$(sha "$tmp/$r")" ]; then out="$out unchanged"
        else out="$out changed"; fi
    done
    echo "${out# }"
}
store() {
    # shellcheck disable=SC2086 # several paths
    docker exec "$rs_app" sha256sum $paths | cut -d' ' -f1
}

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"

# --- AC1: the setting ---
save "$admin_jar" c2pa_check_profile=source c2pa_check_unchanged=off >/dev/null
check "AC1 saved as on: 200" eq "$(save "$admin_jar" c2pa_check_unchanged=off c2pa_check_unchanged=on)" "200"
check "AC1 the checkbox is checked" grep -q 'name="c2pa_check_unchanged" value="on" checked' "$tmp/saved.html"
check "AC1 stored as on" grep -qE '"c2pa_check_unchanged" *: *"on"' <<< "$(stored)"
check "AC1 ... with the profile kept" grep -qE '"c2pa_check_profile" *: *"source"' <<< "$(stored)"
save "$admin_jar" c2pa_check_profile=general >/dev/null
check "AC1 saving the profile keeps it" grep -qE '"c2pa_check_unchanged" *: *"on"' <<< "$(stored)"
curl -s -b "$admin_jar" -o "$tmp/setup.html" "$setup_url"
check "AC1 checked when opened again" grep -q 'name="c2pa_check_unchanged" value="on" checked' "$tmp/setup.html"
before="$(stored)"
save "$user_jar" c2pa_check_unchanged=off >/dev/null
check "AC1 a user cannot save" eq "$(stored)" "$before"
curl -s -b "$admin_jar" -o /dev/null "$setup_url" -d c2pa_check_unchanged=off
check "AC1 nor without the token" eq "$(stored)" "$before"
curl -s -b "$admin_jar" -o /dev/null "$setup_url?c2pa_check_unchanged=off"
check "AC1 nor with a GET" eq "$(stored)" "$before"
save "$admin_jar" c2pa_check_unchanged=off >/dev/null
check "AC1 saved as off" grep -qE '"c2pa_check_unchanged" *: *"off"' <<< "$(stored)"
check "AC1 the checkbox is not checked" grep -q 'name="c2pa_check_unchanged" value="on">' "$tmp/saved.html"

# --- the files ---
fixture="$images/D-signed-personal.jpg"
docker exec -i "$rs_app" exiftool -q -XMP-dc:Title=changed -o - - < "$fixture" > "$tmp/invalid.jpg"
docker exec -i "$rs_app" exiftool -q -XMP-dc:Title=TEST -o - - < "$images/A-plain.jpg" > "$tmp/none.jpg"
r_valid="$(upload "$fixture")"; cp "$fixture" "$tmp/$r_valid"
r_invalid="$(upload "$tmp/invalid.jpg")"; cp "$tmp/invalid.jpg" "$tmp/$r_invalid"
r_none="$(upload "$tmp/none.jpg")"; cp "$tmp/none.jpg" "$tmp/$r_none"
r_ghost="$(upload "")" # said to be valid, but without a file
rs_sql "UPDATE resource SET file_extension = 'jpg' WHERE ref = $r_ghost"
rs_sql "REPLACE INTO c2pa_check_verification (resource, status, has_manifest) VALUES ($r_ghost, 'valid', 1)"
status() { rs_sql "SELECT status FROM c2pa_check_verification WHERE resource = $1"; }
check "precondition: the verdicts" eq "$(status "$r_valid") $(status "$r_invalid") $(status "$r_none")" "valid invalid none"
collection="$(rs_api 'function=create_collection&param1=c2pa_unchanged' | tr -dc '0-9')"
for r in "$r_valid" "$r_invalid" "$r_none"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
done
rs_sql "INSERT INTO external_access_keys (resource, access_key, user, usergroup, access, expires, date)
    VALUES ($r_valid, '$key', 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
paths="$(docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    foreach ([$r_valid, $r_invalid, $r_none] as \$r) { echo get_resource_path(\$r, true, '', false, 'jpg'), ' '; }")"
store_before="$(store)"

# --- AC2 to AC5 ---
check "ResourceSpace changes nothing: unchanged" eq "$(how "$r_valid")" "unchanged"
# shellcheck disable=SC2016 # PHP
{
strip='$exiftool_remove_existing = true; $exiftool_write = false'
write='$exiftool_remove_existing = true; $exiftool_write = true; $exiftool_write_option = true'
add='$exiftool_write = true; $exiftool_write_option = true'
}
# With "add", ResourceSpace writes its fields without removing: the title, made
# writable for that moment.
for r in "$r_valid" "$r_invalid" "$r_none"; do
    rs_api "function=update_field&param1=$r&param2=8&param3=Edited%20(fictitious)" >/dev/null
done
for mode in strip write add; do
    set_config "${!mode}"
    [ "$mode" = add ] && rs_sql "UPDATE resource_type_field SET read_only = 0 WHERE ref = 8"
    for on in off on; do
        save "$admin_jar" "c2pa_check_unchanged=$on" >/dev/null
        if [ "$on" = on ]; then want=unchanged; else want=changed; fi
        # AC8, on the page that saved the setting and on the resource page
        if [ "$on" = on ]; then has=does; else has=not; fi
        check "AC8 $mode, setting $on: the setup page says what it does" \
            $has grep -q 'data-c2pa-unchanged="on"' "$tmp/saved.html"
        if [ "$mode" = add ]; then note=not; else note=does; fi
        check "AC8 $mode, setting $on: the note when ResourceSpace removes metadata" \
            $note grep -q 'data-c2pa-unchanged-note' "$tmp/saved.html"
        if [ "$on" = on ]; then line=none; else line=can-break; fi
        curl -s -b "$admin_jar" -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$r_valid"
        check "AC8 $mode, setting $on: the resource page shows the panel" grep -q 'data-c2pa-status="valid"' "$tmp/view.html"
        check "AC8 $mode, setting $on: the line on the resource page: $line" eq \
            "$(grep -oE 'data-c2pa-download-line="[a-z-]+"' "$tmp/view.html" | sed -E 's/.*="(.*)"/\1/' | grep . || echo none)" "$line"
        check "AC2/AC3 $mode, setting $on: the original is $want" eq "$(how "$r_valid")" "$want"
        check "AC3 $mode, setting $on: share link: $want" eq "$(how "$r_valid" "&k=$key" no)" "$want"
        check "AC5 $mode, setting $on: invalid is changed" eq "$(how "$r_invalid")" "changed"
        check "AC5 $mode, setting $on: no credentials is changed" eq "$(how "$r_none")" "changed"
        curl -s -b "$admin_jar" -o "$tmp/scr-$on" "$rs_url/pages/download.php?ref=$r_valid&size=scr&ext=jpg"
        [ "$mode" = strip ] && continue # in a collection, ResourceSpace removes only when it writes
        check "AC2/AC4 $mode, setting $on: in a collection" eq "$(zipped write)" "$want changed changed"
        check "AC4 $mode, setting $on: a collection, writing not asked" eq "$(zipped)" "unchanged unchanged unchanged"
    done
    [ "$mode" = strip ] && check "AC5 $mode: another size is the same with the setting on" \
        eq "$(sha "$tmp/scr-on")" "$(sha "$tmp/scr-off")"
done
rs_sql "UPDATE resource_type_field SET read_only = $title_read_only WHERE ref = 8"
set_config "$write"

# the first and the last place in a collection
rs_sql "UPDATE collection_resource SET sortorder = IF(resource = $r_valid, 9, 1) WHERE collection = $collection"
check "AC4 whatever its place" eq "$(zipped write)" "unchanged changed changed"
for verdict in trusted expired; do
    rs_sql "UPDATE c2pa_check_verification SET status = '$verdict' WHERE resource = $r_valid"
    check "AC3 $verdict: unchanged" eq "$(how "$r_valid")" "unchanged"
done
rs_sql "UPDATE c2pa_check_verification SET status = 'valid' WHERE resource = $r_valid"

# --- AC6 ---
rs_sql "UPDATE c2pa_check_verification SET status = 'error' WHERE resource = $r_valid"
check "AC6 the check failed: as ResourceSpace was set" eq "$(how "$r_valid")" "changed"
rs_sql "DELETE FROM c2pa_check_verification WHERE resource = $r_valid"
check "AC6 not checked: as ResourceSpace was set" eq "$(how "$r_valid")" "changed"
rs_sql "INSERT INTO c2pa_check_verification (resource, status, has_manifest) VALUES ($r_valid, 'valid', 1)"
hide_table
check "AC6 without the table: as ResourceSpace was set" eq "$(how "$r_valid")" "changed"
check "AC6 without the table: in a collection" eq "$(zipped write)" "changed changed changed"
if away; then show_table; fi
check "AC6 the table is back" eq "$(how "$r_valid")" "unchanged"

# --- AC7: several collections in one process ---
docker cp -q "$images/J-signed-people-places.jpg" "$rs_app:/tmp/c2pa_unchanged_alt.jpg"
cat > "$tmp/run.php" <<'PHP'
<?php
[, $valid, $none, $ghost, $collection, $archive] = $argv;
include '/var/www/html/include/boot.php';
include_once '/var/www/html/include/pdf_functions.php';
include_once '/var/www/html/include/csv_export_functions.php';
setup_user(get_user(1));
$use_zip_extension = $archive === 'zip';
$archiver_path = '/usr/bin';
$archiver_executable = 'tar';
$archiver_listfile_argument = '-T';
$collection_download_settings = [['name' => 'tar', 'extension' => 'tar', 'arguments' => '-cf', 'mime' => 'application/tar']];
$alternative = add_alternative_file($valid, 'alt', '', 'alt.jpg', 'jpg', 1);
$alternativePath = get_resource_path($valid, true, '', true, 'jpg', -1, 1, false, '', $alternative);
copy('/tmp/c2pa_unchanged_alt.jpg', $alternativePath);
$paths = [$valid => get_resource_path($valid, true, '', false, 'jpg'), $none => get_resource_path($none, true, '', false, 'jpg')];
$before = array_map(fn ($p) => hash_file('sha256', $p), $paths);
$start = [$exiftool_no_process, $exiftool_write_option];

function GlobalHookModifydownloadfile($resource = null)
{
    global $before, $p, $valid;
    echo (int) $resource['ref'] === (int) $valid ? 'valid ' : 'other ',
        hash_file('sha256', $p) === $before[$resource['ref']] ? 'unchanged, ' : 'changed, ';
}
function run(array $refs, bool $write): void
{
    global $collection, $archive, $start;
    $result = process_collection_download([
        'archiver' => $archive !== 'zip', 'collection' => (int) $collection,
        'collectiondata' => get_collection((int) $collection),
        'collection_resources' => array_map(fn ($r) => ['ref' => $r], $refs), 'size' => 'original',
        'exiftool_write_option' => $write, 'useoriginal' => true, 'id' => uniqid('Colc2pa'),
        'includetext' => false, 'text' => '', 'count_data_only_types' => 0, 'usage' => -1, 'usagecomment' => '',
        'email' => '', 'settings_id' => 0, 'include_csv_file' => false, 'include_alternatives' => true,
        'collection_download_tar' => false, 'k' => '',
    ]);
    echo $start === [$GLOBALS['exiftool_no_process'], $GLOBALS['exiftool_write_option']] ? 'back; ' : 'NOT BACK; ';
    $file = $result['path'] ?? '';
    if (is_file($file) && is_valid_rs_path($file)) {
        unlink($file);
    }
}
run([$none, $valid], true);
run([$none, $ghost], true);
run([$none, $valid], false);
run([$none], true);
clearstatcache();
echo array_map(fn ($p) => is_file($p) ? hash_file('sha256', $p) : '', $paths) === $before ? 'originals same; ' : 'ORIGINALS NOT SAME; ';
echo is_file($alternativePath) && hash_file('sha256', $alternativePath) === hash_file('sha256', '/tmp/c2pa_unchanged_alt.jpg')
    ? 'alternative same' : 'ALTERNATIVE NOT SAME';
if (is_file($alternativePath)) {
    delete_alternative_file($valid, $alternative);
}
PHP
docker cp -q "$tmp/run.php" "$rs_app:/tmp/c2pa_unchanged.php"
docker exec "$rs_app" chmod a+r /tmp/c2pa_unchanged.php /tmp/c2pa_unchanged_alt.jpg
want="other changed, valid unchanged, back; other changed, back; other unchanged, valid unchanged, back; other changed, back; originals same; alternative same"
for archive in zip archiver; do
    got="$(docker exec -u www-data -w /var/www/html/pages "$rs_app" php /tmp/c2pa_unchanged.php \
        "$r_valid" "$r_none" "$r_ghost" "$collection" "$archive" 2>/dev/null)"
    check "AC7 $archive: several collections in one process" eq "$got" "$want"
    [ "$got" = "$want" ] || echo "     $got"
done
check "AC7 the originals in the filestore are the same" eq "$(store)" "$store_before"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
