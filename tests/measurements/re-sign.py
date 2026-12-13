#!/usr/bin/env python3
"""Whether a cleaned copy can be signed again, before SPEC-029 and SPEC-030.

Makes JPEG, PNG, WebP and TIFF images with marked fictitious values in the
file and in their Content Credentials, signed by a throw-away test signer
whose name is marked as well; takes the signed test images D, I, J and E as
they are. Each is cleaned as SPEC-027 cleans it, then signed again with a
second throw-away test signer (the "organisation") in four ways:

  parent            the original as parent ingredient, as c2patool does it
  parent-redacted   the same, with every assertion of the original's
                    manifests redacted that the C2PA specification lets be
                    redacted (all but actions, ingredients and hard bindings)
  redact-actions    as parent-redacted, with the actions redacted as well
                    (the specification does not allow it)
  new               a new manifest without an ingredient (c2patool still
                    takes the copy itself as its parent)
  candidate         as parent-redacted, with a c2pa.redacted action per
                    redacted assertion (reason c2pa.PII.present, as the
                    specification recommends) and without thumbnails

and reports per result: whether c2patool signed it and how long it took,
which marked values are left in the bytes, c2patool's validation state,
the plugin's verifier (state and failures) and the plugin's own checks of the
file and of the manifests, and whether the pixels are those of the copy.

Usage: tests/measurements/re-sign.py [--verbose] [--keep]
Needs on the host: ImageMagick 7, ExifTool, c2patool, openssl, Docker (image
docker-resourcespace). Leaves nothing behind, unless --keep.
"""
import json
import pathlib
import re
import shutil
import subprocess
import sys
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parents[2]
VERBOSE = '--verbose' in sys.argv
KEEP = '--keep' in sys.argv  # keep the work folder, to look at the files
CLEAN = ['exiftool', '-m', '-overwrite_original', '-all=', '-CommonIFD0=', '-IFD0:DocumentName=',
         '-IFD0:HostComputer=', '-IFD1:all=', '--icc_profile:all', '-tagsfromfile', '@', '-Orientation',
         '-ColorSpaceTags']
FIXTURES = ['D-signed-personal.jpg', 'I-signed-ingredient.jpg', 'J-signed-people-places.jpg', 'E-signed.tif']
MARKS = [b'ZQ-', b'fictitious', b'52,24.0N']
# what the specification does not let be redacted
KEPT = re.compile(r'/c2pa\.(actions|ingredient|hash)[^/]*$')
KEPT_WITH_ACTIONS = re.compile(r'/c2pa\.(ingredient|hash)[^/]*$')


def run(*args, **kw):
    return subprocess.run([str(a) for a in args], check=True, capture_output=True, **kw).stdout


def signer(work, name, common_name):
    """A throw-away test CA and signer: <name>.key and <name>-chain.pem."""
    config = ('[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=C2PA_ResourceSpace TEST\nCN={cn}\n'
              '[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n'
              'subjectKeyIdentifier=hash\n[leaf]\nbasicConstraints=critical,CA:FALSE\n'
              'keyUsage=critical,digitalSignature\nextendedKeyUsage=emailProtection\n'
              'subjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n')
    (work / f'{name}-ca.cnf').write_text(config.format(cn='C2PA_ResourceSpace TEST CA - not trusted'))
    (work / f'{name}.cnf').write_text(config.format(cn=common_name))
    ssl = lambda *a: run('openssl', *a, cwd=work)  # noqa: E731
    for key in (f'{name}-ca', name):
        ssl('genpkey', '-algorithm', 'EC', '-pkeyopt', 'ec_paramgen_curve:P-256', '-out', f'{key}.key')
    ssl('req', '-new', '-x509', '-key', f'{name}-ca.key', '-config', f'{name}-ca.cnf', '-extensions', 'ca',
        '-days', '2', '-sha256', '-out', f'{name}-ca.pem')
    ssl('req', '-new', '-key', f'{name}.key', '-config', f'{name}.cnf', '-out', f'{name}.csr')
    ssl('x509', '-req', '-in', f'{name}.csr', '-CA', f'{name}-ca.pem', '-CAkey', f'{name}-ca.key',
        '-CAcreateserial', '-extfile', f'{name}.cnf', '-extensions', 'leaf', '-days', '2', '-sha256',
        '-out', f'{name}.pem')
    (work / f'{name}-chain.pem').write_text((work / f'{name}.pem').read_text() + (work / f'{name}-ca.pem').read_text())
    return {'alg': 'es256', 'private_key': str(work / f'{name}.key'), 'sign_cert': str(work / f'{name}-chain.pem')}


def originals(work):
    """The signed originals, by name."""
    person = signer(work, 'person', 'ZQ-SIGNER Test Person - not trusted')
    base = work / 'base.png'
    run('magick', '-size', '640x480', 'gradient:#2b5876-#4e4376', '-fill', '#e0a040',
        '-draw', 'rectangle 380,160 540,320', base)
    manifest = work / 'person.json'
    manifest.write_text(json.dumps(person | {
        'title': 'ZQ-TITLE.jpg',
        'assertions': [
            {'label': 'c2pa.actions', 'data': {'actions': [{
                'action': 'c2pa.created', 'description': 'ZQ-ACTION',
                'digitalSourceType': 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture'}]}},
            {'label': 'cawg.metadata', 'data': {
                '@context': {'dc': 'http://purl.org/dc/elements/1.1/'}, 'dc:creator': ['ZQ-CREDENTIALS']}},
            {'label': 'c2pa.metadata', 'data': {
                '@context': {'exif': 'http://ns.adobe.com/exif/1.0/'},
                'exif:GPSLatitude': '52,24.0N', 'exif:GPSLongitude': '4,54.0E'}},
        ]}))
    files = {}
    for name, options in {'jpeg.jpg': [], 'png.png': [], 'webp.webp': ['-quality', '90'],
                          'tiff.tif': ['-compress', 'none', '-endian', 'LSB']}.items():
        unsigned = work / f'unsigned-{name}'
        run('magick', base, *options, unsigned)
        run('exiftool', '-q', '-m', '-overwrite_original', '-EXIF:Artist=ZQ-EXIF', '-EXIF:GPSLatitude=52.4',
            '-EXIF:GPSLatitudeRef=N', '-XMP-iptcExt:PersonInImage=ZQ-PERSON', unsigned)
        signed = work / name
        run('c2patool', unsigned, '-m', manifest, '-o', signed, '-f')
        files[name] = signed
    for name in FIXTURES:
        shutil.copy(ROOT / 'tests/fixtures/images' / name, work / name)
        files[name] = work / name
    return files


def redactable(original, with_actions=False):
    """The URIs of the assertions of the original's manifests that may be redacted."""
    store = json.loads(run('c2patool', original, '-d'))
    uris = []
    for label, manifest in store['manifests'].items():
        claim = manifest.get('claim', {})
        for ref in claim.get('created_assertions', []) + claim.get('gathered_assertions', []) \
                + claim.get('assertions', []):
            uri = f"self#jumbf=/c2pa/{label}/c2pa.assertions/{ref['url'].rsplit('/', 1)[-1]}"
            if not (KEPT_WITH_ACTIONS if with_actions else KEPT).search(uri):
                uris.append(uri)
    return uris


def marks(path):
    data = path.read_bytes()
    found = set()
    for mark in MARKS:
        for m in re.finditer(re.escape(mark) + rb'[A-Za-z0-9 ,.()-]{0,40}', data):
            found.add(m.group().decode('latin-1').strip())
    return sorted(found)


def pixels(path):
    return subprocess.run(['magick', 'identify', '-format', '%#', f'{path}[0]'], capture_output=True).stdout


INSPECT = r'''<?php
require '/plugin/include/autoload.php';
require '/plugin/vendor/autoload.php';
foreach (['privacy', 'verification'] as $f) { require_once "/plugin/include/$f.php"; }
foreach (array_slice($argv, 1) as $path) {
    $json = c2pa_check_run_exiftool('exiftool', $path);
    $file = is_array($json) ? array_column(c2pa_check_file_findings($json), 'category') : ['exiftool failed'];
    try {
        $v = c2pa_check_verify_stream(fopen($path, 'rb'));
        $out = ['state' => $v['has_manifest'] ? $v['state'] : 'none', 'failures' => array_column($v['failures'], 'code'),
            'why' => $v['has_manifest'] && $v['state'] === 'Invalid' ? json_encode((new Provemark\C2paVerifier\Verifier\Verifier())->verify(fopen($path, 'rb'))
                ->result->toArray()['validation_results']['activeManifest']['failure'] ?? null) : null,
            'manifest' => array_map(fn ($f) => $f['category'] . '@' . $f['where'] . ':' . $f['item'], $v['manifest_findings'])];
    } catch (Throwable $e) { $out = ['state' => 'error: ' . get_class($e)]; }
    echo json_encode(['file' => basename($path),
        'file_findings' => array_values(array_unique($file))] + $out, JSON_UNESCAPED_SLASHES), "\n";
}
'''


def main():
    work = pathlib.Path(tempfile.mkdtemp(prefix='.c2pa-resign.', dir=pathlib.Path.home()))  # Docker can read it
    try:
        files = originals(work)
        organisation = signer(work, 'org', 'C2PA_ResourceSpace TEST Organisation - not trusted')
        settings = work / 'settings.toml'
        settings.write_text('[builder.thumbnail]\nenabled = false\n')
        print('tools: c2patool', run('c2patool', '--version').decode().split()[-1],
              '- ExifTool', run('exiftool', '-ver').decode().strip())
        in_image = subprocess.run(['docker', 'run', '--rm', '--entrypoint', 'sh', 'docker-resourcespace', '-c',
                                   'command -v c2patool || echo none'], capture_output=True).stdout.decode().strip()
        print('c2patool in the ResourceSpace image:', in_image)
        out = work / 'out'
        out.mkdir()
        results = []
        for name, original in files.items():
            stem, suffix = original.stem, original.suffix
            copy = out / f'{stem}@copy{suffix}'
            shutil.copy(original, copy)
            run(*CLEAN, copy)
            print(f"\n{name}: original {len(marks(original))} marked values {marks(original) if VERBOSE else ''}")
            results.append((name, 'original', original, None, None))
            results.append((name, 'copy', copy, None, None))
            for way in ('parent', 'parent-redacted', 'redact-actions', 'new', 'candidate'):
                definition = organisation | {'title': f'copy{suffix}', 'assertions': [
                    {'label': 'c2pa.actions', 'data': {'actions': [
                        {'action': 'c2pa.edited', 'description': 'Metadata removed'}]}}]}
                if way in ('parent-redacted', 'redact-actions', 'candidate'):
                    definition['redactions'] = redactable(original, way == 'redact-actions')
                if way == 'candidate':
                    definition['assertions'][0]['data']['actions'][:0] = [
                        {'action': 'c2pa.redacted', 'parameters': {'redacted': uri}, 'reason': 'c2pa.PII.present'}
                        for uri in definition['redactions']]
                manifest = work / f'{stem}-{way}.json'
                manifest.write_text(json.dumps(definition))
                target = out / f'{stem}@{way}{suffix}'
                args = ['c2patool', copy, '-m', manifest, '-o', target, '-f']
                if way != 'new':
                    args += ['-p', original]
                if way == 'candidate':
                    args += ['--settings', settings]
                started = time.monotonic()
                done = subprocess.run([str(a) for a in args], capture_output=True)
                seconds = time.monotonic() - started
                error = None if done.returncode == 0 else done.stderr.decode().strip().splitlines()[-1][:160]
                results.append((name, way, target, seconds, error))
        (work / 'inspect.php').write_text(INSPECT)
        names = ['/work/out/' + p.name for _, _, p, _, e in results if e is None and p.parent == out] \
            + ['/work/' + p.name for _, w, p, _, _ in results if w == 'original']
        inspected = {}
        for line in run('docker', 'run', '--rm', '-v', f'{work}:/work', '-v',
                        f"{ROOT / 'plugin/c2pa_check'}:/plugin:ro", '--entrypoint', 'php',
                        'docker-resourcespace', '-d', 'memory_limit=1G', '/work/inspect.php', *names).decode().splitlines():
            if line.startswith('{'):
                row = json.loads(line)
                inspected[row['file']] = row
        for name, way, path, seconds, error in results:
            if way == 'original':
                print(f"\n== {name}")
            if error is not None:
                print(f"  {way:16} not signed: {error}; output left: {target.exists()}")
                continue
            state = json.loads(run('c2patool', path) or b'{}').get('validation_state', 'none') \
                if way not in ('copy',) else '-'
            row = inspected.get(path.name, {})
            same = '-' if way in ('original', 'copy') else \
                ('same' if pixels(path) == pixels(out / f'{path.stem.split("@")[0]}@copy{path.suffix}') else 'DIFFER')
            took = f'{seconds:.2f}s' if seconds is not None else ''
            took += f' {path.stat().st_size / 1e6:5.2f} MB'
            print(f"  {way:16} {took:15} c2patool {state:6} verifier {row.get('state')}"
                  f" {','.join(row.get('failures', []))}; pixels {same}")
            print(f"  {'':16} left: {marks(path)}")
            if row.get('why'):
                print(f"  {'':16} verifier: {row['why'][:400]}")
            print(f"  {'':16} plugin, file: {row.get('file_findings')}; manifests: {row.get('manifest')}")
    finally:
        if KEEP:
            print('kept:', work)
        else:
            shutil.rmtree(work)


if __name__ == '__main__':
    main()
