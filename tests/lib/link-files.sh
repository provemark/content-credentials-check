# shellcheck shell=bash
# SPEC-031: test files of one run only, for tests/integration/link-*.sh. A
# throw-away test CA and signer, and JPEG files with a serial number in EXIF,
# signed by that signer or not. Uses $tmp and $organisation of the caller.
# Needs on the host: ImageMagick 7, ExifTool, c2patool, openssl.

# shellcheck disable=SC2154 # tmp and organisation come from the caller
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
