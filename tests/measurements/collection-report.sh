#!/usr/bin/env bash
# SPEC-020 AC9: how long the report of one collection takes and how much
# memory it uses, next to the report of the whole library; SPEC-022 AC10: and
# with a mark on every resource. In a throw-away
# MariaDB of the development installation's version, with only the table
# definitions copied from it; its data is not read or changed. The plugin's
# own queries and code run, through a small stand-in for ps_query().
#
# Usage: tests/measurements/collection-report.sh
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
    resource collection collection_resource c2pa_check_verification c2pa_check_privacy c2pa_check_review > "$tmp/tables.sql"
docker exec -i "$name" mariadb -uroot measure < "$tmp/tables.sql"

# Findings of real length in one resource in ten, as tests/measurements/performance.sh
findings='[{\"category\":\"location\",\"where\":\"file\",\"item\":\"GPS:GPSLatitude\"},{\"category\":\"location\",\"where\":\"file\",\"item\":\"GPS:GPSLongitude\"},{\"category\":\"device_serial\",\"where\":\"file\",\"item\":\"ExifIFD:SerialNumber\"},{\"category\":\"person_name\",\"where\":\"file\",\"item\":\"IFD0:Artist\"},{\"category\":\"device_serial\",\"where\":\"manifest\",\"item\":\"stds.exif/exifEX:BodySerialNumber\"}]'
# Collection 1: 1000 resources spread over the library. Collection 2: all of
# them. 3 to 52: 1000 each, so that the table is not only about these two.
docker exec -i "$name" mariadb -uroot measure <<EOF
INSERT INTO resource (ref, resource_type, archive, file_extension, geo_lat, geo_long)
  SELECT seq, 1, 0, 'jpg', IF(seq % 10 = 0, 52.4, NULL), IF(seq % 10 = 0, 3.6, NULL) FROM seq_1_to_$resources;
INSERT INTO c2pa_check_verification (resource, status, has_manifest, format, failure_codes, file_sha256, file_size, verifier_version, verified_at)
  SELECT seq, ELT(1 + seq % 2, 'valid', 'none'), seq % 2, 'jpeg', '[]', REPEAT('ab', 32), 12345, 'x', '2026-12-08 12:00:00' FROM seq_1_to_$resources;
INSERT INTO c2pa_check_privacy (resource, status, findings, manifest_scanned, exiftool_version, scanned_at)
  SELECT seq, 'done', IF(seq % 10 = 0, '$findings', '[]'), 1, '12.76', '2026-12-08 12:00:00' FROM seq_1_to_$resources;
INSERT INTO collection_resource (collection, resource) SELECT 1, seq * 100 - IF(seq % 2, 1, 0) FROM seq_1_to_1000;
INSERT INTO collection_resource (collection, resource) SELECT 2, seq FROM seq_1_to_$resources;
INSERT INTO collection_resource (collection, resource)
  SELECT c.seq, r.seq * 100 - c.seq FROM seq_3_to_52 c JOIN seq_1_to_1000 r;
INSERT INTO c2pa_check_review (resource, file_sha256, places, map_copied, verdict, reviewed_by, reviewed_at)
  SELECT seq, REPEAT('ab', 32), 'location:file;device_serial:file+manifest;person_name:file', 1,
    ELT(1 + seq % 2, 'valid', 'none'), 1, '2026-12-11 12:00:00' FROM seq_1_to_$resources;
ANALYZE TABLE resource, collection_resource, c2pa_check_verification, c2pa_check_privacy, c2pa_check_review;
EOF

cat > "$tmp/measure.php" <<'EOF'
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
    return $statement->get_result()->fetch_all(MYSQLI_ASSOC);
}
require '/plugin/include/report.php';
require '/plugin/include/report_data.php';
$resource_deletion_state = 3;
[, $label, $collection, $way] = $argv;
$collection = $collection === '-' ? null : (int) $collection;
$page = static fn (int $after, int $limit): ?array => c2pa_check_report_rows_page($after, $limit, $collection);
// "-marks": as pages/report.php reads them since SPEC-022, with every listed resource reviewed
$marks = str_ends_with($way, '-marks') ? c2pa_check_report_rows_marked(...) : static fn (array $rows): array => $rows;
memory_reset_peak_usage();
$base = memory_get_usage();
$start = hrtime(true);
if (str_starts_with($way, 'page')) {
    $scope = c2pa_check_report_scope($collection);
    $report = c2pa_check_report_with_marks($page, $marks, static fn ($p) => c2pa_check_report_stream($p, 1000, 1000))[0];
    $listed = $report['listed'] ?? -1;
    $in = $scope['in_scope'] ?? -1;
} else {
    $out = fopen('php://temp/maxmemory:2097152', 'w+');
    $ok = c2pa_check_report_with_marks($page, $marks, static fn ($p) => c2pa_check_report_csv_write($p, 1000, $out))[0];
    $listed = $ok ? substr_count((string) stream_get_contents($out, -1, 0), "\r\n") - 1 : -1;
    $in = '-';
}
printf("%s, %s: %s resources, %d listed, %s reviewed, %.3f s, peak +%.1f MiB\n", $label, $way, $in, $listed, $report['reviewed'] ?? '-',
    (hrtime(true) - $start) / 1e9, (memory_get_peak_usage() - $base) / 1048576);
EOF
run() {
    docker run --rm -i --network "container:$name" -v "$root/plugin/c2pa_check:/plugin:ro" \
        --entrypoint php docker-resourcespace -- "$@" < "$tmp/measure.php"
}
for way in page page-marks csv csv-marks; do
    for _ in 1 2 3 4 5; do
        run "whole library" - "$way"
        run "collection of 1000" 1 "$way"
        run "collection of all $resources" 2 "$way"
    done
done

# Every resource listed and reviewed, not one in ten
docker exec "$name" mariadb -uroot measure -e \
    "UPDATE c2pa_check_privacy SET findings = '$findings'; ANALYZE TABLE c2pa_check_privacy" >/dev/null
for _ in 1 2 3; do
    for way in page page-marks csv-marks; do
        run "whole library, all listed" - "$way"
    done
done
