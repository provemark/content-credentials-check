#!/usr/bin/env bash
# SPEC-031 AC4 and AC5 against the development ResourceSpace in docker/: the
# panel of a resource says, for administrators, how many other resources
# share a serial number or a signer certificate with it, with a link to the
# search "!c2pasame:<ref>"; the search finds those resources under
# ResourceSpace's access rules. Users and share links see none of it.
#
# The files are made here, with a serial number and a throw-away test signer
# of this run only, so that resources of earlier runs share nothing with them.
#
# Usage: tests/integration/link-same.sh
# Needs on the host: ImageMagick 7, ExifTool, c2patool, openssl.
# Leaves behind: the uploaded test resources and their rows. The plugin ends
# deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
user_jar="$tmp/user.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ] || { echo "     got: '$1'"; return 1; }; }
has() { grep -qF -- "$2" "$1" || { echo "     not in $(basename "$1"): '$2'"; return 1; }; }
hasnt() { ! grep -qF -- "$2" "$1" || { echo "     in $(basename "$1"): '$2'"; return 1; }; }
hasnt_re() { ! grep -qE -- "$2" "$1" || { echo "     in $(basename "$1"): $(grep -oE -- "$2" "$1" | head -1)"; return 1; }; }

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

# --- the files of this run ---
run_id="$(openssl rand -hex 4 | tr 'a-f' 'A-F')"
serial="ZQ-TEST-$run_id"
organisation="C2PA_ResourceSpace TEST $run_id"
make_signer() {
    local cnf="$tmp/signer.cnf"
    printf '%s\n' '[req]' 'distinguished_name=dn' 'prompt=no' '[dn]' "O=$organisation" \
        'CN=C2PA_ResourceSpace TEST signer - not trusted' \
        '[ca]' 'basicConstraints=critical,CA:TRUE' 'keyUsage=critical,keyCertSign,cRLSign' 'subjectKeyIdentifier=hash' \
        '[leaf]' 'basicConstraints=critical,CA:FALSE' 'keyUsage=critical,digitalSignature' \
        'extendedKeyUsage=1.3.6.1.4.1.62558.2.1,emailProtection' 'subjectKeyIdentifier=hash' \
        'authorityKeyIdentifier=keyid:always' > "$cnf"
    (
        cd "$tmp" || exit 1
        openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out ca.key 2>/dev/null
        openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out signer.key 2>/dev/null
        openssl req -new -x509 -key ca.key -config "$cnf" -extensions ca -days 2 -sha256 -out ca.pem
        openssl req -new -key signer.key -config "$cnf" -out signer.csr
        openssl x509 -req -in signer.csr -CA ca.pem -CAkey ca.key -CAcreateserial -extfile "$cnf" \
            -extensions leaf -days 2 -sha256 -out signer.pem 2>/dev/null
        cat signer.pem ca.pem > chain.pem
    )
    printf '{"alg":"es256","private_key":"%s","sign_cert":"%s","title":"image","assertions":[{"label":"c2pa.actions","data":{"actions":[{"action":"c2pa.created","digitalSourceType":"http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture"}]}}]}' \
        "$tmp/signer.key" "$tmp/chain.pem" > "$tmp/manifest.json"
}
# make <name> <serial number or ""> <signed: yes or no>
make() {
    magick -size 320x240 "gradient:#2b5876-#4e4376" "$tmp/$1.unsigned.jpg"
    [ -z "$2" ] || exiftool -q -m -overwrite_original "-ExifIFD:SerialNumber=$2" "$tmp/$1.unsigned.jpg"
    if [ "$3" = yes ]; then
        c2patool "$tmp/$1.unsigned.jpg" -m "$tmp/manifest.json" -o "$tmp/$1.jpg" -f >/dev/null 2>&1
    else
        mv "$tmp/$1.unsigned.jpg" "$tmp/$1.jpg"
    fi
}
make_signer
make s1 "$serial" yes      # the serial number of s2 and s3, and the certificate of s4
make s2 "$serial" no
make s3 "$serial" no
make s4 "" yes
make n "ZQ-TEST-$run_id-OTHER" no
check "setup: s1 is signed, with the serial number" eq "$(exiftool -s3 -SerialNumber "$tmp/s1.jpg"; c2patool "$tmp/s1.jpg" >/dev/null 2>&1 && echo signed)" "$serial
signed"

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
rs_test_user_login "$user_jar"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "0.1"
log_start="$(log_lines)"

s1="$(upload "$tmp/s1.jpg")"
s2="$(upload "$tmp/s2.jpg")"
s3="$(upload "$tmp/s3.jpg")"
s4="$(upload "$tmp/s4.jpg")"
n="$(upload "$tmp/n.jpg")"
check "setup: s1 has a body number and a certificate" eq \
    "$(rs_sql "SELECT GROUP_CONCAT(kind ORDER BY kind) FROM c2pa_check_link WHERE resource = $s1")" \
    "serial_body,signer_certificate"
check "setup: s1's organisation as SPEC-016 stores it" eq \
    "$(rs_sql "SELECT signer_organization FROM c2pa_check_verification WHERE resource = $s1")" "$organisation"

# --- AC4: the panel ---
sums() { rs_sql "CHECKSUM TABLE c2pa_check_link, c2pa_check_privacy, c2pa_check_verification" | tr '\n' ' '; }
sums_before="$(sums)"
# view <cookie-jar> <name> <ref> <language> [share key]
view() { curl -s -b "$1" -o "$tmp/$2.html" "$rs_url/pages/view.php?ref=$3&language=$4${5:+&k=$5}"; }
view "$admin_jar" s1 "$s1" en
view "$admin_jar" s2 "$s2" en
view "$admin_jar" s3 "$s3" en
view "$admin_jar" s4 "$s4" en
view "$admin_jar" n "$n" en
view "$admin_jar" s1-nl "$s1" nl
view "$user_jar" user "$s1" en
# shellcheck disable=SC2016 # PHP code
share_key="$(docker exec -u www-data "$rs_app" php -r '
    include "/var/www/html/include/boot.php";
    $userref = 1; $usergroup = 3; // generate_resource_access_key() reads these globals
    echo generate_resource_access_key((int) $argv[1], 1, 0, "", "share@example.test");' "$s1")"
check "setup: share key created" eq "${#share_key}" "10"
view /dev/null share "$s1" en "$share_key"

link() { printf '<a href="/pages/search.php?search=%%21c2pasame%%3A%s" onClick="return CentralSpaceLoad(this,true);">%s</a>' "$1" "$2"; }
check "AC4 s1: the serial number, with 2 others" has "$tmp/s1.html" \
    "<p data-c2pa-same=\"serial\">Shares a serial number of camera or lens with 2 other resources. $(link "$s1" 'Show these resources')</p>"
check "AC4 s1: the certificate, with 1 other and the organisation" has "$tmp/s1.html" \
    "<p data-c2pa-same=\"certificate\">Shares a signer&#039;s certificate with 1 other resource. Organisation in the certificate: <bdi>$organisation</bdi>. $(link "$s1" 'Show these resources')</p>"
for r in s2 s3; do
    check "AC4 $r: the serial number, with 2 others" has "$tmp/$r.html" \
        "Shares a serial number of camera or lens with 2 other resources. $(link "${!r}" 'Show these resources')"
    check "AC4 $r: no certificate" hasnt "$tmp/$r.html" 'data-c2pa-same="certificate"'
done
check "AC4 s4: the certificate, with 1 other" has "$tmp/s4.html" \
    "<p data-c2pa-same=\"certificate\">Shares a signer&#039;s certificate with 1 other resource. Organisation in the certificate: <bdi>$organisation</bdi>."
check "AC4 s4: no serial number" hasnt "$tmp/s4.html" 'data-c2pa-same="serial"'
check "AC4 n, sharing nothing: no line" hasnt "$tmp/n.html" 'data-c2pa-same'
check "AC4 n: its panel is there" has "$tmp/n.html" 'data-c2pa-status'
check "AC9 in Dutch" has "$tmp/s1-nl.html" \
    "Deelt een serienummer van camera of lens met 2 andere bestanden. $(link "$s1" 'Toon deze bestanden')"
check "AC9 the certificate in Dutch" has "$tmp/s1-nl.html" \
    "Deelt het certificaat van een ondertekenaar met 1 ander bestand. Organisatie in het certificaat: <bdi>$organisation</bdi>."
check "AC4 user: the verdict panel" has "$tmp/user.html" 'data-c2pa-status'
check "AC4 share link: the resource" has "$tmp/share.html" 'id="previewimage"'
for f in user share; do
    check "AC4 $f: no line" hasnt "$tmp/$f.html" 'data-c2pa-same'
    check "AC4 $f: no search" hasnt "$tmp/$f.html" 'c2pasame'
done
for f in s1 s2 s3 s4 n s1-nl user share; do
    check "$f page shows no error" hasnt_re "$tmp/$f.html" "Sorry, an error has occurred|Fatal error|Warning:|Notice:"
done

# --- AC5: the search ---
page() { curl -s -b "$1" -o "$tmp/$2" -w '%{http_code}' "$rs_url/pages/$3"; }
found() { grep -oE 'ResourceShell[0-9]+' "$1" | sed 's/ResourceShell//' | sort -n -u | tr '\n' ' ' | sed 's/ $//'; }
title() { grep -oE 'SearchBreadcrumbs"><a [^>]*>[^<]*' "$1" | head -1 | sed 's/.*>//'; }
check "AC5 the search opens" eq "$(page "$admin_jar" same-s1.html "search.php?search=%21c2pasame%3A$s1&language=en")" "200"
check "AC5 s1: the others" eq "$(found "$tmp/same-s1.html")" "$s2 $s3 $s4"
check "AC5 the title" eq "$(title "$tmp/same-s1.html")" \
    "Resources that share a serial number or certificate with resource $s1"
page "$admin_jar" same-s1-nl.html "search.php?search=%21c2pasame%3A$s1&language=nl" >/dev/null
check "AC9 the title in Dutch" eq "$(title "$tmp/same-s1-nl.html")" \
    "Bestanden die een serienummer of certificaat delen met bestand $s1"
page "$admin_jar" same-s2.html "search.php?search=%21c2pasame%3A$s2" >/dev/null
check "AC5 s2: the others with its serial number" eq "$(found "$tmp/same-s2.html")" "$s1 $s3"
page "$admin_jar" same-s4.html "search.php?search=%21c2pasame%3A$s4" >/dev/null
check "AC5 s4: the other with its certificate" eq "$(found "$tmp/same-s4.html")" "$s1"
page "$admin_jar" same-n.html "search.php?search=%21c2pasame%3A$n" >/dev/null
check "AC5 n: none" eq "$(found "$tmp/same-n.html")" ""

rs_sql "UPDATE resource SET archive = 2 WHERE ref = $s3"
page "$admin_jar" archived.html "search.php?search=%21c2pasame%3A$s1" >/dev/null
rs_sql "UPDATE resource SET archive = 0 WHERE ref = $s3"
check "AC5 under ResourceSpace's rules: an archived one is not shown" eq "$(found "$tmp/archived.html")" "$s2 $s4"

page "$user_jar" user-search.html "search.php?search=%21c2pasame%3A$s1" >/dev/null
check "AC5 a user who is not an administrator: none" eq "$(found "$tmp/user-search.html")" ""
check "AC5 ... and no title" eq "$(title "$tmp/user-search.html")" ""

unknown="$(( $(rs_sql "SELECT MAX(ref) FROM resource") + 1000 ))"
for q in "abc" "" "0" "-$s1" "$s1.5" "${s1}x" "$unknown" "1%27+OR+%271%27%3D%271"; do
    code="$(page "$admin_jar" wrong.html "search.php?search=%21c2pasame%3A$q")"
    check "AC5 '$q': the page opens" eq "$code" "200"
    check "AC5 '$q': none" eq "$(found "$tmp/wrong.html")" ""
    check "AC5 '$q': no error" hasnt_re "$tmp/wrong.html" "Sorry, an error has occurred|Fatal error|Warning:|SQLSTATE"
done

# the panel's link opens this search
href="$(grep -oE 'href="/pages/search.php\?search=%21c2pasame%3A[0-9]+"' "$tmp/s1.html" | head -1 | sed 's/href="\/pages\///; s/"$//')"
check "AC4 the link opens the search" eq "$(page "$admin_jar" via-link.html "$href")" "200"
check "AC4 ... with the others" eq "$(found "$tmp/via-link.html")" "$s2 $s3 $s4"

# --- the search and the panel changed nothing ---
check "looking changed nothing" eq "$(sums)" "$sums_before"

new_log="$(new_log_lines "$log_start")"
check "no PHP message in the error log" eq "$(grep -cE 'PHP|c2pa' <<< "$new_log")" "0"
check "the serial number not in the error log" eq "$(grep -c "$serial" <<< "$new_log")" "0"

echo
if [ "$fails" -eq 0 ]; then echo "all passed"; else echo "$fails failed"; fi
[ "$fails" -eq 0 ]
