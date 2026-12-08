#!/usr/bin/env bash
# Generate neutral test images for C2PA_ResourceSpace.
#
# A  no Content Credentials, no metadata
# B  no Content Credentials, fictitious GPS, serial numbers and artist in EXIF
# C  Content Credentials, no metadata in file or manifest
# D  Content Credentials, the same fictitious EXIF in the file and an EXIF
#    assertion with GPS and serial number in the manifest
#
# All images are synthetic colour patterns; all values are fictitious; the
# signer is a throw-away test CA created on every run. Its private keys live
# in a temporary directory and are deleted on exit: they never enter the
# repository. The public certificates are written to certs/.
#
# Requires: ImageMagick 7 (magick), ExifTool, c2patool, openssl.

set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
img="$here/images"
certs="$here/certs"
mkdir -p "$img" "$certs"

for tool in magick exiftool c2patool openssl; do
    command -v "$tool" >/dev/null || { echo "missing: $tool" >&2; exit 1; }
done

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

# --- Test CA and signer (ES256), clearly marked as untrusted test material ---

cat > "$work/ca.cnf" <<'EOF'
[req]
distinguished_name = dn
prompt = no
[dn]
O  = C2PA_ResourceSpace TEST
CN = C2PA_ResourceSpace TEST Root CA - not trusted
[v3_ca]
basicConstraints = critical, CA:TRUE
keyUsage = critical, keyCertSign, cRLSign
subjectKeyIdentifier = hash
EOF

cat > "$work/signer.cnf" <<'EOF'
[req]
distinguished_name = dn
prompt = no
[dn]
O  = C2PA_ResourceSpace TEST
CN = C2PA_ResourceSpace TEST Signer - not trusted
[v3_signer]
basicConstraints = critical, CA:FALSE
keyUsage = critical, digitalSignature
extendedKeyUsage = emailProtection
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid:always
EOF

openssl ecparam -name prime256v1 -genkey -noout -out "$work/ca.key"
openssl req -new -x509 -key "$work/ca.key" -config "$work/ca.cnf" \
    -extensions v3_ca -days 3650 -sha256 -out "$work/ca.pem"

openssl ecparam -name prime256v1 -genkey -noout -out "$work/signer.ec.key"
openssl pkcs8 -topk8 -nocrypt -in "$work/signer.ec.key" -out "$work/signer.key"
openssl req -new -key "$work/signer.key" -config "$work/signer.cnf" -out "$work/signer.csr"
openssl x509 -req -in "$work/signer.csr" -CA "$work/ca.pem" -CAkey "$work/ca.key" \
    -CAcreateserial -extfile "$work/signer.cnf" -extensions v3_signer \
    -days 3650 -sha256 -out "$work/signer.pem"

cat "$work/signer.pem" "$work/ca.pem" > "$work/chain.pem"
cp "$work/ca.pem" "$certs/test-root-ca.pem"
cp "$work/chain.pem" "$certs/test-signer-chain.pem"

# --- Base image: a synthetic gradient with geometric shapes, no metadata ---

magick -size 640x480 gradient:'#2b5876'-'#4e4376' \
    -fill '#f5f5f5' -draw 'circle 220,240 220,140' \
    -fill '#e0a040' -draw 'rectangle 380,160 540,320' \
    -strip -quality 90 "$work/base.jpg"

# --- Fictitious EXIF values (position at sea, test serials, test name) ---

add_exif() {
    exiftool -q -overwrite_original \
        -EXIF:Make='TestMake' -EXIF:Model='TestModel' \
        -EXIF:SerialNumber='TEST-BODY-0001' \
        -EXIF:LensSerialNumber='TEST-LENS-0001' \
        -EXIF:Artist='Test Person (fictitious)' \
        -EXIF:GPSLatitude=52.4 -EXIF:GPSLatitudeRef=N \
        -EXIF:GPSLongitude=3.6 -EXIF:GPSLongitudeRef=E \
        "$1"
}

# --- Manifests ---

common_head='"claim_generator_info": [{"name": "C2PA_ResourceSpace test fixtures", "version": "1"}],
    "alg": "es256",
    "private_key": "'"$work/signer.key"'",
    "sign_cert": "'"$work/chain.pem"'"'

created_action='{
        "label": "c2pa.actions",
        "data": {"actions": [{
            "action": "c2pa.created",
            "digitalSourceType": "http://cv.iptc.org/newscodes/digitalsourcetype/algorithmicMedia"
        }]}
    }'

cat > "$work/manifest-c.json" <<EOF
{
    $common_head,
    "title": "C-signed.jpg",
    "assertions": [$created_action]
}
EOF

cat > "$work/manifest-d.json" <<EOF
{
    $common_head,
    "title": "D-signed-personal.jpg",
    "assertions": [
        $created_action,
        {
            "label": "stds.exif",
            "data": {
                "@context": {
                    "exif": "http://ns.adobe.com/exif/1.0/",
                    "exifEX": "http://cipa.jp/exif/2.32/"
                },
                "exif:GPSLatitude": "52,24.0N",
                "exif:GPSLongitude": "3,36.0E",
                "exifEX:BodySerialNumber": "TEST-BODY-0001"
            }
        }
    ]
}
EOF

# --- Fixtures ---

cp "$work/base.jpg" "$img/A-plain.jpg"

cp "$work/base.jpg" "$img/B-exif-personal.jpg"
add_exif "$img/B-exif-personal.jpg"

c2patool "$work/base.jpg" -m "$work/manifest-c.json" -o "$img/C-signed.jpg" -f >/dev/null

cp "$work/base.jpg" "$work/d-in.jpg"
add_exif "$work/d-in.jpg"
c2patool "$work/d-in.jpg" -m "$work/manifest-d.json" -o "$img/D-signed-personal.jpg" -f >/dev/null

echo "Fixtures written to $img"
echo "Tools: ImageMagick $(magick -version | head -1 | awk '{print $3}'), ExifTool $(exiftool -ver), $(c2patool --version), $(openssl version | awk '{print $1, $2}')"
