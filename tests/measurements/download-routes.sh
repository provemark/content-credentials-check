#!/usr/bin/env bash
# Which ways to get a file out of ResourceSpace a plugin's hooks reach, and
# whether they can block it, replace it, or leave the original as it is.
# Before SPEC-025 to SPEC-027.
#
# A temporary plugin, c2pa_probe, is put in the container of the development
# ResourceSpace; it does what /tmp/c2pa_probe.mode says (log, block, replace,
# keep), for the resources in /tmp/c2pa_probe.refs only. Settings are changed
# by that plugin, for as long as it is active. On exit the plugin, the
# collection and the share link are removed.
#
# Usage: tests/measurements/download-routes.sh
# Leaves behind: three uploaded test resources.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

images="$root/tests/fixtures/images"
tmp="$(mktemp -d)"
jar="$tmp/jar.txt"
collection=""
ref=""
web=/var/www/html

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    rs_set_plugin "$jar" deactivate c2pa_probe
    rs_sql "DELETE FROM plugins WHERE name = 'c2pa_probe'"
    [ -n "$collection" ] && rs_api "function=delete_collection&param1=$collection" >/dev/null
    [ -n "$ref" ] && rs_sql "DELETE FROM external_access_keys WHERE resource = $ref"
    docker exec "$rs_app" rm -rf "$web/plugins/c2pa_probe" \
        /tmp/c2pa_probe.mode /tmp/c2pa_probe.refs /tmp/c2pa_probe.log /tmp/c2pa_probe.jpg
    docker exec "$rs_app" sh -c "rm -f /tmp/c2pa_probe_*.jpg" # ResourceSpace deletes only in its own folder
    rm -rf "$tmp"
}

if docker exec "$rs_app" test -e "$web/plugins/c2pa_probe"; then
    echo "c2pa_probe is already there; nothing done"; exit 1
fi
trap cleanup EXIT

# --- the plugin ---
mkdir -p "$tmp/c2pa_probe/hooks" "$tmp/c2pa_probe/config"
cat > "$tmp/c2pa_probe/c2pa_probe.yaml" <<'EOF'
name: c2pa_probe
title: Temporary measurement plugin
author: Maurice van Loon
version: 0
desc: Temporary; remove after the measurement.
EOF
cat > "$tmp/c2pa_probe/config/config.php" <<'EOF'
<?php
function c2pa_probe_read(string $what): string
{
    $file = "/tmp/c2pa_probe.$what"; // ResourceSpace's error handler does not honour @
    return is_readable($file) ? (string) file_get_contents($file) : '';
}
$c2pa_probe_mode = trim((string) c2pa_probe_read('mode'));
if (str_contains($c2pa_probe_mode, 'strip')) { $exiftool_remove_existing = true; $exiftool_write = false; }
if (str_contains($c2pa_probe_mode, 'write')) { $exiftool_remove_existing = true; $exiftool_write_option = true; }
if (str_contains($c2pa_probe_mode, 'paths')) { $hide_real_filepath = false; }
EOF
cat > "$tmp/c2pa_probe/hooks/all.php" <<'EOF'
<?php
function c2pa_probe_on(string $hook, $ref): string
{
    $mode = trim((string) c2pa_probe_read('mode'));
    $mine = in_array((string) $ref, explode(' ', trim((string) c2pa_probe_read('refs'))), true);
    file_put_contents('/tmp/c2pa_probe.log', "$hook\n", FILE_APPEND);
    return $mine ? $mode : '';
}
function HookC2pa_probeAllModifydownloadpath()
{
    $mode = c2pa_probe_on('modifydownloadpath', $GLOBALS['ref'] ?? 0);
    if (str_contains($mode, 'block')) { http_response_code(403); exit('blocked'); }
    if (str_contains($mode, 'replace')) { $GLOBALS['path'] = '/tmp/c2pa_probe.jpg'; }
    if (str_contains($mode, 'keep')) { $GLOBALS['exiftool_write'] = false; $GLOBALS['exiftool_remove_existing'] = false; }
    if (str_contains($mode, 'half')) { $GLOBALS['exiftool_write'] = false; }
}
function HookC2pa_probeAllReplacedownloadfile($resource, $size, $extension, $exists)
{
    static $option = null;
    $option ??= $GLOBALS['exiftool_write_option'];
    $GLOBALS['exiftool_write_option'] = $option;
    $mode = c2pa_probe_on('replacedownloadfile', $resource['ref'] ?? 0);
    if (str_contains($mode, 'block')) { return '/tmp/c2pa_probe_not_there'; }
    if (str_contains($mode, 'replace')) { $c = '/tmp/c2pa_probe_' . uniqid() . '.jpg'; copy('/tmp/c2pa_probe.jpg', $c); return $c; }
    if (str_contains($mode, 'keep')) { $GLOBALS['exiftool_write_option'] = false; }
}
function HookC2pa_probeAllModifydownloadfile() { c2pa_probe_on('modifydownloadfile', 0); }
EOF
docker cp -q "$tmp/c2pa_probe" "$rs_app:$web/plugins/c2pa_probe"
docker exec "$rs_app" chmod -R a+rX "$web/plugins/c2pa_probe"
docker cp -q "$images/A-plain.jpg" "$rs_app:/tmp/c2pa_probe.jpg"
docker exec "$rs_app" chmod a+r /tmp/c2pa_probe.jpg

docker exec "$rs_app" sh -c ': > /tmp/c2pa_probe.mode; : > /tmp/c2pa_probe.refs; : > /tmp/c2pa_probe.log
    chmod a+rw /tmp/c2pa_probe.mode /tmp/c2pa_probe.refs /tmp/c2pa_probe.log'
rs_login "$jar" "$username" "$password"
rs_set_plugin "$jar" activate c2pa_probe

# --- resources: one the plugin acts on, with an alternative file; two others ---
upload() {
    local r; r="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -dc '0-9')"
    rs_api "function=upload_multipart&param1=$r&param2=0&param3=0" -F "file=@$1" -o /dev/null
    echo "$r"
}
ref="$(upload "$images/D-signed-personal.jpg")"
other="$(upload "$images/G-signed-metadata.jpg")"
tiff="$(upload "$images/E-signed.tif")"
for r in "$ref" "$other" "$tiff"; do
    [[ "$r" =~ ^[0-9]{1,8}$ ]] || { echo "no resource made; nothing measured"; ref=""; exit 1; }
done
docker cp -q "$images/J-signed-people-places.jpg" "$rs_app:/tmp/c2pa_probe_alt.jpg"
rs_php() { docker exec -u www-data "$rs_app" php -r "include '$web/include/boot.php'; $1" 2>/dev/null; }
alternative="$(rs_php "\$userref = 1; \$usergroup = 3; \$a = add_alternative_file($ref, 'probe', '', 'alt.jpg', 'jpg', 1);
    copy('/tmp/c2pa_probe_alt.jpg', get_resource_path($ref, true, '', true, 'jpg', -1, 1, false, '', \$a)); echo \$a;")"
docker exec "$rs_app" rm -f /tmp/c2pa_probe_alt.jpg
collection="$(rs_api 'function=create_collection&param1=c2pa_probe' | tr -dc '0-9')"
[[ "$collection" =~ ^[0-9]{1,8}$ ]] || { echo "no collection made; nothing measured"; collection=""; exit 1; }
for r in "$ref" "$other" "$tiff"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
done
key=c2paprobe1
rs_sql "INSERT INTO external_access_keys (resource, access_key, user, usergroup, access, expires, date)
    VALUES ($ref, '$key', 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
docker exec "$rs_app" sh -c "echo '$ref' > /tmp/c2pa_probe.refs; : > /tmp/c2pa_probe.log"
echo "resources $ref (with alternative $alternative), $other, $tiff; collection $collection"

sha() { shasum -a 256 "$1" | cut -d' ' -f1; }
paths="$(rs_php "foreach ([[$ref, 'jpg'], [$other, 'jpg'], [$tiff, 'tif']] as \$r) { echo get_resource_path(\$r[0], true, '', false, \$r[1]), ' '; }")"
# shellcheck disable=SC2086 # three paths
store() { docker exec "$rs_app" sha256sum $paths | cut -d' ' -f1; }
store_before="$(store)"

# name_of <file>: which known file this is
name_of() {
    local f
    for f in "$images"/*; do
        if [ "$(sha "$f")" = "$(sha "$1")" ]; then basename "$f"; return; fi
    done
    echo "$(file -b "$1" | cut -d, -f1) of $(wc -c < "$1" | tr -d ' ') bytes$(grep -qa TEST-BODY "$1" && echo ' WITH serial number')$(grep -qa c2pa "$1" && echo ' WITH credentials')"
}
mode() { docker exec "$rs_app" sh -c "echo '$1' > /tmp/c2pa_probe.mode"; }
# show <label> <status> <file>
show() {
    local hooks; hooks="$(docker exec "$rs_app" sh -c 'sort /tmp/c2pa_probe.log | uniq -c | tr -s " \n" " "; : > /tmp/c2pa_probe.log')"
    local what="" f
    if unzip -tq "$3" >/dev/null 2>&1 || tar tf "$3" >/dev/null 2>&1; then
        rm -rf "$tmp/x"; mkdir "$tmp/x"
        unzip -qo "$3" -d "$tmp/x" 2>/dev/null || tar xf "$3" -C "$tmp/x"
        while IFS= read -r f; do what="$what [$(basename "$f"): $(name_of "$f")]"; done < <(find "$tmp/x" -type f | sort)
    else
        what="$(name_of "$3")"
    fi
    printf '%-34s %s  %s  hooks:%s\n' "$1" "$2" "$what" "$hooks"
}
get() { local label="$1"; shift; show "$label" "$(curl -s -L -o "$tmp/got" -w '%{http_code}' "$@")" "$tmp/got"; }
collection_get() {
    local label="$1"; shift
    get "$label" -b "$jar" "$rs_url/pages/collection_download.php" --data-urlencode "CSRFToken=$(rs_csrf "$jar" pages/home.php)" \
        -d "collection=$collection&submitted=yes&size=original" "$@"
}
api_url() { rs_api "$1" | python3 -I -c 'import sys, json; print(json.load(sys.stdin))'; }

routes() {
    local dl="$rs_url/pages/download.php?ref=$ref&ext=jpg" sys_url
    get "download, original" -b "$jar" "$dl"
    get "download, preview scr" -b "$jar" "$dl&size=scr"
    get "shown in the page, original" -b "$jar" "$dl&noattach=true"
    get "shown in the page, preview" -b "$jar" "$dl&size=pre&noattach=true"
    get "alternative file" -b "$jar" "$dl&alternative=$alternative"
    get "share link" "$dl&k=$key"
    get "API get_resource_path" "$(api_url "function=get_resource_path&param1=$ref&param2=0&param3=&param4=0&param5=jpg")"
    collection_get "collection, zip"
    collection_get "collection, zip, alternatives" -d include_alternatives=yes
    collection_get "collection, tar" -d tardownload=on
    sys_url="$rs_url${first#"$web"}"
    get "address in filestore, not logged in" "$sys_url"
    mode "$1 paths"
    get "API, hide_real_filepath off" "$(api_url "function=get_resource_path&param1=$ref&param2=0&param3=&param4=0&param5=jpg")"
    mode "$1"
}
first="${paths%% *}"

for m in log block replace; do
    mode "$m"
    echo "## $m"
    routes "$m"
    echo "originals unchanged: $([ "$(store)" = "$store_before" ] && echo yes || echo NO)"
done
for m in strip 'strip keep' 'write' 'write half' 'write keep'; do
    mode "$m"
    echo "## $m"
    get "download, original" -b "$jar" "$rs_url/pages/download.php?ref=$ref&ext=jpg"
    collection_get "collection, zip"
    collection_get "collection, zip, write asked" -d write_metadata_on_download=yes
    echo "originals unchanged: $([ "$(store)" = "$store_before" ] && echo yes || echo NO)"
done
