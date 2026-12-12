#!/usr/bin/env bash
# SPEC-027 step 1, part 3: when the plugin hands ResourceSpace a copy instead
# of the original, is the copy sent under the original's file name, and is
# it removed afterwards: for one original (a user, a share link, a download
# broken off), a collection (a user, a shared collection, an offline job)?
#
# A temporary plugin, c2pa_probe, is put in the container of the development
# ResourceSpace. For the original of the first test resource, its hooks
# `modifydownloadpath` and `replacedownloadfile` make a copy in
# ResourceSpace's temporary folder: the original, 5 MB of zeros and the word
# PROBECOPY, so that the copy can be told apart and its download can be
# broken off. In the mode "shutdown" the plugin also removes the copy itself
# when PHP ends (register_shutdown_function). On exit the plugin, its copies,
# the collection, the share links, the jobs and their archives are removed.
#
# Usage: tests/measurements/copy-download.sh
# Leaves behind: two uploaded test resources per run.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

images="$root/tests/fixtures/images"
tmp="$(mktemp -d)"
jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
collection=""
key="c2pa$(openssl rand -hex 3)"
ckey="c2pa$(openssl rand -hex 3)"
web=/var/www/html
jobs_before="$(rs_sql "SELECT IFNULL(MAX(ref), 0) FROM job_queue")"

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    rs_set_plugin "$jar" deactivate c2pa_probe
    rs_sql "DELETE FROM plugins WHERE name = 'c2pa_probe'"
    [ -n "$collection" ] && rs_api "function=delete_collection&param1=$collection" >/dev/null
    [ -n "$collection" ] && rs_sql "DELETE FROM user_collection WHERE collection = $collection"
    docker exec "$rs_app" find "$web/filestore/tmp" -name '*.zip' -newer /tmp/c2pa_probe.start -delete
    docker exec "$rs_app" find "$web/filestore/tmp" /tmp -name 'c2pa_probe_copy_*' -delete
    rs_sql "DELETE FROM external_access_keys WHERE access_key IN ('$key', '$ckey')"
    rs_sql "DELETE FROM job_queue WHERE ref > $jobs_before"
    docker exec "$rs_app" rm -rf "$web/plugins/c2pa_probe" /tmp/c2pa_probe.mode /tmp/c2pa_probe.log \
        /tmp/c2pa_probe.start /tmp/c2pa_probe.first
    rm -rf "$tmp"
}

if docker exec "$rs_app" test -e "$web/plugins/c2pa_probe"; then
    echo "c2pa_probe is already there; nothing done"; exit 1
fi
trap cleanup EXIT
docker exec "$rs_app" touch /tmp/c2pa_probe.start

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
$c2pa_probe_file = '/tmp/c2pa_probe.mode'; // ResourceSpace's error handler does not honour @
if (is_readable($c2pa_probe_file) && str_contains((string) file_get_contents($c2pa_probe_file), 'offline')) {
    $offline_job_queue = true;
}
EOF
cat > "$tmp/c2pa_probe/hooks/all.php" <<'EOF'
<?php
function c2pa_probe_mode(): string
{
    return is_readable('/tmp/c2pa_probe.mode') ? (string) file_get_contents('/tmp/c2pa_probe.mode') : '';
}
function c2pa_probe_copy(int $ref, string $original): string
{
    $copy = get_temp_dir() . '/c2pa_probe_copy_' . bin2hex(random_bytes(6)) . '.jpg';
    copy($original, $copy);
    file_put_contents($copy, str_repeat("\0", 5 * 1024 * 1024) . 'PROBECOPY', FILE_APPEND);
    if (str_contains(c2pa_probe_mode(), 'shutdown')) {
        register_shutdown_function(static function () use ($copy): void {
            if (is_file($copy)) {
                unlink($copy);
            }
        });
    }
    file_put_contents('/tmp/c2pa_probe.log', "copy ref=$ref cli=" . (PHP_SAPI === 'cli' ? 'yes' : 'no') . "\n", FILE_APPEND);
    return $copy;
}
function HookC2pa_probeAllModifydownloadpath()
{
    $first = (int) trim((string) file_get_contents('/tmp/c2pa_probe.first'));
    if ((int) ($GLOBALS['ref'] ?? 0) === $first && (string) ($GLOBALS['size'] ?? '') === ''
        && (int) ($GLOBALS['alternative'] ?? -1) === -1) {
        $GLOBALS['path'] = c2pa_probe_copy($first, (string) $GLOBALS['path']);
    }
}
function HookC2pa_probeAllReplacedownloadfile($resource, $size, $ext, $exists)
{
    $first = (int) trim((string) file_get_contents('/tmp/c2pa_probe.first'));
    if ((int) ($resource['ref'] ?? 0) !== $first || $size !== '') {
        return false;
    }
    return c2pa_probe_copy($first, get_resource_path($first, true, '', false, $ext));
}
EOF
docker cp -q "$tmp/c2pa_probe" "$rs_app:$web/plugins/c2pa_probe"
docker exec "$rs_app" chmod -R a+rX "$web/plugins/c2pa_probe"
docker exec "$rs_app" sh -c ': > /tmp/c2pa_probe.mode; : > /tmp/c2pa_probe.log
    chmod a+rw /tmp/c2pa_probe.mode /tmp/c2pa_probe.log'
rs_login "$jar" "$username" "$password"
rs_test_user_login "$user_jar"
rs_set_plugin "$jar" activate c2pa_probe

# --- resources, a collection, share links ---
upload() {
    local r; r="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -dc '0-9')"
    rs_api "function=upload_multipart&param1=$r&param2=0&param3=0" -F "file=@$1" -o /dev/null
    echo "$r"
}
first="$(upload "$images/D-signed-personal.jpg")"
other="$(upload "$images/B-exif-personal.jpg")"
for r in "$first" "$other"; do
    [[ "$r" =~ ^[0-9]{1,8}$ ]] || { echo "no resource made; nothing measured"; exit 1; }
done
docker exec "$rs_app" sh -c "echo $first > /tmp/c2pa_probe.first; chmod a+r /tmp/c2pa_probe.first"
collection="$(rs_api 'function=create_collection&param1=c2pa_probe' | tr -dc '0-9')"
[[ "$collection" =~ ^[0-9]{1,8}$ ]] || { echo "no collection made; nothing measured"; collection=""; exit 1; }
for r in "$first" "$other"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
    rs_sql "INSERT INTO external_access_keys (resource, access_key, collection, user, usergroup, access, expires, date)
        VALUES ($r, '$ckey', $collection, 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
done
rs_sql "INSERT INTO user_collection (user, collection)
    SELECT ref, $collection FROM user WHERE username = 'c2pa_test_user'"
# ResourceSpace keeps the collections a user may open in a cache for 30 minutes; SQL did not clear it.
docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    clear_query_cache('collection_access' . $(rs_sql "SELECT ref FROM user WHERE username = 'c2pa_test_user'"));"
rs_sql "INSERT INTO external_access_keys (resource, access_key, user, usergroup, access, expires, date)
    VALUES ($first, '$key', 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
original_size="$(docker exec "$rs_app" stat -c %s "$(docker exec -u www-data "$rs_app" php -r "include '$web/include/boot.php'; echo get_resource_path($first, true, '', false, 'jpg');")")"
echo "resources $first (copied) and $other; collection $collection; original $original_size bytes"

# left: the copies still in a temporary folder; clears the log
left() {
    local n; n="$(docker exec "$rs_app" find "$web/filestore/tmp" /tmp -name 'c2pa_probe_copy_*' | wc -l | tr -d ' ')"
    docker exec "$rs_app" find "$web/filestore/tmp" /tmp -name 'c2pa_probe_copy_*' -delete
    echo "copies made: $(docker exec "$rs_app" grep -c copy /tmp/c2pa_probe.log), left: $n"
    docker exec "$rs_app" sh -c ': > /tmp/c2pa_probe.log'
}
# got <file>: what was downloaded
got() {
    local size; size="$(wc -c < "$1" | tr -d ' ')"
    if [ "$size" = "$((original_size + 5 * 1024 * 1024 + 9))" ] && [ "$(tail -c 9 "$1")" = PROBECOPY ]; then
        echo "the copy"
    elif [ "$size" = "$original_size" ]; then echo "the original"
    else echo "$size bytes"; fi
}
single() {
    local label="$1"; shift
    curl -s -D "$tmp/h.txt" -o "$tmp/one.jpg" "$@"
    printf '%-24s %s; name: %s; ' "$label" "$(got "$tmp/one.jpg")" \
        "$(grep -i '^content-disposition' "$tmp/h.txt" | sed -E 's/.*filename="?([^"]*)"?.*/\1/' | tr -d '\r')"
    sleep 1
    left
}
zipped() {
    local label="$1"; shift
    rm -rf "$tmp/z" "$tmp/c.zip"; mkdir "$tmp/z"
    curl -s -L -o "$tmp/c.zip" "$@"
    unzip -q -o "$tmp/c.zip" -d "$tmp/z" 2>/dev/null
    local list="" f
    for f in "$tmp"/z/*; do [ -f "$f" ] && list="$list $(got "$f"),"; done
    printf '%-24s in the zip:%s ' "$label" "${list:- nothing}"
    left
}

for mode in "" shutdown; do
    docker exec "$rs_app" sh -c "echo '$mode' > /tmp/c2pa_probe.mode"
    echo
    echo "## Mode: ${mode:-ResourceSpace removes it, or nobody}"
    single "user" -b "$user_jar" "$rs_url/pages/download.php?ref=$first&ext=jpg&size="
    single "share link" "$rs_url/pages/download.php?ref=$first&ext=jpg&size=&k=$key"
    # broken off: at most 100 kB a second, stopped after 2 seconds; then wait for PHP to notice
    curl -s -o /dev/null --limit-rate 100k --max-time 2 -b "$user_jar" "$rs_url/pages/download.php?ref=$first&ext=jpg&size="
    sleep 10
    printf '%-24s ' "broken off"; left
    token="$(rs_csrf "$user_jar" pages/home.php)"
    zipped "collection, user" -b "$user_jar" "$rs_url/pages/collection_download.php" \
        --data-urlencode "CSRFToken=$token" -d "collection=$collection&submitted=yes&size=original"
    zipped "shared collection" -c "$tmp/k.txt" -b "$tmp/k.txt" \
        "$rs_url/pages/collection_download.php?collection=$collection&k=$ckey" \
        -d "collection=$collection&k=$ckey&submitted=yes&size=original"
    docker exec "$rs_app" sh -c "echo '$mode offline' > /tmp/c2pa_probe.mode"
    sleep 3
    jobs_mid="$(rs_sql "SELECT IFNULL(MAX(ref), 0) FROM job_queue")"
    token="$(rs_csrf "$user_jar" pages/home.php)"
    curl -s -L -o /dev/null -b "$user_jar" "$rs_url/pages/collection_download.php" \
        --data-urlencode "CSRFToken=$token" -d "collection=$collection&submitted=yes&size=original"
    docker exec -u www-data "$rs_app" php "$web/pages/tools/offline_jobs.php" >/dev/null 2>&1
    printf '%-24s job: %s; ' "offline job" \
        "$(rs_sql "SELECT status FROM job_queue WHERE ref > $jobs_mid AND type = 'collection_download'" | tr '\n' ' ')"
    left
done
