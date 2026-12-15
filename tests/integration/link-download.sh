#!/usr/bin/env bash
# SPEC-030 step 4 against the development ResourceSpace in docker/: with
# clean and sign and "link to the original" on, a user and a share link get
# a file to review as a cleaned copy signed by the organisation and linked
# to the original (AC2); an original that cannot be linked (not valid, or
# more than earlier signers and titles left) as SPEC-029's signed copy; an
# administrator the original; with the link off, SPEC-029's copy; blocked
# when signing does not work (AC5); a collection's zip (AC6); nothing left
# behind and the originals unchanged (AC7); what the resource page, the
# panel and the setup page say (AC8).
#
# The test signers are made on the host, their names marked TEST; the
# organisation's is copied into the container outside the web folder, its
# paths temporary marked lines in docker/config.php. The made originals
# hold only marked fictitious values.
#
# Usage: tests/integration/link-download.sh
# Needs on the host: c2patool, ImageMagick 7 and ExifTool.
# With trust lists (SPEC-035 AC10): a trusted original is linked; one whose
# certificate has expired and that is trusted by its time-stamp is not, and
# the page says so.
#
# Leaves behind: seven test resources. Restores config.php and the settings
# (profile General, unchanged downloads off, downloads off, link off). The
# plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
images="$root/tests/fixtures/images"
config="$root/docker/config.php"
marker='// c2pa_check integration test SPEC-030 step 4'
keys=/tmp/c2pa-test-link-download   # in the container, outside the web folder
tool=/usr/local/bin/c2patool
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
setup_url="$rs_url/plugins/$plugin/pages/setup.php"
key="c2pa$(openssl rand -hex 3)"
ckey="c2pa$(openssl rand -hex 3)"
persons_read_only="$(rs_sql "SELECT read_only FROM resource_type_field WHERE ref = 29")"
collection=""
last_list="$(rs_sql "SELECT IFNULL(MAX(ref), 0) FROM c2pa_check_trust" 2>/dev/null || echo 0)"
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

# save <field=value>...: the setup form as the administrator, with the token; prints the HTTP code
save() {
    local token args=()
    token="$(rs_csrf "$admin_jar" pages/home.php)"
    for field in "$@"; do args+=(--data-urlencode "$field"); done
    curl -s -b "$admin_jar" -o "$tmp/saved.html" -w '%{http_code}' "$setup_url" "${args[@]}" \
        --data-urlencode "CSRFToken=$token"
}

# shellcheck disable=SC2329 # invoked by the trap
cleanup() {
    docker exec "$rs_app" chmod 600 "$keys/org.key" 2>/dev/null
    configure "$tool"
    rs_set_plugin "$admin_jar" activate "$plugin"
    rs_sql "DELETE FROM c2pa_check_trust WHERE ref > $last_list"
    save c2pa_check_guard=clean_sign c2pa_check_link=off >/dev/null
    save c2pa_check_profile=general c2pa_check_unchanged=off c2pa_check_guard=off >/dev/null
    set_config ""
    docker exec "$rs_app" rm -rf "$keys"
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
# credentials <file>: what c2patool reads: "<state> <manifests> <title> <generator> <name> <codes>"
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
# parent <file>: the relationship and format of the active manifest's ingredients, as c2patool reads them
parent() {
    c2patool "$1" 2>/dev/null | python3 -I -c '
import json, sys
d = json.load(sys.stdin)
m = d["manifests"][d["active_manifest"]]
out = [str(i.get("relationship")) + ":" + ("manifest" if i.get("active_manifest") else "none")
       for i in m.get("ingredients", [])]
print(" ".join(out))'
}
# clean <file>: the original's personal data gone from the file and from what stays of its Content Credentials
clean() {
    [ -z "$(exiftool -s3 -GPSLatitude -Artist -SerialNumber "$1")" ] \
        && [ "$(exiftool -s -G1 -a -u "$1" | grep -cE '^\[(XMP[^]]*|IPTC|GPS|MakerNotes|Canon|Photoshop|IFD1)\]')" = 0 ] \
        && ! grep -aq -e 'exif:GPS' -e '52,24.0N' -e 'BodySerialNumber' -e 'FICTITIOUS creator' "$1"
}
# got <file> <resource> <ext>: original, linked (with the number of manifests), signed, blocked-page or other
got() {
    local file="$1" r="$2" ext="$3" c
    if [ "$(sha "$file")" = "$(sha "$tmp/orig-$r")" ]; then echo original; return; fi
    if grep -q 'cannot be downloaded until it has been reviewed' "$file"; then echo blocked-page; return; fi
    if [ -z "$(pixels "$file")" ] || [ "$(pixels "$file")" != "$(pixels "$tmp/orig-$r")" ] || ! clean "$file"; then
        echo other; return
    fi
    c="$(credentials "$file")"
    case "$c" in
        "Valid 1 image.$ext c2pa_check TEST org - not trusted signingCredential.untrusted") echo signed ;;
        "Valid "[2-9]" image.$ext c2pa_check TEST org - not trusted signingCredential.untrusted")
            if [ "$(parent "$file")" = "parentOf:manifest" ]; then echo "linked ${c:6:1}"; else echo other; fi ;;
        *) echo other ;;
    esac
}
# get <cookie-jar|-> <resource> <ext> [extra query]: "<HTTP code> <what got says>"
get() {
    local jar=() code
    [ "$1" != - ] && jar=(-b "$1")
    code="$(curl -s ${jar[@]+"${jar[@]}"} -o "$tmp/got.$3" -w '%{http_code}' \
        "$rs_url/pages/download.php?ref=$2&size=&ext=$3${4:-}")"
    echo "$code $(got "$tmp/got.$3" "$2" "$3")"
}
# what is left in ResourceSpace's temporary folder of copies, signed copies, their folders and ExifTool's files
left() {
    docker exec "$rs_app" sh -c "ls /var/www/html/filestore/tmp | grep -cE '^c2pa_check_|_exiftool_tmp$'"
}
# zipped <cookie-jar|-> [k]: what a collection's zip holds of r_d and r_clear; "no zip" when it is none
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
    echo "$(entry "$r_d") / $(entry "$r_clear")"
}
entry() {
    local file
    file="$(find "$tmp/x" -type f -name "RS${1}_*" | head -1)"
    if [ -z "$file" ]; then echo none
    elif grep -aq c2pa-field-marker "$file"; then echo written
    else got "$file" "$1" jpg; fi
}

# --- the test signers: the organisation, and a test person for the made originals ---
mkdir -p "$tmp/keys"
for name in org person; do
    (
        cd "$tmp/keys" || exit 1
        printf '[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=C2PA_ResourceSpace TEST\nCN=TEST %s - not trusted\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n[leaf]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=1.3.6.1.4.1.62558.2.1,emailProtection\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n' \
            "$name" > "$name.cnf"
        openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out "$name-ca.key"
        openssl req -new -x509 -key "$name-ca.key" -config "$name.cnf" -extensions ca -days 30 -out "$name-ca.pem"
        openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out "$name.key"
        openssl req -new -key "$name.key" -config "$name.cnf" -out "$name.csr"
        openssl x509 -req -in "$name.csr" -CA "$name-ca.pem" -CAkey "$name-ca.key" -CAcreateserial \
            -extfile "$name.cnf" -extensions leaf -days 2 -out "$name.pem"
        cat "$name.pem" "$name-ca.pem" > "$name-chain.pem"
    ) >/dev/null 2>&1
done
docker exec "$rs_app" sh -c "rm -rf $keys && mkdir -p $keys"
docker cp -q "$tmp/keys/org.key" "$rs_app:$keys/org.key"
docker cp -q "$tmp/keys/org-chain.pem" "$rs_app:$keys/org-chain.pem"
docker exec "$rs_app" sh -c "chown -R www-data:www-data $keys && chmod 700 $keys && chmod 600 $keys/org.key"

# made <file> <ext> <description or "">: an original with a place in the file (a PNG's is lost when it is
# signed) and in its Content Credentials, signed by the test person
made() {
    local unsigned="$tmp/unsigned.$2" actions='{"action": "c2pa.created", "digitalSourceType": "http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture"'
    [ -n "$3" ] && actions="$actions, \"description\": \"$3\""
    magick -size 64x48 'gradient:#2b5876-#4e4376' "$unsigned"
    exiftool -q -overwrite_original -GPSLatitude=52.4 -GPSLatitudeRef=N "$unsigned"
    cat > "$tmp/person.json" <<EOF
{"alg": "es256", "private_key": "$tmp/keys/person.key", "sign_cert": "$tmp/keys/person-chain.pem",
 "title": "FICTITIOUS-title.$2",
 "assertions": [{"label": "c2pa.actions", "data": {"actions": [$actions}]}},
   {"label": "cawg.metadata", "data": {"@context": {"dc": "http://purl.org/dc/elements/1.1/"},
    "dc:creator": ["FICTITIOUS creator"]}},
   {"label": "c2pa.metadata", "data": {"@context": {"exif": "http://ns.adobe.com/exif/1.0/"},
    "exif:GPSLatitude": "52,24.0N", "exif:GPSLongitude": "4,54.0E"}}]}
EOF
    c2patool "$unsigned" -m "$tmp/person.json" -o "$1" -f >/dev/null 2>&1
}
made "$tmp/linked.png" png ""
made "$tmp/text.jpg" jpg "FICTITIOUS description"
cp "$images/D-signed-personal.jpg" "$tmp/changed.jpg"
exiftool -q -overwrite_original -Artist='FICTITIOUS artist' "$tmp/changed.jpg"
set_config ""

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
rs_test_user_login "$user_jar"
log_start="$(log_lines)"

r_d="$(upload "$images/D-signed-personal.jpg")"   # location: High; can be linked
r_png="$(upload "$tmp/linked.png")"               # location in the manifest: High; can be linked
r_text="$(upload "$tmp/text.jpg")"                # High; an action text would stay: not linked
r_changed="$(upload "$tmp/changed.jpg")"          # High; its Content Credentials no longer valid: not linked
r_clear="$(upload "$images/C-signed.jpg")"        # nothing
for r in "$r_d" "$r_clear"; do
    rs_api "function=update_field&param1=$r&param2=29&param3=c2pa-field-marker" >/dev/null
done
rs_sql "INSERT INTO external_access_keys (resource, access_key, user, usergroup, access, expires, date)
    VALUES ($r_d, '$key', 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
collection="$(rs_api 'function=create_collection&param1=c2pa_link' | tr -dc '0-9')"
for r in "$r_d" "$r_clear"; do
    rs_sql "INSERT INTO collection_resource (collection, resource) VALUES ($collection, $r)"
    rs_sql "INSERT INTO external_access_keys (resource, access_key, collection, user, usergroup, access, expires, date)
        VALUES ($r, '$ckey', $collection, 1, NULL, 0, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())"
done
rs_sql "INSERT INTO user_collection (user, collection) SELECT ref, $collection FROM user WHERE username = 'c2pa_test_user'"
docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    clear_query_cache('collection_access' . $(rs_sql "SELECT ref FROM user WHERE username = 'c2pa_test_user'"));"
cp "$images/D-signed-personal.jpg" "$tmp/orig-$r_d"
cp "$tmp/linked.png" "$tmp/orig-$r_png"
cp "$tmp/text.jpg" "$tmp/orig-$r_text"
cp "$tmp/changed.jpg" "$tmp/orig-$r_changed"
cp "$images/C-signed.jpg" "$tmp/orig-$r_clear"
paths="$(docker exec -u www-data "$rs_app" php -r "include '/var/www/html/include/boot.php';
    foreach ([[$r_d, 'jpg'], [$r_png, 'png'], [$r_text, 'jpg'], [$r_changed, 'jpg'], [$r_clear, 'jpg']] as [\$r, \$e]) {
        echo get_resource_path(\$r, true, '', false, \$e), ' '; }")"
# shellcheck disable=SC2086 # several paths
store() { docker exec "$rs_app" sha256sum $paths | cut -d' ' -f1; }
store_before="$(store)"
left_before="$(left)"
pstatus() { rs_sql "SELECT IFNULL((SELECT status FROM c2pa_check_privacy WHERE resource = $1), 'none')"; }
vfailures() { rs_sql "SELECT IFNULL((SELECT failure_codes FROM c2pa_check_verification WHERE resource = $1), 'none')"; }
check "precondition: the scans" eq "$(pstatus "$r_d") $(pstatus "$r_png") $(pstatus "$r_text") $(pstatus "$r_changed") $(pstatus "$r_clear")" \
    "done done done done done"
check "precondition: the changed original is not valid" grep -q 'mismatch' <<< "$(vfailures "$r_changed")"

# --- the settings: clean and sign, signing working, the link off ---
configure "$tool"
save c2pa_check_profile=general c2pa_check_unchanged=off c2pa_check_guard=clean_sign c2pa_check_link=off >/dev/null
check "precondition: clean and sign, the link off" eq "$(get "$user_jar" "$r_d" jpg)" "200 signed"

# --- AC2: the link on ---
save c2pa_check_link=on >/dev/null
check "AC2 user: a copy linked to the original" eq "$(get "$user_jar" "$r_d" jpg)" "200 linked 2"
check "AC2 ... also when shown in the page" eq "$(get "$user_jar" "$r_d" jpg "&noattach=true")" "200 linked 2"
check "AC2 share link made by an administrator: linked" eq "$(get - "$r_d" jpg "&k=$key")" "200 linked 2"
check "AC2 user: a PNG, linked" eq "$(get "$user_jar" "$r_png" png)" "200 linked 2"
check "AC2 an action text would stay: SPEC-029's copy" eq "$(get "$user_jar" "$r_text" jpg)" "200 signed"
check "AC2 not valid: SPEC-029's copy" eq "$(get "$user_jar" "$r_changed" jpg)" "200 signed"
check "AC2 a file that is clear: the original" eq "$(get "$user_jar" "$r_clear" jpg)" "200 original"
check "AC2 administrator: the original" eq "$(get "$admin_jar" "$r_d" jpg)" "200 original"

# --- AC5: signing does not work ---
docker exec "$rs_app" chmod 644 "$keys/org.key"
check "AC5 the key readable by all: blocked" eq "$(get "$user_jar" "$r_d" jpg)" "403 blocked-page"
docker exec "$rs_app" chmod 600 "$keys/org.key"
check "AC5 working again: linked" eq "$(get "$user_jar" "$r_d" jpg)" "200 linked 2"

# --- AC8: what the user and the administrator read ---
# warning <cookie-jar|-> <resource> [extra query]: the line above the download options of the resource page
warning() {
    local jar=()
    [ "$1" != - ] && jar=(-b "$1")
    curl -s ${jar[@]+"${jar[@]}"} -o "$tmp/view.html" "$rs_url/pages/view.php?ref=$2${3:-}"
    grep -q 'id="RecordDownloadTabContainer"' "$tmp/view.html" || { echo no-page; return; }
    grep -oE 'data-c2pa-download-warning="[a-z-]+"' "$tmp/view.html" | sed -E 's/.*="(.*)"/\1/' | grep . || echo none
}
# panel <resource>: what the administrator's panel says about the link
panel() {
    curl -s -b "$admin_jar" -o "$tmp/panel.html" "$rs_url/pages/view.php?ref=$1"
    grep -oE 'data-c2pa-link="[a-z_]+"' "$tmp/panel.html" | sed -E 's/.*="(.*)"/\1/' | grep . || echo none
}
linked_en='This file is downloaded as a copy without personal data in its metadata, with Content Credentials of C2PA_ResourceSpace TEST, linked to the original. The names of earlier signers and earlier titles stay visible.'
linked_nl='Dit bestand wordt gedownload als kopie zonder persoonsgegevens in de metadata, met Content Credentials van C2PA_ResourceSpace TEST, gekoppeld aan het origineel. De namen van eerdere ondertekenaars en eerdere titels blijven zichtbaar.'
check "AC8 user: the resource page says the copy is linked" eq "$(warning "$user_jar" "$r_d")" "linked"
check "AC8 ... in these words" grep -qF "$linked_en" "$tmp/view.html"
check "AC8 ... in Dutch" grep -qF "$linked_nl" <<< "$(curl -s -b "$user_jar" "$rs_url/pages/view.php?ref=$r_d&language=nl")"
check "AC8 share link made by an administrator: the same" eq "$(warning - "$r_d" "&k=$key")" "linked"
check "AC8 an action text would stay: SPEC-029's line" eq "$(warning "$user_jar" "$r_text")" "signed"
check "AC8 not valid: SPEC-029's line" eq "$(warning "$user_jar" "$r_changed")" "signed"
check "AC8 administrator: the line of block" eq "$(warning "$admin_jar" "$r_d")" "to-review"
check "AC8 panel: would be linked" eq "$(panel "$r_d")" "linked"
check "AC8 ... in these words" grep -qF '<p data-c2pa-link="linked">Downloads by users get a copy linked to the original.</p>' "$tmp/panel.html"
check "AC8 panel: an action text, and why" eq "$(panel "$r_text")" "action_text"
check "AC8 ... in these words" grep -qF 'Downloads by users get a copy without the link: the text of an earlier action cannot be removed.' "$tmp/panel.html"
check "AC8 panel: not valid, and why" eq "$(panel "$r_changed")" "not_valid"
check "AC8 panel: a file that is clear, nothing" eq "$(panel "$r_clear")" "none"
setup_en='With Clean and sign, files are cleaned as with Clean and then signed with the certificate below. With a test or self-made certificate, everyone who checks the file sees an unknown signer.'
curl -s -b "$admin_jar" -o "$tmp/setup.html" "$setup_url"
check "AC8 setup page: clean and sign without 'does not refer to the original'" grep -qF "<p data-c2pa-guard-clean-sign>$setup_en</p>" "$tmp/setup.html"
check "AC8 ... and what the link does" grep -q '<p data-c2pa-link-does>' "$tmp/setup.html"
save c2pa_check_link=off >/dev/null
check "AC8 the link off: SPEC-029's line" eq "$(warning "$user_jar" "$r_d")" "signed"
check "AC8 ... and nothing on the panel" eq "$(panel "$r_d")" "none"
check "AC8 ... and SPEC-029's setup text" grep -qF 'The copy does not refer to the original.' <<< "$(curl -s -b "$admin_jar" "$setup_url")"
save c2pa_check_link=on >/dev/null

# --- SPEC-035 AC10: with trust lists ---
for l in test-root-ca:signers test-m-root-ca:signers test-timestamp-root-ca:timestamps; do
    curl -s -b "$admin_jar" -o /dev/null "$rs_url/plugins/$plugin/pages/trust.php" \
        --form-string "CSRFToken=$(rs_csrf "$admin_jar" pages/home.php)" --form-string action=add \
        --form-string "kind=${l#*:}" -F "trust_list=@$root/tests/fixtures/certs/${l%%:*}.pem"
done
r_trusted="$(upload "$images/D-signed-personal.jpg")"
r_stamped="$(upload "$images/M-signed-expired-timestamp.jpg")"
cp "$images/D-signed-personal.jpg" "$tmp/orig-$r_trusted"
cp "$images/M-signed-expired-timestamp.jpg" "$tmp/orig-$r_stamped"
verdict() { rs_sql "SELECT CONCAT(status, ' ', IFNULL(without_lists, '-')) FROM c2pa_check_verification WHERE resource = $1"; }
check "SPEC-035 AC10 both are trusted" eq "$(verdict "$r_trusted") / $(verdict "$r_stamped")" "trusted - / trusted expired"
check "SPEC-035 AC10 trusted: the page says linked" eq "$(panel "$r_trusted") $(warning "$user_jar" "$r_trusted")" "linked linked"
check "SPEC-035 AC10 ... and it is" eq "$(get "$user_jar" "$r_trusted" jpg)" "200 linked 2"
check "SPEC-035 AC10 by its time-stamp: the page says not" eq "$(panel "$r_stamped") $(warning "$user_jar" "$r_stamped")" "expired signed"
check "SPEC-035 AC10 ... and it is not" eq "$(get "$user_jar" "$r_stamped" jpg)" "200 signed"
rs_sql "DELETE FROM c2pa_check_trust WHERE ref > $last_list"

# --- AC6: a collection ---
rs_sql "UPDATE resource_type_field SET read_only = 0 WHERE ref = 29"
check "AC6 user: the zip holds a linked copy, the clear file as without this spec" eq \
    "$(zipped "$user_jar")" "linked 2 / written"
check "AC6 shared collection: the same" eq "$(zipped - "$ckey")" "linked 2 / written"
check "AC6 administrator: every file, as without this spec" eq "$(zipped "$admin_jar")" "written / written"
configure /usr/local/bin/no-such-c2patool
check "AC6 signing fails: the file is left out" eq "$(zipped "$user_jar")" "none / written"
configure "$tool"
rs_sql "UPDATE resource_type_field SET read_only = $persons_read_only WHERE ref = 29"

# --- AC7: nothing lasts ---
check "AC7 nothing left in the temporary folder" eq "$(left)" "$left_before"
check "AC7 the originals in the filestore are the same" eq "$(store)" "$store_before"

new_log="$(new_log_lines "$log_start")"
check "no new PHP error-log entries" eq "$new_log" ""
[ -n "$new_log" ] && echo "$new_log" | cut -c1-300

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
