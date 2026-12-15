#!/usr/bin/env bash
# SPEC-033 AC10: how long the groups, a page of 100 and marking 100 take in a
# library of 100 000 resources to review, and how much memory, next to the
# report without its list. In a throw-away MariaDB of the development
# installation's version, with only the table definitions copied from it; its
# data is not read or changed. The plugin's own queries and code run, through
# a small stand-in for ResourceSpace: access, titles and the addresses of
# previews cost nothing here. tests/integration/review-many.sh times a page
# of 100 with the real ones.
#
# Usage: tests/measurements/review-many.sh
# Needs the development installation running. Leaves nothing behind.

set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

name=c2pa-measure-db
resources=100000
tmp="$(mktemp -d)"
trap 'docker rm -f "$name" >/dev/null 2>&1; rm -rf "$tmp"' EXIT

docker run -d --name "$name" -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 -e MARIADB_DATABASE=measure \
    "$(docker inspect "$rs_db" --format '{{.Config.Image}}')" >/dev/null
for _ in $(seq 1 60); do
    docker exec "$name" mariadb -h127.0.0.1 -uroot measure -e 'SELECT 1' >/dev/null 2>&1 && break
    sleep 1
done
docker exec "$rs_db" mariadb-dump --no-data -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" \
    resource c2pa_check_verification c2pa_check_privacy c2pa_check_review c2pa_check_link > "$tmp/tables.sql"
docker exec -i "$name" mariadb -uroot measure < "$tmp/tables.sql"

# Every resource has findings to review, in 24 groups: six sets of kinds, two
# verdicts, and the map position copied or not
found() { printf '{\\"category\\":\\"%s\\",\\"where\\":\\"%s\\",\\"item\\":\\"ExifIFD:SerialNumber\\"}' "$1" "$2"; }
a="$(found location file),$(found location file)"; b="$(found device_serial file)"; c="$(found person_name file)"
d="$(found device_serial manifest)"; e="$(found rights file)"; f="$(found maker_note file)"
docker exec -i "$name" mariadb -uroot measure <<SQL
INSERT INTO resource (ref, resource_type, archive, file_extension, has_image, preview_extension, geo_lat, geo_long)
  SELECT seq, 1, 0, 'jpg', 1, 'jpg', IF(seq % 2, 52.4, NULL), IF(seq % 2, 3.6, NULL) FROM seq_1_to_$resources;
INSERT INTO c2pa_check_verification (resource, status, has_manifest, format, failure_codes, file_sha256, file_size, verifier_version, verified_at)
  SELECT seq, IF(seq % 7, 'valid', 'invalid'), 1, 'jpeg', '[]', REPEAT('ab', 32), 12345, 'x', '2026-12-15 12:00:00' FROM seq_1_to_$resources;
INSERT INTO c2pa_check_privacy (resource, status, findings, manifest_scanned, exiftool_version, scanned_at)
  SELECT seq, 'done', ELT(1 + (seq DIV 2) % 6, '[$a,$b,$c,$d]', '[$a]', '[$a,$c]', '[$a,$b,$d]', '[$a,$c,$e]', '[$a,$b,$f]'),
    1, '12.76', '2026-12-15 12:00:00' FROM seq_1_to_$resources;
ANALYZE TABLE resource, c2pa_check_verification, c2pa_check_privacy, c2pa_check_review;
SQL

cat > "$tmp/measure.php" <<'EOF2'
<?php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('127.0.0.1', 'root', '', 'measure');
function ps_query($sql, array $parameters = [], $cache = '', $fetchrows = -1, $dbstruct = true): array
{
    $types = '';
    $values = [];
    for ($i = 0; $i < count($parameters); $i += 2) {
        $types .= $parameters[$i];
        $values[] = $parameters[$i + 1];
    }
    $statement = $GLOBALS['db']->prepare($sql);
    if ($values !== []) {
        $statement->bind_param($types, ...$values);
    }
    $statement->execute();
    $result = $statement->get_result();
    return $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
}
function checkperm($permission): bool { return true; }
function get_resource_access($resource): int { return 0; }
function get_data_by_field($resource, $field) { return 'A title'; }
function i18n_get_translated($text) { return $text; }
function get_resource_path($ref, ...$rest): string { return "/filestore/$ref.jpg"; }
function escape($text) { return htmlspecialchars($text, ENT_QUOTES); }
require '/plugin/include/database.php';
require '/plugin/include/report.php';
require '/plugin/include/report_data.php';
require '/plugin/include/review_many.php';
require '/plugin/include/review_many_data.php';
require '/plugin/include/review.php';
require '/plugin/include/review_data.php';
$resource_deletion_state = 3;
$view_title_field = 8;
[, $way, $group] = $argv;
$boxes = [];
if ($way === 'mark') {
    // what the form would send: the first page of the group
    $items = c2pa_check_review_many_group(null, 'general', $group, 0)['items'];
    $boxes = array_map(static fn (array $item): string => $item['ref'] . '-' . $item['token'], $items);
}
memory_reset_peak_usage();
$base = memory_get_usage();
$start = hrtime(true);
$said = '';
if ($way === 'report') {
    $report = c2pa_check_report_stream(static function (int $after, int $limit): ?array {
        $rows = c2pa_check_report_rows_page($after, $limit, null);
        return $rows === null ? null : c2pa_check_report_rows_marked($rows);
    }, 1000, 0);
    $said = $report['to_review'] . ' to review';
} elseif ($way === 'groups') {
    $groups = c2pa_check_review_many_groups(null, 'general');
    $said = count($groups) . ' groups of ' . array_sum(array_column($groups, 'count'));
} elseif ($way === 'first') {
    $said = c2pa_check_review_many_groups(null, 'general')[0]['id'];
} elseif ($way === 'page') {
    $page = c2pa_check_review_many_group(null, 'general', $group, 0);
    $said = count($page['items']) . ' of ' . $page['group']['count'];
} else {
    $done = c2pa_check_review_many_post(true, 'POST', ['action' => 'mark', 'ticked' => $boxes], '1');
    $said = $done['outcome'] . ' ' . $done['marked'];
}
$time = (hrtime(true) - $start) / 1e9;
if ($way === 'first') {
    exit($said);
}
printf("%s: %s, %.3f s, peak +%.1f MiB\n", $way, $said, $time, (memory_get_peak_usage() - $base) / 1048576);
EOF2
run() {
    docker run --rm -i --network "container:$name" -v "$root/plugin/c2pa_check:/plugin:ro" \
        --entrypoint php docker-resourcespace -- "$@" < "$tmp/measure.php"
}
measure() {
    local group
    group="$(run first -)"
    echo "--- $1"
    for _ in 1 2 3 4 5; do
        for way in report groups page mark; do run "$way" "$group"; done
    done
}
measure "no marks"
# The same with a mark on each that no longer counts: another file since
docker exec "$name" mariadb -uroot measure -e "REPLACE INTO c2pa_check_review
    (resource, file_sha256, places, map_copied, verdict, reviewed_by, reviewed_at, together)
    SELECT seq, REPEAT('cd', 32), 'location:file;device_serial:file+manifest;person_name:file', 1, 'valid', 1,
        '2026-12-14 12:00:00', 100 FROM seq_1_to_$resources; ANALYZE TABLE c2pa_check_review" >/dev/null
measure "a mark on each that no longer counts"
