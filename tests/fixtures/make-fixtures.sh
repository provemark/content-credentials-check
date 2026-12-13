#!/usr/bin/env bash
# Generate neutral test images for C2PA_ResourceSpace.
#
# A  no Content Credentials, no metadata
# B  no Content Credentials, fictitious GPS, serial numbers and artist in EXIF
# C  Content Credentials, no metadata in file or manifest
# D  Content Credentials, the same fictitious EXIF in the file and an EXIF
#    assertion with GPS and serial number in the manifest
# E  Content Credentials in a small uncompressed TIFF (classic, little-endian),
#    no metadata in file or manifest
# E-changed  E with one byte of image data changed after signing
# F  Content Credentials signed with a test certificate that was valid for
#    one minute around the moment of signing and has expired since; no
#    time-stamp (SPEC-013). The script waits until that minute is over.
# G  Content Credentials with fictitious personal data in stds.exif (upper-case
#    prefix and namespace URI), c2pa.metadata, cawg.metadata and CreativeWork,
#    and copyright and credit in the file (SPEC-003 amendment 1)
# H  no Content Credentials; a maker note in Canon's form holding a fictitious
#    serial number, an EXIF thumbnail and a Photoshop thumbnail (SPEC-014).
#    ExifTool cannot write a maker note, so the script writes that EXIF
#    segment itself; ExifTool then adds the thumbnails.
# I  Content Credentials of a crop of the base image, with as ingredient a
#    signed parent whose manifest title is a fictitious personal file name;
#    the credentials carry the parent's thumbnail and the parent's manifest
#    with its title and claim thumbnail (SPEC-015). c2patool writes the
#    ingredient itself without a title.
# J  Content Credentials with, in the file and in cawg.metadata, the fictitious
#    name of a person in the picture, a rights owner and places by name
#    (SPEC-017)
# K  Content Credentials with as ingredient a signed parent whose signer's
#    certificate names a fictitious person and whose c2pa.edited action has a
#    description naming that person (SPEC-028)
# L  I signed again with I as parent ingredient, and the ingredient thumbnail
#    in I's manifest redacted, with a c2pa.redacted action (SPEC-028)
#
# All images are synthetic colour patterns; all values are fictitious; the
# signer is a throw-away test CA created on every run. Its private keys live
# in a temporary directory and are deleted on exit: they never enter the
# repository. The public certificates are written to certs/.
#
# Requires: ImageMagick 7 (magick), ExifTool, c2patool, openssl, xxd, python3.

set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
img="$here/images"
certs="$here/certs"
mkdir -p "$img" "$certs"

for tool in magick exiftool c2patool openssl xxd python3; do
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

# A second signer for K (SPEC-028) whose certificate names a fictitious person.
sed 's/CN = C2PA_ResourceSpace TEST Signer - not trusted/CN = Test Person (fictitious) - TEST, not trusted/' \
    "$work/signer.cnf" > "$work/person.cnf"
openssl req -new -key "$work/signer.key" -config "$work/person.cnf" -out "$work/person.csr"
openssl x509 -req -in "$work/person.csr" -CA "$work/ca.pem" -CAkey "$work/ca.key" \
    -CAcreateserial -extfile "$work/person.cnf" -extensions v3_signer \
    -days 3650 -sha256 -out "$work/person.pem"
cat "$work/person.pem" "$work/ca.pem" > "$work/person-chain.pem"

# A short-lived signer for F: valid from one minute before to one minute
# after now. c2patool refuses a certificate that is already expired.
utc() { date -u -r "$1" +%Y%m%d%H%M%SZ 2>/dev/null || date -u -d "@$1" +%Y%m%d%H%M%SZ; }
short_until=$(( $(date +%s) + 60 ))
sed 's/TEST Signer - not trusted/TEST Expired Signer - not trusted/' \
    "$work/signer.cnf" > "$work/short.cnf"
openssl req -new -key "$work/signer.key" -config "$work/short.cnf" -out "$work/short.csr"
openssl x509 -req -in "$work/short.csr" -CA "$work/ca.pem" -CAkey "$work/ca.key" \
    -CAcreateserial -extfile "$work/short.cnf" -extensions v3_signer \
    -not_before "$(utc $(( short_until - 120 )))" -not_after "$(utc "$short_until")" \
    -sha256 -out "$work/short.pem"
cat "$work/short.pem" "$work/ca.pem" > "$work/short-chain.pem"
cp "$work/ca.pem" "$certs/test-root-ca.pem"
cp "$work/chain.pem" "$certs/test-signer-chain.pem"
cp "$work/short-chain.pem" "$certs/test-short-lived-signer-chain.pem"
cp "$work/person-chain.pem" "$certs/test-person-signer-chain.pem"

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

cat > "$work/manifest-p.json" <<EOF
{
    $common_head,
    "title": "portrait-test-person-fictitious.jpg",
    "assertions": [$created_action]
}
EOF

cat > "$work/manifest-i.json" <<EOF
{
    $common_head,
    "title": "I-signed-ingredient.jpg"
}
EOF

# K's parent: signed by the person signer, with an action text naming the person
cat > "$work/manifest-kp.json" <<EOF
{
    "claim_generator_info": [{"name": "C2PA_ResourceSpace test fixtures", "version": "1"}],
    "alg": "es256",
    "private_key": "$work/signer.key",
    "sign_cert": "$work/person-chain.pem",
    "title": "K-parent.jpg",
    "assertions": [{
        "label": "c2pa.actions",
        "data": {"actions": [
            {"action": "c2pa.created",
             "digitalSourceType": "http://cv.iptc.org/newscodes/digitalsourcetype/algorithmicMedia"},
            {"action": "c2pa.edited", "description": "Retouched for Test Person (fictitious)"}
        ]}
    }]
}
EOF

cat > "$work/manifest-k.json" <<EOF
{
    $common_head,
    "title": "K-signed-earlier-signer.jpg"
}
EOF

cat > "$work/manifest-e.json" <<EOF
{
    $common_head,
    "title": "E-signed.tif",
    "assertions": [$created_action]
}
EOF

sed -e "s#$work/chain.pem#$work/short-chain.pem#" -e 's/E-signed.tif/F-signed-expired.jpg/' \
    "$work/manifest-e.json" > "$work/manifest-f.json"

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

# G (SPEC-003 amendment 1): the same personal data written as real
# writers do: stds.exif with Truepic's upper-case prefix and namespace URI,
# c2pa.metadata with other prefixes, cawg.metadata, and a capitalised
# CreativeWork key. Fictitious values only.
cat > "$work/manifest-g.json" <<EOF
{
    $common_head,
    "title": "G-signed-metadata.jpg",
    "assertions": [
        $created_action,
        {
            "label": "stds.exif",
            "data": {
                "@context": {"EXIF": "http://ns.adobe.com/EXIF/1.0/"},
                "EXIF:GPSLatitude": "52,24.0N",
                "EXIF:GPSLongitude": "3,36.0E"
            }
        },
        {
            "label": "c2pa.metadata",
            "data": {
                "@context": {"ex": "http://ns.adobe.com/exif/1.0/", "exx": "http://cipa.jp/exif/1.0/"},
                "ex:GPSLatitude": "52,24.0N",
                "ex:GPSLongitude": "3,36.0E",
                "exx:BodySerialNumber": "TEST-BODY-0001"
            }
        },
        {
            "label": "cawg.metadata",
            "data": {
                "@context": {
                    "dc": "http://purl.org/dc/elements/1.1/",
                    "photoshop": "http://ns.adobe.com/photoshop/1.0/"
                },
                "dc:creator": ["Test Person (fictitious)"],
                "dc:rights": "Test Rights Holder (fictitious)",
                "photoshop:Credit": "Test Credit (fictitious)"
            }
        },
        {
            "label": "stds.schema-org.CreativeWork",
            "data": {
                "@context": "http://schema.org/",
                "@type": "CreativeWork",
                "CopyrightHolder": "Test Rights Holder (fictitious)"
            }
        }
    ]
}
EOF

# J (SPEC-017): a person in the picture, a rights owner and places, under
# prefixes other than the usual ones for two of the namespaces. Fictitious.
cat > "$work/manifest-j.json" <<EOF
{
    $common_head,
    "title": "J-signed-people-places.jpg",
    "assertions": [
        $created_action,
        {
            "label": "cawg.metadata",
            "data": {
                "@context": {
                    "ext": "http://iptc.org/std/Iptc4xmpExt/2008-02-29/",
                    "r": "http://ns.adobe.com/xap/1.0/rights/",
                    "Iptc4xmpCore": "http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/",
                    "photoshop": "http://ns.adobe.com/photoshop/1.0/"
                },
                "ext:PersonInImage": ["Test Person (fictitious)"],
                "ext:LocationCreated": [{"ext:City": "Testcity (fictitious)"}],
                "r:Owner": ["Test Owner (fictitious)"],
                "Iptc4xmpCore:Location": "Test Street (fictitious)",
                "photoshop:City": "Testcity (fictitious)",
                "photoshop:Country": "Testland (fictitious)"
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

magick "$work/base.jpg" -resize 160x120 -strip -depth 8 -compress none \
    -endian LSB "TIFF:$work/base.tif"
c2patool "$work/base.tif" -m "$work/manifest-e.json" -o "$img/E-signed.tif" -f >/dev/null

# E-changed: one byte of image data, inverted. The image data of an
# uncompressed TIFF written by ImageMagick starts at the first strip offset.
cp "$img/E-signed.tif" "$img/E-signed-changed.tif"
offset=$(exiftool -s3 -StripOffsets "$img/E-signed.tif" | awk '{print $1}')
byte=$(od -An -tu1 -j "$offset" -N1 "$img/E-signed.tif" | tr -d ' ')
printf '%02x' $((255 - byte)) | xxd -r -p |
    dd of="$img/E-signed-changed.tif" bs=1 seek="$offset" conv=notrunc 2>/dev/null

cp "$work/base.jpg" "$work/g-in.jpg"
exiftool -q -overwrite_original \
    -EXIF:Copyright='Test Rights Holder (fictitious)' \
    -IPTC:Credit='Test Credit (fictitious)' \
    -XMP-dc:Rights='Test Rights Holder (fictitious)' \
    "$work/g-in.jpg"
c2patool "$work/g-in.jpg" -m "$work/manifest-g.json" -o "$img/G-signed-metadata.jpg" -f >/dev/null

# H: an EXIF segment (big-endian TIFF) with IFD0 Make "Canon", Model
# "TestModel" and an Exif IFD whose MakerNote (0x927c) is a Canon-form IFD
# with one entry: SerialNumber (0x000c, int32u) 12345678, fictitious. It is
# inserted right after the JPEG start marker; ExifTool then adds an EXIF
# thumbnail and a Photoshop thumbnail made from the base image.
python3 -I - "$work/base.jpg" "$work/h-in.jpg" <<'EOF'
import struct
import sys

src, dst = sys.argv[1], sys.argv[2]


def ifd(entries, base):
    # entries: (tag, type, count, value); values over 4 bytes follow the IFD
    body, data = b'', b''
    first_free = base + 2 + 12 * len(entries) + 4
    for tag, typ, count, value in entries:
        if len(value) <= 4:
            body += struct.pack('>HHI', tag, typ, count) + value.ljust(4, b'\0')
        else:
            body += struct.pack('>HHII', tag, typ, count, first_free + len(data))
            data += value + (b'\0' if len(value) % 2 else b'')
    return struct.pack('>H', len(entries)) + body + struct.pack('>I', 0) + data


maker = struct.pack('>H', 1) + struct.pack('>HHII', 0x000c, 4, 1, 12345678) + struct.pack('>I', 0)
make, model = b'Canon\0', b'TestModel\0'
ifd0_len = 2 + 12 * 3 + 4 + len(make) + len(model)
exif_at = 8 + ifd0_len + ifd0_len % 2
ifd0 = ifd([(0x010f, 2, len(make), make), (0x0110, 2, len(model), model),
            (0x8769, 4, 1, struct.pack('>I', exif_at))], 8)
ifd0 += b'\0' * (exif_at - 8 - len(ifd0))
tiff = b'MM\0\x2a' + struct.pack('>I', 8) + ifd0 + ifd([(0x927c, 7, len(maker), maker)], exif_at)
app1 = b'Exif\0\0' + tiff
jpg = open(src, 'rb').read()
assert jpg[:2] == b'\xff\xd8'
open(dst, 'wb').write(jpg[:2] + b'\xff\xe1' + struct.pack('>H', len(app1) + 2) + app1 + jpg[2:])
EOF
magick "$work/base.jpg" -resize 160x120 -strip "$work/thumb.jpg"
exiftool -q -overwrite_original \
    "-ThumbnailImage<=$work/thumb.jpg" "-PhotoshopThumbnail<=$work/thumb.jpg" \
    "$work/h-in.jpg"
cp "$work/h-in.jpg" "$img/H-maker-note.jpg"

# I: the parent is the whole base image, signed; I is its left half,
# signed with the parent as ingredient.
c2patool "$work/base.jpg" -m "$work/manifest-p.json" -o "$work/parent.jpg" -f >/dev/null
magick "$work/base.jpg" -crop 320x480+0+0 +repage -strip -quality 90 "$work/i-in.jpg"
c2patool "$work/i-in.jpg" -m "$work/manifest-i.json" -p "$work/parent.jpg" \
    -o "$img/I-signed-ingredient.jpg" -f >/dev/null

# K: the parent signed by the person signer; K signed with it as ingredient.
c2patool "$work/base.jpg" -m "$work/manifest-kp.json" -o "$work/k-parent.jpg" -f >/dev/null
c2patool "$work/base.jpg" -m "$work/manifest-k.json" -p "$work/k-parent.jpg" \
    -o "$img/K-signed-earlier-signer.jpg" -f >/dev/null

# L: I as parent ingredient, the ingredient thumbnail in I's manifest redacted.
i_label="$(c2patool "$img/I-signed-ingredient.jpg" | python3 -c 'import json, sys; print(json.load(sys.stdin)["active_manifest"])')"
i_thumb="$(c2patool "$img/I-signed-ingredient.jpg" --detailed | python3 -c '
import json, sys
label = sys.argv[1]
store = json.load(sys.stdin)
names = [n for n in store["manifests"][label]["assertion_store"] if n.startswith("c2pa.thumbnail.ingredient")]
print(names[0])' "$i_label")"
redacted="self#jumbf=/c2pa/$i_label/c2pa.assertions/$i_thumb"
cat > "$work/manifest-l.json" <<EOF
{
    $common_head,
    "title": "L-signed-redacted-thumbnail.jpg",
    "redactions": ["$redacted"],
    "assertions": [{
        "label": "c2pa.actions",
        "data": {"actions": [{"action": "c2pa.redacted", "reason": "c2pa.PII.present",
                              "parameters": {"redacted": "$redacted"}}]}
    }]
}
EOF
magick "$work/base.jpg" -crop 320x480+0+0 +repage -strip -quality 90 "$work/l-in.jpg"
c2patool "$work/l-in.jpg" -m "$work/manifest-l.json" -p "$img/I-signed-ingredient.jpg" \
    -o "$img/L-signed-redacted-thumbnail.jpg" -f >/dev/null

cp "$work/base.jpg" "$work/j-in.jpg"
exiftool -q -overwrite_original \
    -XMP-iptcExt:PersonInImage='Test Person (fictitious)' \
    '-XMP-mwg-rs:RegionInfo={AppliedToDimensions={W=640,H=480,Unit=pixel},RegionList=[{Area={W=0.1,H=0.1,X=0.5,Y=0.5,Unit=normalized},Name=Test Person (fictitious),Type=Face}]}' \
    -XMP-xmpRights:Owner='Test Owner (fictitious)' \
    -IPTC:City='Testcity (fictitious)' -IPTC:Country-PrimaryLocationName='Testland (fictitious)' \
    -XMP-iptcCore:Location='Test Street (fictitious)' \
    -XMP-iptcExt:LocationCreatedSublocation='Test Street (fictitious)' \
    -XMP-iptcExt:LocationCreatedGPSLatitude='52.4' -XMP-iptcExt:LocationCreatedGPSLongitude='3.6' \
    "$work/j-in.jpg"
c2patool "$work/j-in.jpg" -m "$work/manifest-j.json" -o "$img/J-signed-people-places.jpg" -f >/dev/null

# F: sign while the short-lived certificate is valid, then wait it out.
c2patool "$work/base.jpg" -m "$work/manifest-f.json" -o "$img/F-signed-expired.jpg" -f >/dev/null
while [ "$(date +%s)" -le "$short_until" ]; do sleep 1; done

echo "Fixtures written to $img"
echo "Tools: ImageMagick $(magick -version | head -1 | awk '{print $3}'), ExifTool $(exiftool -ver), $(c2patool --version), $(openssl version | awk '{print $1, $2}')"
