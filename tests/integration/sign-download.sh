#!/usr/bin/env bash
# SPEC-029 step 4 against the development ResourceSpace in docker/: the
# choice "clean and sign", saved only while signing works (AC1); the
# download of one original of a file to review as a cleaned copy signed
# with the configured certificate, by a user and through a share link
# (AC3); blocked when signing stops working or fails (AC1, AC5); a
# collection's zip with signed copies (AC6); nothing left behind (AC7);
# what the resource page and the setup page say (AC8).
#
# The test signer is made on the host, its names marked TEST, and copied
# into the container outside the web folder; the paths are temporary
# marked lines in docker/config.php.
#
# Usage: tests/integration/sign-download.sh
# Needs on the host: c2patool, ImageMagick 7 and ExifTool.
# Leaves behind: four test resources. Restores config.php and the settings
# (profile General, unchanged downloads off, downloads off). The plugin
# ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
config="$root/docker/config.php"
marker='// c2pa_check integration test SPEC-029 step 4'
keys=/tmp/c2pa-test-sign-download   # in the container, outside the web folder
tool=/usr/local/bin/c2patool
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
setup_url="$rs_url/plugins/$plugin/pages/setup.php"
key="c2pa$(openssl rand -hex 3)"
ckey="c2pa$(openssl rand -hex 3)"
persons_read_only="$(rs_sql "SELECT read_only FROM resource_type_field WHERE ref = 29")"
collection=""
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "     got: '$1'"; return 1; }; }

# set_config "<PHP lines>": replace the marked lines; prints nothing of config.php
set_config() {
    python3 -I - "$config" "$marker" "$1" <<'EOF'
import sys
path, marker, php = sys.argv[1:4]
text = open(path).read()
kept = "".join(l for l in text.splitlines(True) if marker not in l)
if php:
    kept = kept.rstrip("\n") + "\n" + "".join(f"{s.strip()}; {marker}\n" for s in php.split(";") if s.strip())
open(path, "w").write(kept)
EOF
    sleep 3  # opcache.revalidate_freq is 2 s in the image: let Apache see the change
}
configure() { set_config "\$c2pa_check_c2patool = '$1'; \$c2pa_check_sign_chain = '$keys/org-chain.pem'; \$c2pa_check_sign_key = '$keys/org.key'"; }

# save <cookie-jar> <field=value>...: the setup form, with the token; prints the HTTP code
save() {
    local jar="$1" token args=(); shift
    token="$(rs_csrf "$jar" pages/home.php)"
    for field in "$@"; do args+=(--data-urlencode "$field"); done
    curl -s -b "$jar" -o "$tmp/saved.html" -w '%{http_code}' "$setup_url" "${args[@]}" \
        --data-urlencode "CSRFToken=$token"
}
guard() { rs_sql "SELECT IFNULL(JSON_UNQUOTE(JSON_EXTRACT(config_json, '$.c2pa_check_guard')), 'none') FROM plugins WHERE name = '$plugin'"; }

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    set_config ""
    docker exec "$rs_app" rm -rf "$keys"
    rs_set_plugin "$admin_jar" activate "$plugin"
    save "$admin_jar" c2pa_check_profile=general c2pa_check_unchanged=off c2pa_check_guard=off >/dev/null
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rs_sql "UPDATE resource_type_field SET read_only = $persons_read_only WHERE ref = 29"
    rs_sql "DELETE FROM external_access_keys WHERE access_key IN ('$key', '$ckey')"
    [ -n "$collection" ] && rs_api "function=delete_collection&param1=$collection" >/dev/null
    [ -n "$collection" ] && rs_sql "DELETE FROM user_collection WHERE collection = $collection"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }
upload() {
    local ref
    ref="$(rs_api 'function=create_resource&param1=1&param2=0' | tr -dc '0-9')"
    rs_api "function=upload_multipart&param1=$ref&param2=0&param3=0" -F "file=@$1" -o /dev/null
    echo "$ref"
}
sha() { shasum -a 256 "$1" | cut -d' ' -f1; }
pixels() { magick identify -format '%#' "$1" 2>/dev/null; }
# credentials <file> <ext>: what c2patool reads: "<state> <manifests> <title> <generator> <name> <codes>"
credentials() {
    c2patool "$1" 2>/dev/null | python3 -I -c '
import json, sys
try:
    d = json.load(sys.stdin)
except ValueError:
    print("none"); sys.exit()
m = d["manifests"][d["active_manifest"]]
codes = ",".join(sorted(s["code"] for s in d.get("validation_status", [])))
print(d.get("validation_state"), len(d["manifests"]), m.get("title"),
      m["claim_generator_info"][0].get("name"), m["signature_info"].get("common_name"), codes)'
}
# signed <file> <resource> <ext>: the original's pixels, none of its personal data, and the
# organisation's Content Credentials only
signed() {
    [ -n "$(pixels "$1")" ] && [ "$(pixels "$1")" = "$(pixels "$tmp/orig-$2")" ] \
        && ! grep -aq -e 'Test Person' "$1" \
        && [ -z "$(exiftool -s3 -GPSLatitude -Artist -SerialNumber "$1")" ] \
        && [ "$(exiftool -s -G1 -a -u "$1" | grep -cE '^\[(XMP[^]]*|IPTC|GPS|MakerNotes|Canon|Photoshop|IFD1)\]')" = 0 ] \
        && [ "$(credentials "$1")" = "Valid 1 image.$3 c2pa_check TEST org - not trusted signingCredential.untrusted" ]
}
# get <cookie-jar|-> <resource> <ext> [extra query]: "<HTTP code> original|signed|blocked-page|other".
# The headers go to $tmp/headers.
get() {
    local jar=() code what
    [ "$1" != - ] && jar=(-b "$1")
    code="$(curl -s ${jar[@]+"${jar[@]}"} -D "$tmp/headers" -o "$tmp/got.$3" -w '%{http_code}' \
        "$rs_url/pages/download.php?ref=$2&size=&ext=$3${4:-}")"
    if [ "$(sha "$tmp/got.$3")" = "$(sha "$tmp/orig-$2")" ]; then what=original
    elif grep -q 'cannot be downloaded until an administrator has reviewed it' "$tmp/got.$3"; then what=blocked-page
    elif signed "$tmp/got.$3" "$2" "$3"; then what=signed
    else what=other; fi
    echo "$code $what"
}
name() { tr -d '\r' < "$tmp/headers" | sed -nE 's/^[Cc]ontent-[Dd]isposition:.*filename="?([^";]*)"?.*/\1/p'; }
# what is left in ResourceSpace's temporary folder of copies, signed copies, their folders and ExifTool's files
left() {
    docker exec "$rs_app" sh -c "ls /var/www/html/filestore/tmp | grep -cE '^c2pa_check_|_exiftool_tmp$'"
}
# zipped <cookie-jar|-> [k]: what a collection's zip holds of r_high and r_clear: none, original,
# signed, written (with ResourceSpace's fields in it) or other; "no zip" when it is none
zipped() {
    local args=() url="$rs_url/pages/collection_download.php"
    if [ "$1" = - ]; then
        url="$url?collection=$collection&k=$2"; args=(-c "$tmp/k.txt" -b "$tmp/k.txt" -d "k=$2")
    else
        args=(-b "$1" --data-urlencode "CSRFToken=$(rs_csrf "$1" pages/home.php)")
    fi
    curl -s -L -o "$tmp/c.zip" "$url" "${args[@]}" \
        -d "collection=$collection&submitted=yes&size=original&write_metadata_on_download=yes"
    rm -rf "$tmp/x"; mkdir "$tmp/x"
    unzip -qo "$tmp/c.zip" -d "$tmp/x" 2>/dev/null || { echo "no zip"; return; }
    echo "$(entry "$r_high") $(entry "$r_clear")"
}
entry() {
    local file
    file="$(find "$tmp/x" -type f -name "RS${1}_*" | head -1)"
    if [ -z "$file" ]; then echo none
    elif [ "$(sha "$file")" = "$(sha "$tmp/orig-$1")" ]; then echo original
    elif signed "$file" "$1" jpg; then echo signed
    elif grep -aq c2pa-field-marker "$file"; then echo written
    else echo other; fi
}

# --- the test signer ---
mkdir -p "$tmp/keys"
(
    cd "$tmp/keys" || exit 1
    printf '[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=C2PA_ResourceSpace TEST\nCN=TEST org - not trusted\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n[leaf]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=1.3.6.1.4.1.62558.2.1,emailProtection\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n' > s.cnf
    openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out ca.key
    openssl req -new -x509 -key ca.key -config s.cnf -extensions ca -days 30 -out ca.pem
    openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out org.key
    openssl req -new -key org.key -config s.cnf -out org.csr
    openssl x509 -req -in org.csr -CA ca.pem -CAkey ca.key -CAcreateserial -extfile s.cnf -extensions leaf \
        -days 2 -out org.pem
    cat org.pem ca.pem > org-chain.pem
) >/dev/null 2>&1
docker exec "$rs_app" sh -c "rm -rf $keys && mkdir -p $keys"
docker cp -q "$tmp/keys/org.key" "$rs_app:$keys/org.key"
docker cp -q "$tmp/keys/org-chain.pem" "$rs_app:$keys/org-chain.pem"
docker exec "$rs_app" sh -c "chown -R www-data:www-data $keys && chmod 700 $keys && chmod 600 $keys/org.key"
set_config ""

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"

r_high="$(upload "$images/D-signed-personal.jpg")"   # location: High; signed by fixture D's test signer
r_clear="$(upload "$images/C-signed.jpg")"            # nothing
magick -size 64x48 'gradient:#2b5876-#4e4376' "$tmp/high.png"
exiftool -q -overwrite_original -GPSLatitude=52.4 -GPSLatitudeRef=N "$tmp/high.png"
r_png="$(upload "$tmp/high.png")"
magick -size 3000x2000 -seed 1 plasma: -quality 95 "$tmp/big.jpg"
exiftool -q -overwrite_original -GPSLatitude=52.4 -GPSLatitudeRef=N "$tmp/big.jpg"
r_big="$(upload "$tmp/big.jpg")"
for r in "$r_high" "$r_clear"; do
    rs_api "function=update_field&param1=$r&param2=29&param3=c2pa-field-marker" >/dev/null
done
rs_sql "INSERT INTO external_access_keys (resource, access_key, user, usergroup, access, expires, date)
    VALUES ($r_high, '$key', 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
collection="$(rs_api 'function=create_collection&param1=c2pa_sign' | tr -dc '0-9')"
for r in "$r_high" "$r_clear"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
    rs_sql "INSERT INTO external_access_keys (resource, access_key, collection, user, usergroup, access, expires, date)
        VALUES ($r, '$ckey', $collection, 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
done
rs_sql "INSERT INTO user_collection (user, collection) SELECT ref, $collection FROM user WHERE username = 'c2pa_test_user'"
docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    clear_query_cache('collection_access' . $(rs_sql "SELECT ref FROM user WHERE username = 'c2pa_test_user'"));"
cp "$images/D-signed-personal.jpg" "$tmp/orig-$r_high"
cp "$images/C-signed.jpg" "$tmp/orig-$r_clear"
cp "$tmp/high.png" "$tmp/orig-$r_png"
cp "$tmp/big.jpg" "$tmp/orig-$r_big"
paths="$(docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    foreach ([[$r_high, 'jpg'], [$r_clear, 'jpg'], [$r_png, 'png'], [$r_big, 'jpg']] as [\$r, \$e]) {
        echo get_resource_path(\$r, true, '', false, \$e), ' '; }")"
# shellcheck disable=SC2086 # several paths
store() { docker exec "$rs_app" sha256sum $paths | cut -d' ' -f1; }
store_before="$(store)"
left_before="$(left)"
pstatus() { rs_sql "SELECT IFNULL((SELECT status FROM c2pa_check_privacy WHERE resource = $1), 'none')"; }
check "precondition: the scans" eq "$(pstatus "$r_high") $(pstatus "$r_clear") $(pstatus "$r_png") $(pstatus "$r_big")" \
    "done done done done"
check "precondition: c2patool on the host reads fixture D" eq "$(credentials "$images/D-signed-personal.jpg" | cut -d' ' -f1)" "Valid"

# --- AC1: the setting ---
check "AC1 not set up: clean and sign is not saved" eq "$(save "$admin_jar" c2pa_check_guard=clean_sign) $(guard)" "200 off"
check "AC1 ... the form offers it disabled" grep -q '<option value="clean_sign" disabled>Clean and sign</option>' "$tmp/saved.html"
check "AC1 ... and says why" grep -q 'data-c2pa-guard-sign-unavailable="not_configured"' "$tmp/saved.html"
configure "$tool"
check "AC1 set up: clean and sign is saved" eq "$(save "$admin_jar" c2pa_check_guard=clean_sign) $(guard)" "200 clean_sign"
check "AC1 ... the form shows it chosen" grep -q '<option value="clean_sign" selected>Clean and sign</option>' "$tmp/saved.html"
check "AC1 ... in Dutch" grep -q '<option value="clean_sign" selected>Opschonen en ondertekenen</option>' \
    <<< "$(curl -s -b "$admin_jar" "$setup_url?language=nl")"

# --- AC3: one original ---
check "AC3 administrator: the original" eq "$(get "$admin_jar" "$r_high" jpg)" "200 original"
admin_name="$(name)"
check "AC3 user: a cleaned copy signed by the organisation" eq "$(get "$user_jar" "$r_high" jpg)" "200 signed"
check "AC3 ... under the original's file name" eq "$(name)" "$admin_name"
check "AC3 ... also when shown in the page" eq "$(get "$user_jar" "$r_high" jpg "&noattach=true")" "200 signed"
check "AC3 share link made by an administrator: signed" eq "$(get - "$r_high" jpg "&k=$key")" "200 signed"
check "AC3 user: a PNG, signed" eq "$(get "$user_jar" "$r_png" png)" "200 signed"
check "AC3 user: a file that is clear" eq "$(get "$user_jar" "$r_clear" jpg)" "200 original"
save "$admin_jar" c2pa_check_unchanged=on >/dev/null
check "AC3 with SPEC-025's setting on as well: signed" eq "$(get "$user_jar" "$r_high" jpg)" "200 signed"
save "$admin_jar" c2pa_check_unchanged=off >/dev/null

# --- AC1, AC5: signing stops working, or fails ---
docker exec "$rs_app" chmod 644 "$keys/org.key"
check "AC1 the key readable by all later: blocked, with the page" eq "$(get "$user_jar" "$r_high" jpg)" "403 blocked-page"
curl -s -b "$admin_jar" -o "$tmp/setup.html" "$setup_url"
check "AC1 ... the setup page says files are blocked, and why" \
    grep -q '<p data-c2pa-guard-sign-broken="key_readable_by_all">' "$tmp/setup.html"
check "AC1 ... the choice is kept" eq "$(guard)" "clean_sign"
docker exec "$rs_app" chmod 600 "$keys/org.key"
configure /usr/local/bin/no-such-c2patool
check "AC5 c2patool missing: blocked" eq "$(get "$user_jar" "$r_high" jpg)" "403 blocked-page"
configure "$tool"
check "AC5 working again: signed" eq "$(get "$user_jar" "$r_high" jpg)" "200 signed"

# --- AC8: what the user and the administrator read ---
# warning <cookie-jar|-> <resource> [extra query]: the line above the download options of the resource page
warning() {
    local jar=()
    [ "$1" != - ] && jar=(-b "$1")
    curl -s ${jar[@]+"${jar[@]}"} -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$2${3:-}"
    grep -q 'id="RecordDownloadTabContainer"' "$tmp/view.html" || { echo no-page; return; }
    grep -oE 'data-c2pa-download-warning="[a-z-]+"' "$tmp/view.html" | sed -E 's/.*="(.*)"/\1/' | grep . || echo none
}
signed_en='This file is downloaded as a copy without personal data in its metadata, with Content Credentials of C2PA_ResourceSpace TEST.'
check "AC8 user: the resource page says the original is a signed copy" eq "$(warning "$user_jar" "$r_high")" "signed"
check "AC8 ... naming the organisation in the certificate" grep -qF "$signed_en" "$tmp/view.html"
check "AC8 ... in Dutch" grep -qF \
    'Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata, met Content Credentials van C2PA_ResourceSpace TEST.' \
    <<< "$(curl -s -b "$user_jar" "$rs_url/pages/view.php?ref=$r_high&language=nl")"
check "AC8 share link made by an administrator: the same" eq "$(warning - "$r_high" "&k=$key")" "signed"
check "AC8 user: a file that is clear, nothing" eq "$(warning "$user_jar" "$r_clear")" "none"
check "AC8 administrator: the warning of block" eq "$(warning "$admin_jar" "$r_high")" "to-review"
docker exec "$rs_app" chmod 644 "$keys/org.key"
check "AC8 signing does not work: the user is told the file is blocked" eq "$(warning "$user_jar" "$r_high")" "to-review"
docker exec "$rs_app" chmod 600 "$keys/org.key"
setup_en='With Clean and sign, files are cleaned as with Clean and then signed with the certificate below. The copy does not refer to the original. With a test or self-made certificate, everyone who checks the file sees an unknown signer.'
curl -s -b "$admin_jar" -o "$tmp/setup.html" "$setup_url"
check "AC8 the setup page says what clean and sign does" grep -qF "<p data-c2pa-guard-clean-sign>$setup_en</p>" "$tmp/setup.html"
check "AC8 ... and names the ways not stopped" grep -q 'data-c2pa-guard-gaps' "$tmp/setup.html"
check "AC8 ... with the certificate below it" python3 -I -c 'import sys; h = open(sys.argv[1]).read()
s, c = h.find("data-c2pa-guard-clean-sign"), h.find("<h2>Signing cleaned copies</h2>")
sys.exit(0 if 0 <= s < c else 1)' "$tmp/setup.html"
check "AC8 ... in Dutch" grep -qF '<p data-c2pa-guard-clean-sign>Met Opschonen en ondertekenen worden bestanden opgeschoond' \
    <<< "$(curl -s -b "$admin_jar" "$setup_url?language=nl")"

# --- AC6: a collection ---
rs_sql "UPDATE resource_type_field SET read_only = 0 WHERE ref = 29"
check "AC6 user: the zip holds a signed copy, the clear file as without this spec" eq \
    "$(zipped "$user_jar")" "signed written"
check "AC6 shared collection: the same" eq "$(zipped - "$ckey")" "signed written"
check "AC6 administrator: every file, as without this spec" eq "$(zipped "$admin_jar")" "written written"
configure /usr/local/bin/no-such-c2patool
check "AC6 signing fails: the file is left out" eq "$(zipped "$user_jar")" "none written"
configure "$tool"
rs_sql "UPDATE resource_type_field SET read_only = $persons_read_only WHERE ref = 29"

# --- AC7: nothing lasts ---
check "AC7 precondition: the large file is signed as well" eq "$(get "$user_jar" "$r_big" jpg)" "200 signed"
# broken off: at most 50 kB a second, stopped after 2 seconds; then wait for PHP to notice
curl -s -o /dev/null --limit-rate 50k --max-time 2 -b "$user_jar" \
    "$rs_url/pages/download.php?ref=$r_big&size=&ext=jpg"
check "AC7 precondition: the download was broken off" eq "$?" "28"
sleep 10
check "AC7 nothing left in the temporary folder, also after a download broken off" eq "$(left)" "$left_before"
check "AC7 the originals in the filestore are the same" eq "$(store)" "$store_before"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
