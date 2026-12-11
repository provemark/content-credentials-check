#!/usr/bin/env bash
# SPEC-025 step 1: two ways to let ResourceSpace leave one file of a
# collection as it is, with and without PHP's zip extension, and what becomes
# of an alternative file.
#
# Runs ResourceSpace's own process_collection_download() in a PHP process of
# its own in the container of the development ResourceSpace. The hooks are
# functions in that process (GlobalHook...), and the settings are changed
# there only: nothing is seen by the web site.
#
# Usage: tests/measurements/collection-copy.sh
# Leaves behind: two uploaded test resources.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials
images="$root/tests/fixtures/images"
collection=""

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    [ -n "$collection" ] && rs_api "function=delete_collection&param1=$collection" >/dev/null
    docker exec "$rs_app" rm -f /tmp/c2pa_copy.php /tmp/c2pa_copy_alt.jpg
}
trap cleanup EXIT

upload() {
    local r; r="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -dc '0-9')"
    rs_api "function=upload_multipart&param1=$r&param2=0&param3=0" -F "file=@$1" -o /dev/null
    echo "$r"
}
keep="$(upload "$images/D-signed-personal.jpg")"
other="$(upload "$images/G-signed-metadata.jpg")"
collection="$(rs_api 'function=create_collection&param1=c2pa_copy' | tr -dc '0-9')"
for r in "$keep" "$other" "$collection"; do
    [[ "$r" =~ ^[0-9]{1,8}$ ]] || { echo "no resource or collection made; nothing measured"; exit 1; }
done
docker cp -q "$images/J-signed-people-places.jpg" "$rs_app:/tmp/c2pa_copy_alt.jpg"
docker exec "$rs_app" chmod a+r /tmp/c2pa_copy_alt.jpg

script="$(mktemp)"
cat > "$script" <<'EOP'
<?php
// Arguments: the resource to leave as it is, another one, the collection,
// zip or archiver, the way (none, option, extension), one or two collections.
[, $keep, $other, $collection, $archive, $way, $runs] = $argv;
$keep = (int) $keep;
$other = (int) $other;
include '/var/www/html/include/boot.php';
include_once '/var/www/html/include/pdf_functions.php';
include_once '/var/www/html/include/csv_export_functions.php';
setup_user(get_user(1));

$exiftool_remove_existing = true; // so that writing always changes the file
$exiftool_write = true;
$use_zip_extension = $archive === 'zip';
$archiver_path = '/usr/bin';
$archiver_executable = 'tar';
$archiver_listfile_argument = '-T';
$collection_download_settings = [['name' => 'tar', 'extension' => 'tar', 'arguments' => '-cf', 'mime' => 'application/tar']];

$alternative = add_alternative_file($keep, 'alt', '', 'alt.jpg', 'jpg', 1);
$alternativePath = get_resource_path($keep, true, '', true, 'jpg', -1, 1, false, '', $alternative);
copy('/tmp/c2pa_copy_alt.jpg', $alternativePath);
$paths = [];
foreach ([$keep, $other] as $r) {
    $paths[$r] = get_resource_path($r, true, '', false, 'jpg');
}
$before = array_map(fn ($p) => hash_file('sha256', $p), $paths);
$noProcess = $exiftool_no_process;

function GlobalHookReplacedownloadfile($resource)
{
    global $way, $keep, $noProcess, $exiftool_no_process, $exiftool_write_option;
    static $option = null;
    $mine = (int) $resource['ref'] === $keep;
    if ($way === 'option') {
        $option ??= $exiftool_write_option;
        $exiftool_write_option = $mine ? false : $option;
    } elseif ($way === 'extension') {
        $exiftool_no_process = $mine ? array_merge($noProcess, [$resource['file_extension']]) : $noProcess;
    }
    return null;
}
function GlobalHookModifydownloadfile($resource = null)
{
    global $before, $keep, $p, $way, $noProcess, $exiftool_no_process;
    $ref = (int) $resource['ref'];
    $same = is_file($p) && hash_file('sha256', $p) === $before[$ref];
    echo '  ', $ref === $keep ? 'to be left as it is' : 'the other file', ': ', $same ? 'unchanged' : 'changed', PHP_EOL;
    if ($way === 'extension') {
        $exiftool_no_process = $noProcess;
    }
}
function run(array $refs, bool $write): void
{
    global $collection, $archive;
    echo ' collection, metadata ', $write ? 'written' : 'not written', PHP_EOL;
    $result = process_collection_download([
        'archiver' => $archive !== 'zip', 'collection' => (int) $collection,
        'collectiondata' => get_collection((int) $collection),
        'collection_resources' => array_map(fn ($r) => ['ref' => $r], $refs), 'size' => 'original',
        'exiftool_write_option' => $write, 'useoriginal' => true, 'id' => uniqid('Colc2pa'),
        'includetext' => false, 'text' => '', 'count_data_only_types' => 0, 'usage' => -1, 'usagecomment' => '',
        'email' => '', 'settings_id' => 0, 'include_csv_file' => false, 'include_alternatives' => true,
        'collection_download_tar' => false, 'k' => '',
    ]);
    $file = $result['path'] ?? '';
    if ($archive === 'zip' && is_file($file)) {
        $zip = new ZipArchive();
        $zip->open($file);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $hash = hash('sha256', $zip->getFromIndex($i));
            $name = array_search($hash, $GLOBALS['before'], true);
            echo '  in the zip: ', $name !== false ? 'original ' . ($name === $GLOBALS['keep'] ? 'to be left' : 'other')
                : ($hash === hash_file('sha256', '/tmp/c2pa_copy_alt.jpg') ? 'alternative' : 'a changed file'), PHP_EOL;
        }
        $zip->close();
    }
    if (is_file($file) && is_valid_rs_path($file)) {
        unlink($file);
    }
}
$option = $exiftool_write_option;
if ($runs === '1') {
    run([$other, $keep, $other], true);
} else {
    run([$other, $keep], true);
    run([$other], false);
    run([$other, $keep], false);
    run([$other], true);
}
clearstatcache();
echo ' originals: ', array_map(fn ($p) => is_file($p) ? hash_file('sha256', $p) : '', $paths) === $before ? 'the same' : 'NOT THE SAME', PHP_EOL;
echo ' alternative file in the filestore: ', is_file($alternativePath) ? 'there' : 'GONE', PHP_EOL;
echo ' settings as before: ', $option === $exiftool_write_option && $noProcess === $exiftool_no_process ? 'yes' : 'NO', PHP_EOL;
if (!is_file($alternativePath)) {
    copy('/tmp/c2pa_copy_alt.jpg', $alternativePath);
}
delete_alternative_file($keep, $alternative);
EOP
docker cp -q "$script" "$rs_app:/tmp/c2pa_copy.php"
docker exec "$rs_app" chmod a+r /tmp/c2pa_copy.php
rm -f "$script"

echo "resources $keep, $other; collection $collection"
for archive in zip archiver; do
    for way in none option extension; do
        for runs in 1 2; do
            echo "## $archive, $way, $runs"
            docker exec -u www-data -w /var/www/html/pages "$rs_app" \
                php /tmp/c2pa_copy.php "$keep" "$other" "$collection" "$archive" "$way" "$runs" 2>&1
        done
    done
done
