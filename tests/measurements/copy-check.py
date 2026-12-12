#!/usr/bin/env python3
"""Does a strict check of a cleaned copy catch every leftover? Step 1 of SPEC-027.

Makes the test images of clean-copy.py (marked fictitious values in every
place it can think of, signed with a throw-away test certificate, with data
after the image, cut off), cleans a copy of each as SPEC-027 proposes, and
checks the copy as SPEC-027 AC3 proposes:

  1. ExifTool ended without an error;
  2. ExifTool lists no tag outside a fixed list;
  3. the copy's parts are of kinds on a fixed list per format, with nothing
     after the end of the image (a TIFF: one page);
  4. no Content Credentials, and the plugin's own checks find nothing;
  5. the copy is one image that ImageMagick can read, of the width and height
     ExifTool reads in the original; the original has one page.

Then compares the verdict with what is really left in the copy (the marked
values, by clean-copy.py's look()). A copy the check passes while something
is left is a miss; that must not happen.

Usage: tests/measurements/copy-check.py [--tags | --time]
  --tags  also print every tag ExifTool lists in the copies, to settle the list
  --time  instead: how long cleaning and checking take for one large file per
          format (48 megapixels, with the metadata of the test JPEG)
Needs what clean-copy.py needs. Leaves nothing behind.
"""
import importlib.util
import json
import pathlib
import shutil
import struct
import subprocess
import sys
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.dont_write_bytecode = True  # importing clean-copy.py leaves no __pycache__
spec = importlib.util.spec_from_file_location('clean_copy', ROOT / 'tests/measurements/clean-copy.py')
cc = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cc)

CLEAN = cc.WAYS['fullest']
FORMATS = {'.jpg': 'jpeg', '.png': 'png', '.webp': 'webp', '.tif': 'tiff'}

# check 2: group:tag that may stay. Groups whose every tag may stay end in ':*'.
TAGS = {
    'ExifTool:*', 'System:*', 'File:*', 'Composite:*', 'ICC-header:*', 'ICC_Profile:*', 'ICC-view:*',
    'ICC-meas:*', 'ICC-chrm:*',
    'JFIF:JFIFVersion', 'JFIF:ResolutionUnit', 'JFIF:XResolution', 'JFIF:YResolution',
    'Adobe:DCTEncodeVersion', 'Adobe:APP14Flags0', 'Adobe:APP14Flags1', 'Adobe:ColorTransform',
    'IFD0:Orientation', 'IFD0:ImageWidth', 'IFD0:ImageHeight', 'IFD0:BitsPerSample', 'IFD0:Compression',
    'IFD0:PhotometricInterpretation', 'IFD0:StripOffsets', 'IFD0:SamplesPerPixel', 'IFD0:RowsPerStrip',
    'IFD0:StripByteCounts', 'IFD0:PlanarConfiguration', 'IFD0:XResolution', 'IFD0:YResolution',
    'IFD0:ResolutionUnit', 'IFD0:ExtraSamples', 'IFD0:SampleFormat', 'IFD0:FillOrder', 'IFD0:Predictor',
    'IFD0:TileWidth', 'IFD0:TileLength', 'IFD0:TileOffsets', 'IFD0:TileByteCounts', 'IFD0:YCbCrSubSampling',
    'IFD0:YCbCrPositioning', 'IFD0:SubfileType', 'IFD0:ColorMap', 'IFD0:InkSet',
    'ExifIFD:ColorSpace', 'ExifIFD:Gamma', 'InteropIFD:InteropIndex',
    # written back with the orientation or the colour space; versions and colour, no values of a person
    'ExifIFD:ExifVersion', 'ExifIFD:ComponentsConfiguration', 'ExifIFD:FlashpixVersion',
    'InteropIFD:InteropVersion', 'IFD0:PrimaryChromaticities', 'IFD0:WhitePoint', 'IFD0:PageNumber',
    'PNG:BackgroundColor',
    'PNG:ImageWidth', 'PNG:ImageHeight', 'PNG:BitDepth', 'PNG:ColorType', 'PNG:Compression', 'PNG:Filter',
    'PNG:Interlace', 'PNG:ProfileName', 'PNG:SRGBRendering', 'PNG:Gamma', 'PNG:PixelsPerUnitX',
    'PNG:PixelsPerUnitY', 'PNG:PixelUnits', 'PNG-pHYs:*', 'PNG:WhitePointX', 'PNG:WhitePointY',
    'PNG:RedX', 'PNG:RedY', 'PNG:GreenX', 'PNG:GreenY', 'PNG:BlueX', 'PNG:BlueY',
    'RIFF:*', 'VP8:*', 'VP8L:*', 'VP8X:*',
}
# check 3: kinds of parts per format
JPEG_MARKERS = {0xd8, 0xe0, 0xe1, 0xe2, 0xee, 0xdb, 0xc4, 0xdd, 0xda, 0xd9} | {
    m for m in range(0xc0, 0xd0) if m not in (0xc4, 0xc8, 0xcc)}
PNG_CHUNKS = {b'IHDR', b'PLTE', b'IDAT', b'IEND', b'iCCP', b'sRGB', b'gAMA', b'cHRM', b'tRNS', b'pHYs', b'sBIT',
              b'eXIf', b'bKGD'}
WEBP_CHUNKS = {b'VP8 ', b'VP8L', b'VP8X', b'ICCP', b'ALPH', b'EXIF'}

JOB = r'''
cd /work/out
for f in *; do
  case "$f" in *.exit|*.json|*.id) continue;; esac
  timeout 30 sh -c "$CLEAN" sh "$f" >/dev/null 2>&1; echo $? > "$f.exit"
  exiftool -j -G1 -a -u -s "$f" > "$f.json" 2>/dev/null
  identify -format '%w %h\n' "$f" 2>/dev/null > "$f.id"
done
cd /work/orig
# ImageMagick 6 cannot read every original (it crashed on the TIFF): the original's size as ExifTool reads it
for f in *; do case "$f" in *.id) continue;; esac; exiftool -p '$ImageWidth $ImageHeight' "$f" 2>/dev/null > "$f.id"; done
php -d memory_limit=1G /work/inspect.php $(ls /work/out/* | grep -Ev '[.](exit|json|id)$') > /work/inspect.jsonl
'''


def parts(path):
    """Check 3: None when the parts are only of allowed kinds and nothing follows; else what is wrong."""
    data = path.read_bytes()
    kind = FORMATS[path.suffix]
    if kind == 'jpeg':
        if data[:2] != b'\xff\xd8':
            return 'no start'
        at = 2
        while at < len(data):
            if data[at] != 0xff:
                return 'no marker'
            marker = data[at + 1]
            if marker not in JPEG_MARKERS:
                return f'segment {marker:02X}'
            if marker == 0xd9:
                return None if at + 2 == len(data) else 'data after the end'
            length = struct.unpack('>H', data[at + 2:at + 4])[0]
            if marker == 0xe1 and not data[at + 4:at + 10] == b'Exif\0\0':
                return 'APP1 not EXIF'
            if marker == 0xe2 and not data[at + 4:at + 16] == b'ICC_PROFILE\0':
                return 'APP2 not ICC'
            if marker == 0xe0 and not data[at + 4:at + 9] == b'JFIF\0':
                return 'APP0 not JFIF'
            if marker == 0xee and not data[at + 4:at + 9] == b'Adobe':
                return 'APP14 not Adobe'
            at += 2 + length
            if marker == 0xda:  # the scan: to the next marker that is not a restart or a stuffed byte
                while at < len(data) - 1 and not (data[at] == 0xff and data[at + 1] not in range(0xd0, 0xd8)
                                                  and data[at + 1] != 0):
                    at += 1
        return 'no end'
    if kind == 'png':
        if data[:8] != b'\x89PNG\r\n\x1a\n':
            return 'no signature'
        at = 8
        while at + 8 <= len(data):
            length, name = struct.unpack('>I', data[at:at + 4])[0], data[at + 4:at + 8]
            if name not in PNG_CHUNKS:
                return f'chunk {name!r}'
            at += 12 + length
            if name == b'IEND':
                return None if at == len(data) else 'data after the end'
        return 'no end'
    if kind == 'webp':
        if data[:4] != b'RIFF' or data[8:12] != b'WEBP':
            return 'no signature'
        if struct.unpack('<I', data[4:8])[0] + 8 != len(data):
            return 'size does not match'
        at = 12
        while at + 8 <= len(data):
            name, length = data[at:at + 4], struct.unpack('<I', data[at + 4:at + 8])[0]
            if name not in WEBP_CHUNKS:
                return f'chunk {name!r}'
            at += 8 + length + (length & 1)
        return None if at == len(data) else 'data after the end'
    # TIFF: one page
    order = '<' if data[:2] == b'II' else '>' if data[:2] == b'MM' else None
    if order is None or struct.unpack(order + 'H', data[2:4])[0] != 42:
        return 'no signature'
    ifd = struct.unpack(order + 'I', data[4:8])[0]
    count = struct.unpack(order + 'H', data[ifd:ifd + 2])[0]
    following = struct.unpack(order + 'I', data[ifd + 2 + 12 * count:ifd + 6 + 12 * count])[0]
    return None if following == 0 else 'more than one page'


def tags(listing):
    """Check 2: the tags outside the list."""
    out = []
    for key in listing:
        if key == 'SourceFile':
            continue
        group = key.split(':')[0]
        if key not in TAGS and f'{group}:*' not in TAGS:
            out.append(key)
    return out


TIME = r'''
cd /work/big
ms() { echo $(( $(date +%s%N) / 1000000 )); }
for f in *; do
  s=$(ms); timeout 30 sh -c "$CLEAN" sh "$f" >/dev/null 2>&1; e=$?; c=$(ms)
  exiftool -j -G1 -a -u -s "$f" > /dev/null 2>&1; l=$(ms)
  identify -format '%w %h' "$f" > /dev/null 2>&1; i=$(ms)
  php -d memory_limit=1G /work/inspect.php "$f" > /dev/null 2>&1; p=$(ms)
  echo "$f $(stat -c %s "$f") bytes, exit $e, in ms: clean $((c - s)) list $((l - c))" \
       "identify $((i - l)) plugin $((p - i))"
done
'''


def timing(work):
    big = work / 'big'
    big.mkdir()
    base = work / 'big.png'
    cc.run('magick', '-size', '8000x6000', 'plasma:', '-seed', '1', base)
    meta = ['-EXIF:Artist=ZQ-EXIF', '-EXIF:GPSLatitude=52.4', '-XMP-dc:Creator=ZQ-XMP', '-EXIF:Orientation#=6']
    for name, options in {'big.jpg': ['-quality', '90'], 'big.png': [], 'big.webp': ['-quality', '90'],
                          'big.tif': ['-compress', 'none']}.items():
        cc.run('magick', base, *options, big / name)
        cc.exiftool(big / name, *meta)
    (work / 'inspect.php').write_text(cc.INSPECT)
    (work / 'time.sh').write_text(TIME)
    clean = CLEAN.replace('{f}', '"$1"')
    print(cc.run('docker', 'run', '--rm', '-e', f'CLEAN={clean}', '-v', f'{work}:/work', '-v',
                 f"{ROOT / 'plugin/c2pa_check'}:/plugin:ro", '--entrypoint', 'sh', 'docker-resourcespace',
                 '/work/time.sh').decode(), end='')
    for path in sorted(big.iterdir()):
        start = time.monotonic()
        parts(path)
        print(f'{path.name}: parts read by Python in {time.monotonic() - start:.3f} s')


def main():
    if '--time' in sys.argv:
        work = pathlib.Path(tempfile.mkdtemp(prefix='.c2pa-time.', dir=pathlib.Path.home()))
        try:
            timing(work)
        finally:
            shutil.rmtree(work)
        return
    work = pathlib.Path(tempfile.mkdtemp(prefix='.c2pa-copy.', dir=pathlib.Path.home()))
    try:
        files = cc.make(work)
        files |= cc.sign(work, files) | cc.extras(work, files)
        (work / 'out').mkdir()
        (work / 'orig').mkdir()
        for name, path in files.items():
            shutil.copy(path, work / 'out' / f'{name}{path.suffix}')
            shutil.copy(path, work / 'orig' / f'{name}{path.suffix}')
        (work / 'inspect.php').write_text(cc.INSPECT)
        (work / 'job.sh').write_text(JOB)
        clean = CLEAN.replace('{f}', '"$1"')
        cc.run('docker', 'run', '--rm', '-e', f'CLEAN={clean}', '-v', f'{work}:/work', '-v',
               f"{ROOT / 'plugin/c2pa_check'}:/plugin:ro", '--entrypoint', 'sh', 'docker-resourcespace',
               '/work/job.sh')
        version = cc.run('docker', 'run', '--rm', '--entrypoint', 'exiftool', 'docker-resourcespace', '-ver')
        print('ExifTool in the container:', version.decode().strip())
        inspected = {}
        for line in (work / 'inspect.jsonl').read_text().splitlines():
            if line.startswith('{'):
                row = json.loads(line)
                inspected[row['file']] = row
        seen, counts, caught = {}, {}, {}
        for name, path in files.items():
            copy = work / 'out' / f'{name}{path.suffix}'
            listing = json.loads((work / 'out' / (copy.name + '.json')).read_text() or '[{}]')[0]
            for key in listing:
                seen.setdefault(key, set()).add(name)
            size_copy = (work / 'out' / (copy.name + '.id')).read_text().split('\n')
            size_orig = (work / 'orig' / (copy.name + '.id')).read_text().split('\n')
            plugin = inspected.get(copy.name, {})
            reasons = []
            if (work / 'out' / (copy.name + '.exit')).read_text().strip() != '0':
                reasons.append('1 exiftool failed')
            if extra := tags(listing):
                reasons.append('2 tags ' + ','.join(sorted(extra)[:4]))
            if wrong := parts(copy):
                reasons.append('3 ' + wrong)
            if plugin.get('c2pa') != 'none' or plugin.get('found'):
                reasons.append(f"4 c2pa {plugin.get('c2pa')} found {plugin.get('found')}")
            pages = parts(path) == 'more than one page'  # the original's
            if pages or size_copy != size_orig or size_copy == ['']:
                reasons.append(f'5 size or pages {size_orig} -> {size_copy}')
            left = cc.look(copy)
            dirty = bool(left['marks']) or left['credentials']
            verdict = 'pass' if not reasons else 'fail'
            outcome = {('pass', False): 'right: clean, sent', ('fail', True): 'right: left over, not sent',
                       ('fail', False): 'clean, but not sent', ('pass', True): 'MISS: left over, sent'}[
                (verdict, dirty)]
            counts[outcome] = counts.get(outcome, 0) + 1
            if dirty:  # which checks would each have stopped it
                key = 'caught by ' + '+'.join(r[0] for r in reasons)
                caught[key] = caught.get(key, 0) + 1
            print(json.dumps({'file': name, 'verdict': verdict, 'outcome': outcome, 'reasons': reasons,
                              'left': left['marks'] + (['credentials'] if left['credentials'] else [])}))
        print('summary:', json.dumps(counts, sort_keys=True))
        print('left over:', json.dumps(caught, sort_keys=True))
        if '--tags' in sys.argv:
            for key in sorted(seen):
                allowed = key in TAGS or key.split(':')[0] + ':*' in TAGS or key == 'SourceFile'
                print(f"tag {'ok ' if allowed else 'NOT'} {key}: {len(seen[key])} copies")
    finally:
        shutil.rmtree(work)


if __name__ == '__main__':
    main()
