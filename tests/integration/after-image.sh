#!/usr/bin/env bash
# SPEC-021 step 1 against the development ResourceSpace in docker/: an
# uploaded photo with text, a ZIP or (the start of) a video after the image
# gets the finding "after_image"; the photo itself does not; the stored
# original does not change; nothing of the data is stored or logged.
#
# Usage: tests/integration/after-image.sh
# Leaves behind: the uploaded test resources and their rows. The plugin ends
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
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }
not() { ! "$@"; }

cleanup() {
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
upload() {
    local ref code
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -d '"')"
    code="$(rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" \
        -F "file=@$1" -o /dev/null -w '%{http_code}')"
    [ "$code" = "204" ] || fail "upload of $(basename "$1") into $ref returned HTTP $code"
    echo "$ref"
}
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }
stored_sha() {
    # shellcheck disable=SC2016 # PHP code
    docker exec -u www-data "$rs_app" php -r '
        include "/var/www/html/include/boot.php";
        echo hash_file("sha256", get_resource_path((int) $argv[1], true, "", false, "jpg"));' "$1"
}
findings() { rs_sql "SELECT CONCAT(status, ' ', findings) FROM c2pa_check_privacy WHERE resource = $1"; }
count() { findings "$1" | grep -o '"category":"after_image","where":"file","item":"after_image"' | grep -c .; }

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "0.1"
log_start="$(log_lines)"

printf 'SECRET-AFTER-THE-IMAGE, a neutral test text' > "$tmp/text"
python3 -I -c 'import sys, zipfile; zipfile.ZipFile(sys.argv[1], "w").writestr("SECRET-AFTER-THE-IMAGE.txt", "x")' "$tmp/zip"
printf '\0\0\0\030ftypmp42\0\0\0\0mp42isomSECRET-AFTER-THE-IMAGE' > "$tmp/video"
for kind in text zip video; do
    for image in A-plain D-signed-personal; do
        cat "$images/$image.jpg" "$tmp/$kind" > "$tmp/$image-$kind.jpg"
        ref="$(upload "$tmp/$image-$kind.jpg")"
        check "AC1 $image with $kind: one finding" eq "$(count "$ref")" "1"
        check "AC7 $image with $kind: nothing of the data stored" not grep -q 'SECRET\|ftyp\|bytes' <<< "$(findings "$ref")"
        check "AC7 $image with $kind: the original is unchanged" eq "$(stored_sha "$ref")" "$(sha "$tmp/$image-$kind.jpg")"
    done
done
for image in A-plain D-signed-personal H-maker-note; do
    ref="$(upload "$images/$image.jpg")"
    check "AC1 $image as it is: scanned" grep -q '^done ' <<< "$(findings "$ref")"
    check "AC1 $image as it is: no finding" eq "$(count "$ref")" "0"
done
head -c 9000 "$images/A-plain.jpg" > "$tmp/broken.jpg"
ref="$(upload "$tmp/broken.jpg")"
check "AC4 a JPEG that ends too soon: scanned, no finding" eq "$(findings "$ref")" "done []"

new_log="$(new_log_lines "$log_start")"
check "AC7 nothing of the data in the log" not grep -q 'SECRET' <<< "$new_log"
# ImageMagick, which ResourceSpace runs, complains about the broken JPEG
new_log="$(grep -vE '^(identify|convert): .*(Premature end|premature end)' <<< "$new_log")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
