#!/usr/bin/env bash
# SPEC-026 step 1: where a warning can go, which sizes keep personal data,
# whether a collection's download can say that files are left out, and
# whether a shared collection and an offline job pass the same hooks, and
# who an offline job of a shared collection runs as (SPEC-026 step 3).
#
# A temporary plugin, c2pa_probe, is put in the container of the development
# ResourceSpace. Its hooks write a line to /tmp/c2pa_probe.log, with who is
# logged in, and put a marked element in the page where they may. It
# changes nothing, except that it turns on the offline job queue while
# /tmp/c2pa_probe.mode says "offline". On exit the plugin, the collection,
# the share links, the jobs it made and their archives are removed.
#
# Usage: tests/measurements/download-warning.sh
# Leaves behind: three uploaded test resources per run.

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
refs=""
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
    # the archives that the downloads of section 4 and 5 left in ResourceSpace's temporary folder
    docker exec "$rs_app" find "$web/filestore/tmp" -name '*.zip' -newer /tmp/c2pa_probe.start -delete
    rs_sql "DELETE FROM external_access_keys WHERE access_key IN ('$key', '$ckey')"
    rs_sql "DELETE FROM job_queue WHERE ref > $jobs_before"
    docker exec "$rs_app" rm -rf "$web/plugins/c2pa_probe" /tmp/c2pa_probe.mode /tmp/c2pa_probe.log \
        /tmp/c2pa_probe_size.jpg /tmp/c2pa_probe_findings.php /tmp/c2pa_probe.start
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
function c2pa_probe_log(string $hook, $ref = ''): void
{
    $who = 'user=' . (int) ($GLOBALS['userref'] ?? 0)
        . ' admin=' . (function_exists('checkperm') && checkperm('a') ? 'yes' : 'no')
        . ' k=' . ((string) ($GLOBALS['k'] ?? '') === '' ? 'no' : 'yes')
        . ' cli=' . (PHP_SAPI === 'cli' ? 'yes' : 'no');
    file_put_contents('/tmp/c2pa_probe.log', "$hook ref=$ref $who\n", FILE_APPEND);
}
function HookC2pa_probeAllModifydownloadpath() { c2pa_probe_log('modifydownloadpath', $GLOBALS['ref'] ?? ''); }
function HookC2pa_probeAllReplacedownloadfile($resource) { c2pa_probe_log('replacedownloadfile', $resource['ref'] ?? ''); }
function HookC2pa_probeAllCollectiondownloadmessage()
{
    c2pa_probe_log('collectiondownloadmessage');
    echo '<div id="c2pa-probe-collection"></div>';
}
EOF
cat > "$tmp/c2pa_probe/hooks/view.php" <<'EOF'
<?php
function HookC2pa_probeViewRenderbeforerecorddownload()
{
    c2pa_probe_log('renderbeforerecorddownload', $GLOBALS['ref'] ?? '');
    echo '<div id="c2pa-probe-warning"></div>';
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
for f in D-signed-personal.jpg B-exif-personal.jpg J-signed-people-places.jpg; do
    r="$(upload "$images/$f")"
    [[ "$r" =~ ^[0-9]{1,8}$ ]] || { echo "no resource made; nothing measured"; exit 1; }
    refs="$refs $r"
done
refs="${refs# }"
first="${refs%% *}"
collection="$(rs_api 'function=create_collection&param1=c2pa_probe' | tr -dc '0-9')"
[[ "$collection" =~ ^[0-9]{1,8}$ ]] || { echo "no collection made; nothing measured"; collection=""; exit 1; }
for r in $refs; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
    rs_sql "INSERT INTO external_access_keys (resource, access_key, collection, user, usergroup, access, expires, date)
        VALUES ($r, '$ckey', $collection, 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
done
rs_sql "INSERT INTO user_collection (user, collection)
    SELECT ref, $collection FROM user WHERE username = 'c2pa_test_user'"
# ResourceSpace keeps the collections a user may open in a cache for 30 minutes ('collection_access'
# and the user) and clears it when its own functions share a collection; SQL did here.
docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    clear_query_cache('collection_access' . $(rs_sql "SELECT ref FROM user WHERE username = 'c2pa_test_user'"));"
rs_sql "INSERT INTO external_access_keys (resource, access_key, user, usergroup, access, expires, date)
    VALUES ($first, '$key', 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
echo "resources $refs; collection $collection"

hooks() { docker exec "$rs_app" sh -c 'sort /tmp/c2pa_probe.log | uniq -c | sed -E "s/ +/ /g"; : > /tmp/c2pa_probe.log'; }
# where <file>: whether the marked element is there, and before the download options
where() {
    python3 -I - "$1" <<'PY'
import sys
html = open(sys.argv[1], encoding="utf-8", errors="replace").read()
mark, options = html.find('id="c2pa-probe-warning"'), html.find('id="RecordDownloadTabContainer"')
print("element:", "no" if mark < 0 else "yes",
      "| download options:", "no" if options < 0 else "yes",
      "| element first:", "-" if mark < 0 or options < 0 else ("yes" if mark < options else "no"))
PY
}

echo
echo "## 1. The resource page"
view() {
    local label="$1"; shift
    curl -s -o "$tmp/view.html" -w '' "$@"
    printf '%-28s %s\n' "$label" "$(where "$tmp/view.html")"
    hooks
}
view "administrator" -b "$jar" "$rs_url/pages/view.php?ref=$first"
view "user" -b "$user_jar" "$rs_url/pages/view.php?ref=$first"
view "share link" "$rs_url/pages/view.php?ref=$first&k=$key"
view "shared collection" "$rs_url/pages/view.php?ref=$first&k=$ckey"

echo
echo "## 2. Which sizes keep personal data (categories the plugin finds)"
cat > "$tmp/findings.php" <<'PHP'
<?php
include '/var/www/html/include/boot.php';
require_once '/var/www/html/plugins/c2pa_check/include/privacy.php';
$json = c2pa_check_run_exiftool(get_utility_path('exiftool'), $argv[1]);
$found = is_array($json) ? array_unique(array_column(c2pa_check_file_findings($json), 'category')) : ['(not read)'];
sort($found);
echo $found === [] ? '-' : implode(' ', $found);
PHP
docker cp -q "$tmp/findings.php" "$rs_app:/tmp/c2pa_probe_findings.php"
for r in $refs; do
    line="resource $r:"
    for size in "" scr pre thm col; do
        code="$(curl -s -o "$tmp/size.jpg" -w '%{http_code}' -b "$jar" "$rs_url/pages/download.php?ref=$r&ext=jpg&size=$size")"
        if [ "$code" != 200 ] || ! grep -q JPEG <<< "$(file "$tmp/size.jpg")"; then
            line="$line  [${size:-original}: HTTP $code, no image]"; continue
        fi
        docker cp -q "$tmp/size.jpg" "$rs_app:/tmp/c2pa_probe_size.jpg"
        docker exec "$rs_app" chmod a+r /tmp/c2pa_probe_size.jpg
        line="$line  [${size:-original}: $(docker exec -u www-data "$rs_app" php /tmp/c2pa_probe_findings.php /tmp/c2pa_probe_size.jpg 2>/dev/null)]"
    done
    echo "$line"
done
hooks >/dev/null

echo
echo "## 3. The page of a collection's download"
page() {
    local label="$1"; shift
    curl -s -o "$tmp/page.html" "$@"
    printf '%-28s element: %s\n' "$label" "$(grep -q 'id="c2pa-probe-collection"' "$tmp/page.html" && echo yes || echo no)"
    hooks
}
page "user" -b "$user_jar" "$rs_url/pages/collection_download.php?collection=$collection"
page "shared collection" "$rs_url/pages/collection_download.php?collection=$collection&k=$ckey"

echo
echo "## 4. Downloading a shared collection"
code="$(curl -s -L -o "$tmp/c.zip" -w '%{http_code}' -c "$tmp/k.txt" -b "$tmp/k.txt" \
    "$rs_url/pages/collection_download.php?collection=$collection&k=$ckey" \
    -d "collection=$collection&k=$ckey&submitted=yes&size=original")"
echo "HTTP $code, $(unzip -l "$tmp/c.zip" 2>/dev/null | tail -1 | sed -E 's/ +/ /g' || echo 'no zip')"
hooks

echo
echo "## 5. A collection's download as an offline job"
docker exec "$rs_app" sh -c 'echo offline > /tmp/c2pa_probe.mode'
sleep 3
token="$(rs_csrf "$user_jar" pages/home.php)"
curl -s -L -o /dev/null -b "$user_jar" "$rs_url/pages/collection_download.php" \
    --data-urlencode "CSRFToken=$token" -d "collection=$collection&submitted=yes&size=original"
echo "jobs made: $(rs_sql "SELECT COUNT(*) FROM job_queue WHERE ref > $jobs_before AND type = 'collection_download'")"
hooks
docker exec -u www-data "$rs_app" php "$web/pages/tools/offline_jobs.php" >/dev/null 2>&1
echo "job status: $(rs_sql "SELECT status FROM job_queue WHERE ref > $jobs_before AND type = 'collection_download'" | tr '\n' ' ')"
hooks

echo
echo "## 6. A shared collection's download as an offline job"
jobs_mid="$(rs_sql "SELECT IFNULL(MAX(ref), 0) FROM job_queue")"
curl -s -L -o /dev/null -c "$tmp/k6.txt" -b "$tmp/k6.txt" \
    "$rs_url/pages/collection_download.php?collection=$collection&k=$ckey" \
    -d "collection=$collection&k=$ckey&submitted=yes&size=original"
echo "jobs made: $(rs_sql "SELECT COUNT(*) FROM job_queue WHERE ref > $jobs_mid AND type = 'collection_download'")," \
    "for user: $(rs_sql "SELECT user FROM job_queue WHERE ref > $jobs_mid AND type = 'collection_download'" | tr '\n' ' ')," \
    "with the share link in its data: $(rs_sql "SELECT COUNT(*) FROM job_queue WHERE ref > $jobs_mid AND job_data LIKE '%$ckey%'")"
hooks
docker exec -u www-data "$rs_app" php "$web/pages/tools/offline_jobs.php" >/dev/null 2>&1
echo "job status: $(rs_sql "SELECT status FROM job_queue WHERE ref > $jobs_mid AND type = 'collection_download'" | tr '\n' ' ')"
hooks
docker exec "$rs_app" sh -c ': > /tmp/c2pa_probe.mode'
