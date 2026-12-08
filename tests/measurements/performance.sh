#!/usr/bin/env bash
# Review item 5: how long the plugin's work takes and how much memory it
# uses on large files, in the cron scan (SPEC-006) and in the report
# (SPEC-006) of a large library. Measures only; changes no plugin code.
#
# Usage: tests/measurements/performance.sh <files|scan|report> <outdir>
#   files   makes large neutral test images (synthetic, no metadata), signs a
#           copy of each with a throw-away test signer, and measures per file
#           in the container: SHA-256, verification (time, peak memory, each
#           in its own PHP process) and ExifTool (median of 3); then upload
#           time of the largest signed JPEG with the plugin active and
#           deactivated (3 each).
#   scan    uploads 200 small fixture copies and the large files with the
#           plugin deactivated, then times one cron run with it active.
#   report  adds about 10 000, 100 000 and 300 000 synthetic resources with
#           plugin rows (refs from 1 000 000, no files; 10 % with findings
#           of real length and a map position), times the report page, the
#           CSV and the setup page, and measures peak memory in CLI runs:
#           SPEC-006's single query, SPEC-010's pages for the page and for
#           the CSV (SPEC-010 AC2); removes them again.
#
# Needs: ImageMagick 7 (magick), c2patool, openssl on the host; the
# development installation in docker/. Large files go to <outdir>, never into
# the repository. Leaves behind (files, scan): the uploaded resources.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

part="${1:?files, scan or report}"
out="${2:?output directory}"
mkdir -p "$out"
plugin=c2pa_check
images="$root/tests/fixtures/images"
jar="$out/admin.txt"
rs_login "$jar" "$username" "$password"

now() { python3 -I -c 'import time; print(time.time())'; }
since() { python3 -I -c 'import sys, time; print(f"{time.time() - float(sys.argv[1]):.2f}")' "$1"; }
upload() {  # upload <file>: prints "<ref> <seconds>"
    local ref start code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    start="$(now)"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$1" -o /dev/null -w '%{http_code}')"
    [ "$code" = "204" ] || echo "upload of $(basename "$1") into $ref returned HTTP $code" >&2
    echo "$ref $(since "$start")"
}

make_files() {
    local work="$out/work"
    mkdir -p "$work"
    # throw-away test CA and signer, as tests/fixtures/make-fixtures.sh; the keys stay in <outdir>
    printf '[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=C2PA_ResourceSpace TEST\nCN=C2PA_ResourceSpace TEST Root CA - not trusted\n[v3_ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n' > "$work/ca.cnf"
    printf '[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=C2PA_ResourceSpace TEST\nCN=C2PA_ResourceSpace TEST Signer - not trusted\n[v3_signer]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=emailProtection\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n' > "$work/signer.cnf"
    openssl ecparam -name prime256v1 -genkey -noout -out "$work/ca.key" 2>/dev/null
    openssl req -new -x509 -key "$work/ca.key" -config "$work/ca.cnf" -extensions v3_ca -days 30 -sha256 -out "$work/ca.pem" 2>/dev/null
    openssl ecparam -name prime256v1 -genkey -noout -out "$work/signer.ec.key" 2>/dev/null
    openssl pkcs8 -topk8 -nocrypt -in "$work/signer.ec.key" -out "$work/signer.key"
    openssl req -new -key "$work/signer.key" -config "$work/signer.cnf" -out "$work/signer.csr" 2>/dev/null
    openssl x509 -req -in "$work/signer.csr" -CA "$work/ca.pem" -CAkey "$work/ca.key" -CAcreateserial \
        -extfile "$work/signer.cnf" -extensions v3_signer -days 30 -sha256 -out "$work/signer.pem" 2>/dev/null
    cat "$work/signer.pem" "$work/ca.pem" > "$work/chain.pem"
    cat > "$work/manifest.json" <<EOF
{
    "claim_generator_info": [{"name": "C2PA_ResourceSpace performance measurement", "version": "1"}],
    "alg": "es256", "private_key": "$work/signer.key", "sign_cert": "$work/chain.pem",
    "title": "performance test image",
    "assertions": [{"label": "c2pa.actions", "data": {"actions": [{"action": "c2pa.created",
        "digitalSourceType": "http://cv.iptc.org/newscodes/digitalsourcetype/algorithmicMedia"}]}}]
}
EOF
    # synthetic content: a plasma pattern scaled up, with mild noise (compresses like a photo)
    magick -size 1200x800 -seed 7 plasma:fractal "$work/base.png"
    local spec name size ext opts
    for spec in "jpg-12mp 4000x3000 jpg" "jpg-24mp 6000x4000 jpg" "jpg-50mp 8660x5774 jpg" \
                "jpg-100mp 12248x8165 jpg" "png-24mp 6000x4000 png" "tif-24mp 6000x4000 tif"; do
        read -r name size ext <<< "$spec"
        [ -f "$out/$name.$ext" ] && continue
        opts=()
        [ "$ext" = jpg ] && opts=(-quality 90)
        [ "$ext" = tif ] && opts=(-compress none)
        magick "$work/base.png" -resize "$size!" -attenuate 0.4 +noise Gaussian -strip ${opts[@]+"${opts[@]}"} \
            "$out/$name.$ext"
        c2patool "$out/$name.$ext" -m "$work/manifest.json" -o "$out/$name-signed.$ext" -f >/dev/null 2>&1 \
            || echo "signing $name failed" >&2
    done
    for spec in "$out"/*.jpg "$out"/*.png "$out"/*.tif; do echo "$(wc -c < "$spec" | tr -d ' ') $spec"; done
}

measure_files() {
    local f base
    echo "file bytes sha256_s verify_s verify_peak_mib state exiftool_s"
    for f in "$out"/*.jpg "$out"/*.png "$out"/*.tif; do
        base="$(basename "$f")"
        docker cp -q "$f" "$rs_app:/tmp/perf-$base"
        # shellcheck disable=SC2016 # PHP code
        docker exec "$rs_app" php -r '
            $p = "/var/www/html/plugins/c2pa_check/include/";
            require $p . "environment.php"; require $p . "verification.php"; require $p . "privacy.php";
            c2pa_check_verifier("/var/www/html/plugins/c2pa_check/vendor");
            $file = $argv[1];
            $t = hrtime(true); hash_file("sha256", $file); $hash = (hrtime(true) - $t) / 1e9;
            $base = memory_get_peak_usage(true);
            $t = hrtime(true); $s = fopen($file, "rb"); $r = c2pa_check_verify_stream($s); fclose($s);
            $verify = (hrtime(true) - $t) / 1e9;
            $peak = (memory_get_peak_usage(true) - $base) / 1048576;
            $ex = [];
            for ($i = 0; $i < 3; $i++) {
                $t = hrtime(true); $j = c2pa_check_run_exiftool("exiftool", $file); $ex[] = (hrtime(true) - $t) / 1e9;
            }
            sort($ex);
            printf("%s %d %.3f %.3f %.1f %s %.3f\n", basename($file), filesize($file), $hash, $verify, $peak,
                $r["state"] ?? "-", $ex[1]);' "/tmp/perf-$base"
        docker exec "$rs_app" rm -f "/tmp/perf-$base"
    done
}

upload_overhead() {
    local f="$out/jpg-24mp-signed.jpg" i state
    echo "upload of $(basename "$f"), seconds per upload"
    for state in deactivate activate; do
        rs_set_plugin "$jar" "$state" "$plugin"
        for i in 1 2 3; do echo "plugin ${state}d: $(upload "$f" | cut -d' ' -f2)"; done
    done
}

scan() {
    local i ref start checked_before checked_after
    rs_set_plugin "$jar" deactivate "$plugin"
    echo "uploading 200 small copies and the large files with the plugin deactivated"
    for i in $(seq 1 100); do upload "$images/A-plain.jpg" >/dev/null; upload "$images/D-signed-personal.jpg" >/dev/null; done
    for f in "$out"/*.jpg "$out"/*.png "$out"/*.tif; do upload "$f" >/dev/null; done
    rs_set_plugin "$jar" activate "$plugin"
    checked_before="$(rs_sql 'SELECT COUNT(*) FROM c2pa_check_privacy')"
    start="$(now)"
    docker exec -u www-data "$rs_app" php /var/www/html/batch/cron.php > "$out/cron.out" 2>&1
    echo "cron run: $(since "$start") s"
    checked_after="$(rs_sql 'SELECT COUNT(*) FROM c2pa_check_privacy')"
    echo "resources checked in that run: $((checked_after - checked_before))"
    echo "not yet checked after the run: $(rs_sql "SELECT COUNT(*) FROM resource r LEFT JOIN c2pa_check_privacy p ON p.resource = r.ref WHERE r.ref > 0 AND r.archive <> 3 AND TRIM(IFNULL(r.file_extension, '')) <> '' AND p.resource IS NULL")"
}

report() {
    local n start version findings code
    version="$(rs_locked_verifier_version)"
    # Findings of real length: 5 entries, about 500 bytes (the real rows with
    # findings in this installation averaged 496 bytes).
    findings='[{\"category\":\"location\",\"where\":\"file\",\"item\":\"GPS:GPSLatitude\"},{\"category\":\"location\",\"where\":\"file\",\"item\":\"GPS:GPSLongitude\"},{\"category\":\"device_serial\",\"where\":\"file\",\"item\":\"ExifIFD:SerialNumber\"},{\"category\":\"person_name\",\"where\":\"file\",\"item\":\"IFD0:Artist\"},{\"category\":\"device_serial\",\"where\":\"manifest\",\"item\":\"stds.exif/exifEX:BodySerialNumber\"}]'
    rs_set_plugin "$jar" activate "$plugin"
    rs_sql "DELETE FROM c2pa_check_verification WHERE resource >= 1000000;
            DELETE FROM c2pa_check_privacy WHERE resource >= 1000000;
            DELETE FROM resource WHERE ref >= 1000000"
    for n in 10000 100000 300000; do
        rs_sql "INSERT INTO resource (ref, resource_type, archive, file_extension, geo_lat, geo_long)
                  SELECT 1000000 + seq, 1, 0, 'jpg', IF(seq % 10 = 0, 52.4, NULL), IF(seq % 10 = 0, 3.6, NULL)
                  FROM seq_1_to_$n WHERE 1000000 + seq NOT IN (SELECT ref FROM resource);
                INSERT IGNORE INTO c2pa_check_verification (resource, status, has_manifest, format, failure_codes, file_sha256, file_size, verifier_version, verified_at)
                  SELECT 1000000 + seq, ELT(1 + seq % 4, 'valid', 'none', 'valid', 'none'), seq % 2, 'jpeg', '[]', REPEAT('ab', 32), 12345, '$version', '2026-12-08 12:00:00'
                  FROM seq_1_to_$n;
                INSERT IGNORE INTO c2pa_check_privacy (resource, status, findings, manifest_scanned, exiftool_version, scanned_at)
                  SELECT 1000000 + seq, 'done', IF(seq % 10 = 0, '$findings', '[]'), 1, '12.76', '2026-12-08 12:00:00'
                  FROM seq_1_to_$n"
        echo "== about $n synthetic resources (+ the real ones): $(rs_sql 'SELECT COUNT(*) FROM resource WHERE ref > 0')"
        for page in "report.php" "report.php?format=csv" "setup.php"; do
            start="$(now)"
            curl -s -b "$jar" -o "$out/page.out" "$rs_url/plugins/$plugin/pages/$page"
            echo "$page: $(since "$start") s, $(wc -c < "$out/page.out" | tr -d ' ') bytes"
        done
        # Peak memory above the start, each way in its own PHP process:
        # SPEC-006's single query (kept for comparison), SPEC-010's pages for
        # the page, and SPEC-010's CSV into php://temp as pages/report.php does.
        for code in single page csv; do
            # shellcheck disable=SC2016 # PHP code
            docker exec -u www-data "$rs_app" php -r '
                include "/var/www/html/include/boot.php";
                require "/var/www/html/plugins/c2pa_check/include/report.php";
                require "/var/www/html/plugins/c2pa_check/include/report_data.php";
                // The peak of boot.php lies above what the report adds, so the
                // peak is reset first and measured above the current use.
                memory_reset_peak_usage();
                $base = memory_get_usage(); $t = hrtime(true);
                if ($argv[1] === "single") {
                    $rows = c2pa_check_report_rows_data();
                    $r = c2pa_check_report_build($rows ?? []);
                    $csv = c2pa_check_report_csv($r["list"]);
                    $listed = count($r["list"]);
                } elseif ($argv[1] === "page") {
                    $r = c2pa_check_report_stream("c2pa_check_report_rows_page", 1000, 1000);
                    $listed = $r === null ? -1 : $r["listed"];
                } else {
                    $out = fopen("php://temp/maxmemory:2097152", "w+");
                    $ok = c2pa_check_report_csv_write("c2pa_check_report_rows_page", 1000, $out);
                    $listed = $ok ? substr_count((string) stream_get_contents($out, -1, 0), "\r\n") - 1 : -1;
                }
                printf("CLI %s: listed %d, %.2f s, peak +%.1f MiB\n", $argv[1], $listed,
                    (hrtime(true) - $t) / 1e9, (memory_get_peak_usage() - $base) / 1048576);' "$code"
        done
    done
    rs_sql "DELETE FROM c2pa_check_verification WHERE resource >= 1000000;
            DELETE FROM c2pa_check_privacy WHERE resource >= 1000000;
            DELETE FROM resource WHERE ref >= 1000000"
    echo "removed; resources >= 1000000 left: $(rs_sql 'SELECT COUNT(*) FROM resource WHERE ref >= 1000000')"
}

case "$part" in
    files) make_files; measure_files; upload_overhead ;;
    scan) scan ;;
    report) report ;;
    *) echo "unknown part: $part" >&2; exit 2 ;;
esac
rm -f "$jar"
