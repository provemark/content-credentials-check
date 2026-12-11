#!/usr/bin/env python3
"""What is left in an image after removing its metadata, before SPEC-025 to 027.

Makes JPEG, PNG, WebP and TIFF images with a marked fictitious value in every
place it can think of, signs a copy of each with a throw-away test
certificate, cleans them in several ways, and reports per result which
marked values are left, whether Content Credentials are left, what the
plugin's own checks find, and whether the pixels, the orientation and the
colour profile are the same.

Usage: tests/measurements/clean-copy.py [--verbose]
Needs on the host: ImageMagick 7, ExifTool, c2patool, openssl, Docker (image
docker-resourcespace: ExifTool and ImageMagick as ResourceSpace has them).
Leaves nothing behind.
"""
import hashlib
import json
import os
import pathlib
import re
import shutil
import struct
import subprocess
import sys
import tempfile
import zlib

ROOT = pathlib.Path(__file__).resolve().parents[2]
VERBOSE = '--verbose' in sys.argv

# name: command; {f} is the file, changed in place
KEEP = '--icc_profile:all -tagsfromfile @ -Orientation'
WAYS = {
    'resourcespace': 'exiftool -m -overwrite_original -E -gps:all= -EXIF:all= -XMP:all= -IPTC:all= {f}',
    'all': 'exiftool -m -overwrite_original -all= {f}',
    'all+icc+orientation': 'exiftool -m -overwrite_original -all= ' + KEEP + ' {f}',
    'all+icc+orientation+ifd0': 'exiftool -m -overwrite_original -all= -CommonIFD0= ' + KEEP + ' {f}',
    'fullest': 'exiftool -m -overwrite_original -all= -CommonIFD0= -IFD0:DocumentName= -IFD0:HostComputer= -IFD1:all= '
               + KEEP + ' -ColorSpaceTags {f}',
    'imagemagick': "convert {f} -auto-orient +profile '!icc,*' -set comment '' +set comment {f}",
    'imagemagick+strip': "convert {f} -auto-orient -strip {f}",
}


def run(*args, **kw):
    return subprocess.run([str(a) for a in args], check=True, capture_output=True, **kw).stdout


def exiftool(path, *args):
    run('exiftool', '-q', '-m', '-overwrite_original', *args, path)


def jpeg_segment(marker, body):
    return bytes([0xff, marker]) + struct.pack('>H', len(body) + 2) + body


def png_chunk(kind, body):
    return struct.pack('>I', len(body)) + kind + body + struct.pack('>I', zlib.crc32(kind + body))


def make(work):
    """The unsigned images, by name; every value is fictitious and starts with ZQ."""
    icc = work / 'p3.icc'
    shutil.copy('/System/Library/ColorSync/Profiles/Display P3.icc', icc)
    base = work / 'base.png'
    run('magick', '-size', '640x480', 'gradient:#2b5876-#4e4376', '-fill', '#e0a040',
        '-draw', 'rectangle 380,160 540,320', base)
    with_icc = f'-ICC_Profile<={icc}'
    thumb = work / 'thumb.jpg'
    run('magick', base, '-resize', '160x120', '-strip', '-set', 'comment', 'ZQ-THUMB', thumb)
    exif = ['-EXIF:Artist=ZQ-EXIF', '-EXIF:SerialNumber=ZQ-SERIAL', '-EXIF:GPSLatitude=52.4',
            '-EXIF:GPSLatitudeRef=N', '-EXIF:GPSAreaInformation=ZQ-GPS', '-EXIF:Orientation#=6',
            '-EXIF:ImageDescription=ZQ-DESCRIPTION', '-EXIF:Software=ZQ-SOFTWARE',
            '-EXIF:XPAuthor=ZQ-XP', '-EXIF:HostComputer=ZQ-HOST', '-EXIF:DocumentName=ZQ-DOCNAME']
    xmp = ['-XMP-dc:Creator=ZQ-XMP', '-XMP-iptcExt:PersonInImage=ZQ-PERSON']
    files = {}

    jpg = work / 'jpeg.jpg'
    shutil.copy(ROOT / 'tests/fixtures/images/H-maker-note.jpg', jpg)
    exiftool(jpg, *exif, *xmp, '-IPTC:By-line=ZQ-IPTC', '-Comment=ZQ-COMMENT',
             with_icc, f'-ThumbnailImage<={thumb}', f'-PhotoshopThumbnail<={thumb}',
             '-XMP-dc:Description=' + 'ZQ-EXTXMP ' * 8000)
    data = jpg.read_bytes()
    extra = b''.join([
        jpeg_segment(0xe5, b'ZQ-APP5 unknown'),
        jpeg_segment(0xee, b'Adobx\0ZQ-APP14'), jpeg_segment(0xfe, b'ZQ-COMMENT2'),
    ])
    jpg.write_bytes(data[:2] + extra + data[2:])
    files['jpeg'] = jpg
    cmyk = work / 'jpeg-cmyk.jpg'  # its colours hang on an Adobe segment
    run('magick', base, '-colorspace', 'CMYK', cmyk)
    exiftool(cmyk, *exif, *xmp)
    files['jpeg-cmyk'] = cmyk
    adobe = work / 'jpeg-adobergb.jpg'  # its colour space is in the EXIF only
    run('magick', base, adobe)
    exiftool(adobe, *exif, '-EXIF:ColorSpace#=65535', '-EXIF:InteropIndex=R03')
    files['jpeg-adobergb'] = adobe

    png = work / 'png.png'
    shutil.copy(base, png)
    exiftool(png, with_icc, *exif, *xmp, '-IPTC:By-line=ZQ-IPTC', '-PNG:Comment=ZQ-COMMENT', '-PNG:Author=ZQ-AUTHOR')
    data = png.read_bytes()
    extra = png_chunk(b'prVt', b'ZQ-CHUNK unknown') + png_chunk(b'zTXt', b'ZQ\0\0' + zlib.compress(b'ZQ-ZTXT'))
    extra += png_chunk(b'iTXt', b'ZQ2\0\0\0\0\0ZQ-ITXT')
    data = data[:33] + extra + data[33:]
    data = data[:-12] + png_chunk(b'tEXt', b'Comment\0ZQ-LATE') + data[-12:]
    png.write_bytes(data)
    files['png'] = png

    for name, options in {'webp': ['-quality', '90'], 'webp-lossless': ['-define', 'webp:lossless=true']}.items():
        webp = work / f'{name}.webp'
        run('magick', base, *options, webp)
        exiftool(webp, with_icc, *exif, *xmp)
        data = webp.read_bytes()
        data += b'TEST' + struct.pack('<I', 16) + b'ZQ-CHUNK unknown'
        webp.write_bytes(data[:4] + struct.pack('<I', len(data) - 8) + data[8:])
        files[name] = webp

    tif = work / 'tiff.tif'
    run('magick', base, '-compress', 'none', '-endian', 'LSB', tif)
    exiftool(tif, with_icc, *exif, *xmp, '-IPTC:By-line=ZQ-IPTC', '-IFD0:Copyright=ZQ-COPYRIGHT')
    files['tiff'] = tif
    pages = work / 'tiff-pages.tif'
    run('magick', base, '(', base, '-negate', ')', '-compress', 'none', '-endian', 'LSB', pages)
    exiftool(pages, with_icc, *exif, *xmp, '-IFD1:Artist=ZQ-PAGE2', '-IFD1:ImageDescription=ZQ-PAGE2B')
    files['tiff-pages'] = pages
    return files


def sign(work, files):
    (work / 'ca.cnf').write_text(
        '[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=C2PA_ResourceSpace TEST\n'
        'CN=C2PA_ResourceSpace TEST - not trusted\n[ca]\nbasicConstraints=critical,CA:TRUE\n'
        'keyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n[leaf]\n'
        'basicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\n'
        'extendedKeyUsage=emailProtection\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n')
    (work / 'leaf.cnf').write_text((work / 'ca.cnf').read_text().replace(
        'CN=C2PA_ResourceSpace TEST - not', 'CN=C2PA_ResourceSpace TEST Signer - not'))
    ssl = lambda *a: run('openssl', *a, cwd=work)  # noqa: E731
    for k in ('ca', 'leaf'):
        ssl('genpkey', '-algorithm', 'EC', '-pkeyopt', 'ec_paramgen_curve:P-256', '-out', f'{k}.key')
    ssl('req', '-new', '-x509', '-key', 'ca.key', '-config', 'ca.cnf', '-extensions', 'ca', '-days', '2',
        '-sha256', '-out', 'ca.pem')
    ssl('req', '-new', '-key', 'leaf.key', '-config', 'leaf.cnf', '-out', 'leaf.csr')
    ssl('x509', '-req', '-in', 'leaf.csr', '-CA', 'ca.pem', '-CAkey', 'ca.key', '-CAcreateserial',
        '-extfile', 'ca.cnf', '-extensions', 'leaf', '-days', '2', '-sha256', '-out', 'leaf.pem')
    (work / 'chain.pem').write_text((work / 'leaf.pem').read_text() + (work / 'ca.pem').read_text())
    manifest = work / 'manifest.json'
    manifest.write_text(json.dumps({
        'alg': 'es256', 'private_key': str(work / 'leaf.key'), 'sign_cert': str(work / 'chain.pem'),
        'title': 'ZQ-TITLE.jpg',
        'assertions': [
            {'label': 'c2pa.actions', 'data': {'actions': [{
                'action': 'c2pa.created',
                'digitalSourceType': 'http://cv.iptc.org/newscodes/digitalsourcetype/algorithmicMedia'}]}},
            {'label': 'cawg.metadata', 'data': {
                '@context': {'dc': 'http://purl.org/dc/elements/1.1/'}, 'dc:creator': ['ZQ-CREDENTIALS']}},
        ]}))
    signed = {}
    for name, path in files.items():
        out = work / f'{name}-signed{path.suffix}'
        try:
            run('c2patool', path, '-m', manifest, '-o', out, '-f')
            signed[f'{name}-signed'] = out
        except subprocess.CalledProcessError as e:
            print(f'not signed: {name}: {e.stderr.decode()[:200]}')
    return signed


def extras(work, files):
    """Data after the image, a further image, and a file that is cut off."""
    out = {}
    tail_image = work / 'tail.jpg'
    run('magick', '-size', '64x64', 'xc:red', '-set', 'comment', 'ZQ-TAILIMAGE', tail_image)
    for name, path in files.items():
        data = path.read_bytes()
        for kind, after in {'text': b'ZQ-TAIL text', 'image': tail_image.read_bytes()}.items():
            p = work / f'{name}-after-{kind}{path.suffix}'
            p.write_bytes(data + after)
            out[f'{name}-after-{kind}'] = p
        p = work / f'{name}-cut{path.suffix}'
        p.write_bytes(data[:len(data) * 3 // 4])
        out[f'{name}-cut'] = p
    # MPF, as a phone writes it: an index in APP2 and a second image after the first
    data, second = files['jpeg'].read_bytes(), tail_image.read_bytes()

    def mpf(first, offset):
        tiff = b'II*\0' + struct.pack('<I', 8) + struct.pack('<H', 3)
        tiff += struct.pack('<HHI4s', 0xb000, 7, 4, b'0100') + struct.pack('<HHII', 0xb001, 4, 1, 2)
        tiff += struct.pack('<HHII', 0xb002, 7, 32, 50) + struct.pack('<I', 0)
        tiff += struct.pack('<IIIHH', 0x030000, first, 0, 0, 0) + struct.pack('<IIIHH', 0, len(second), offset, 0, 0)
        return jpeg_segment(0xe2, b'MPF\0' + tiff)
    size = len(data) + len(mpf(0, 0))
    p = work / 'jpeg-mpf.jpg'
    p.write_bytes(data[:2] + mpf(size, size - 10) + data[2:] + second)
    out['jpeg-mpf'] = p
    return out


INSPECT = r'''<?php
require '/plugin/include/autoload.php';
require '/plugin/vendor/autoload.php';
foreach (['privacy', 'verification', 'after_image'] as $f) { require_once "/plugin/include/$f.php"; }
foreach (array_slice($argv, 1) as $path) {
    $json = c2pa_check_run_exiftool('exiftool', $path);
    $found = is_array($json) ? array_column(c2pa_check_file_findings($json), 'category') : ['exiftool failed'];
    if (is_array($json) && c2pa_check_file_after_image($path, $json)) { $found[] = 'after_image'; }
    try {
        $v = c2pa_check_verify_stream(fopen($path, 'rb'));
        $c2pa = $v['has_manifest'] ? $v['state'] : 'none';
    } catch (Throwable $e) { $c2pa = 'error: ' . get_class($e); }
    echo json_encode(['file' => basename($path), 'found' => array_values(array_unique($found)), 'c2pa' => $c2pa]), "\n";
}
'''


def look(path):
    """What can be read in the file, with the newest ExifTool at hand and in its bytes."""
    tags = subprocess.run(['exiftool', '-j', '-G1', '-a', '-u', '-ee', '-b', str(path)], capture_output=True).stdout
    data = path.read_bytes()
    haystack = data + tags
    # what is compressed in a PNG
    at = 0
    while (at := data.find(b'\x78\x9c', at)) >= 0:
        try:
            haystack += zlib.decompressobj().decompress(data[at:], 4096)
        except zlib.error:
            pass
        at += 1
    marks = sorted({m.decode() for m in re.findall(rb'ZQ-[A-Z0-9]+', haystack)} & set(MARKS))
    info = json.loads(subprocess.run(['exiftool', '-j', '-n', '-Orientation', '-InteropIndex', '-MakerNotes:SerialNumber', '-FileType',
                                      '-Error', '-Warning', str(path)], capture_output=True).stdout or b'[{}]')[0]
    if info.get('SerialNumber') == 12345678:
        marks.append('maker note')
    icc = subprocess.run(['exiftool', '-b', '-icc_profile', str(path)], capture_output=True).stdout
    return {'marks': marks, 'orientation': info.get('Orientation'), 'icc': hashlib.sha256(icc).hexdigest() if icc else None,
            'credentials': b'jumb' in data or b'c2pa' in data, 'interop': info.get('InteropIndex'), 'warning': info.get('Warning') or info.get('Error'),
            'size': len(data)}


MARKS = ['ZQ-' + m for m in (
    'EXIF SERIAL GPS DESCRIPTION SOFTWARE XP HOST DOCNAME XMP PERSON IPTC COMMENT COMMENT2 THUMB EXTXMP APP5 APP14 '
    ' AUTHOR CHUNK ZTXT ITXT LATE COPYRIGHT PAGE2 PAGE2B TITLE CREDENTIALS TAIL TAILIMAGE').split()]


def same_pixels(a, b, orient):
    flags = ['-auto-orient'] if orient else []
    def pixels(p):  # noqa: E306
        r = subprocess.run(['magick', str(p), *flags, '-depth', '8', 'rgb:-'], capture_output=True)
        return r.stdout
    x, y = pixels(a), pixels(b)
    if not x or not y:
        return 'unreadable'
    if x == y:
        return 'same'
    if len(x) != len(y):
        return 'other size'
    return f'differ (at most {max(abs(i - j) for i, j in zip(x, y))})'


def main():
    home = pathlib.Path.home()
    work = pathlib.Path(tempfile.mkdtemp(prefix='.c2pa-clean.', dir=home))  # under home: Docker can read it
    try:
        files = make(work)
        files |= sign(work, files) | extras(work, files)
        print('tools:', 'ExifTool host', run('exiftool', '-ver').decode().strip())
        for name, path in files.items():
            before = look(path)
            print(f"before {name}: {len(before['marks'])} marked values, credentials {before['credentials']},"
                  f" orientation {before['orientation']}, icc {bool(before['icc'])}, warning {before['warning']}")
            if VERBOSE:
                print('   ', ' '.join(before['marks']))
        out = work / 'out'
        out.mkdir()
        jobs, script = [], ['cd /work/out']
        for way, command in WAYS.items():
            for where in ('container', 'host') if command.startswith('exiftool') else ('container',):
                for name, path in files.items():
                    target = out / f'{name}@{way}@{where}{path.suffix}'
                    shutil.copy(path, target)
                    jobs.append((name, path, way, where, target))
                    if where == 'host':
                        r = subprocess.run(command.format(f=f"'{target}'"), shell=True, capture_output=True)
                        (out / (target.name + '.exit')).write_text(str(r.returncode))
                    else:
                        script.append(f"{command.format(f=chr(39) + target.name + chr(39))} >/dev/null 2>&1;"
                                      f" echo $? > '{target.name}.exit'")
        script.append('php -d memory_limit=1G /work/inspect.php $(ls /work/out/* | grep -v exit$) > /work/inspect.jsonl')
        (work / 'inspect.php').write_text(INSPECT)
        (work / 'job.sh').write_text('\n'.join(script))
        run('docker', 'run', '--rm', '-v', f'{work}:/work', '-v', f"{ROOT / 'plugin/c2pa_check'}:/plugin:ro",
            '--entrypoint', 'sh', 'docker-resourcespace', '/work/job.sh')
        inspected = {}
        for line in (work / 'inspect.jsonl').read_text().splitlines():
            if line.startswith('{'):
                row = json.loads(line)
                inspected[row['file']] = row
        for name, path, way, where, target in jobs:
            code = (out / (target.name + '.exit')).read_text().strip()
            old, new, plugin = look(path), look(target), inspected.get(target.name, {})
            oriented = old['orientation'] in (None, 1) or new['orientation'] == old['orientation'] \
                or way.startswith('imagemagick')
            print(json.dumps({
                'way': way, 'where': where, 'file': name, 'exit': code, 'left': new['marks'],
                'credentials': new['credentials'], 'plugin': plugin.get('found'), 'c2pa': plugin.get('c2pa'),
                'orientation': oriented, 'icc': new['icc'] == old['icc'] and new['interop'] == old['interop'],
                'pixels': same_pixels(path, target, way.startswith('imagemagick')),
                'unchanged': path.read_bytes() == target.read_bytes(), 'warning': new['warning']}))
    finally:
        shutil.rmtree(work)


if __name__ == '__main__':
    main()
