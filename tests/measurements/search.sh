#!/usr/bin/env bash
# SPEC-024 AC8: how long the plugin's searches take in a library of 100 000
# resources. In a throw-away MariaDB of the development installation's
# version, with only the table definitions copied from it; its data is not
# read or changed. The plugin's own query runs, with the columns, filter and
# order of ResourceSpace around it, and the count that ResourceSpace adds.
#
# Usage: tests/measurements/search.sh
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
    resource resource_type c2pa_check_verification c2pa_check_privacy > "$tmp/tables.sql"
docker exec -i "$name" mariadb -uroot measure < "$tmp/tables.sql"

# As tests/measurements/collection-report.sh: findings of about 500 bytes in
# one resource in ten, here in all of them for the second half of the runs.
findings='[{\"category\":\"location\",\"where\":\"file\",\"item\":\"GPS:GPSLatitude\"},{\"category\":\"location\",\"where\":\"file\",\"item\":\"GPS:GPSLongitude\"},{\"category\":\"device_serial\",\"where\":\"file\",\"item\":\"ExifIFD:SerialNumber\"},{\"category\":\"person_name\",\"where\":\"file\",\"item\":\"IFD0:Artist\"},{\"category\":\"device_serial\",\"where\":\"manifest\",\"item\":\"stds.exif/exifEX:BodySerialNumber\"}]'
docker exec -i "$name" mariadb -uroot measure <<EOF
INSERT INTO resource_type (ref, name) VALUES (1, 'Photo');
INSERT INTO resource (ref, resource_type, archive, file_extension, creation_date)
  SELECT seq, 1, 0, 'jpg', '2026-12-08' + INTERVAL seq MINUTE FROM seq_1_to_$resources;
INSERT INTO c2pa_check_verification (resource, status, has_manifest, format, failure_codes, file_sha256, file_size, verifier_version, verified_at)
  SELECT seq, ELT(1 + seq % 3, 'valid', 'none', 'invalid'), seq % 2, 'jpeg', '[]', REPEAT('ab', 32), 12345, 'x', '2026-12-08 12:00:00' FROM seq_1_to_$resources;
INSERT INTO c2pa_check_privacy (resource, status, findings, manifest_scanned, exiftool_version, scanned_at)
  SELECT seq, 'done', IF(seq % 10 = 0, '$findings', '[]'), 1, '12.76', '2026-12-08 12:00:00' FROM seq_1_to_$resources;
ANALYZE TABLE resource, c2pa_check_verification, c2pa_check_privacy;
EOF

cat > "$tmp/measure.php" <<'EOF'
<?php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('127.0.0.1', 'root', '', 'measure');
final class PreparedStatementQuery
{
    public function __construct(public $sql = '', public $parameters = []) {}
}
function checkperm($perm) { return true; }
function ps_query($sql, array $parameters = [], $cache = '', $fetchrows = -1, $dbstruct = true): array
{
    $types = '';
    $values = [];
    for ($i = 0; $i < count($parameters); $i += 2) {
        $types .= $parameters[$i];
        $values[] = $parameters[$i + 1];
    }
    $statement = $GLOBALS['db']->prepare($sql);
    $statement->bind_param($types, ...$values);
    $statement->execute();
    return $statement->get_result()->fetch_all(MYSQLI_ASSOC);
}
require '/plugin/include/search.php';
// the columns, filter and order of do_search() and set_search_order_by() for an administrator
$columns = 'r.ref, r.resource_type, r.has_image, r.is_transcoding, r.creation_date, r.rating, r.user_rating, '
    . 'r.user_rating_count, r.user_rating_total, r.file_extension, r.preview_extension, r.image_red, r.image_green, '
    . 'r.image_blue, r.thumb_width, r.thumb_height, r.archive, r.access, r.colour_key, r.created_by, r.file_modified, '
    . 'r.file_checksum, r.request_count, r.new_hit_count, r.expiry_notification_sent, r.preview_tweaks, r.file_path, '
    . 'r.modified, r.file_size, null group_access, null user_access, r.access resultant_access, rty.order_by';
$search = $argv[1];
$start = hrtime(true);
$query = c2pa_check_search_query($search, new PreparedStatementQuery($columns),
    new PreparedStatementQuery('JOIN resource_type AS rty ON r.resource_type = rty.ref'),
    new PreparedStatementQuery('archive IN (?) AND r.ref>0', ['i', 0]));
$with = static fn (string $order): string =>
    str_replace(['[GROUP_BY_SQL]', '[ORDER_BY_SQL]'], ['GROUP BY r.ref', $order], $query->sql);
$rows = ps_query($with('ORDER BY score desc, user_rating desc, r.ref desc') . ' LIMIT 0,48', $query->parameters);
$total = ps_query('SELECT COUNT(*) AS value FROM (' . $with('') . ') AS count_select', $query->parameters)[0]['value'];
printf("%s: %d found, %d shown, %.3f s\n", $search, $total, count($rows), (hrtime(true) - $start) / 1e9);
EOF
run() {
    docker run --rm -i --network "container:$name" -v "$root/plugin/c2pa_check:/plugin:ro" \
        --entrypoint php docker-resourcespace -- "$@" < "$tmp/measure.php"
}
for library in "one in ten" "all"; do
    echo "# findings in $library"
    for search in '!c2pahigh' '!c2pamedium' '!c2palow' '!c2pakind:location' '!c2pakind:identity' '!c2painvalid'; do
        for _ in 1 2 3 4 5; do run "$search"; done
    done
    docker exec "$name" mariadb -uroot measure -e \
        "UPDATE c2pa_check_privacy SET findings = '$findings'; ANALYZE TABLE c2pa_check_privacy" >/dev/null
done
