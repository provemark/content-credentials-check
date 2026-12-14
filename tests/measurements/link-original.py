#!/usr/bin/env python3
"""SPEC-030 step 1: a cleaned copy signed with the original as its parent
ingredient, the original's assertions redacted. No code of the plugin.

Makes JPEG, PNG, WebP and TIFF originals with marked fictitious values in
the file and in their Content Credentials, signed by a throw-away test
signer whose name is marked; takes the test fixtures C, D, E (and E changed:
invalid), F (expired), I, J, K and L as they are; and a large JPEG. Each is
cleaned as SPEC-027 cleans it, then signed in the ResourceSpace image with
its c2patool by a second throw-away test signer ("the organisation"), with
the original, read from its path, as the parent ingredient, in two ways:

  linked        every assertion of the original's manifests redacted except
                actions, ingredients and hard bindings; a c2pa.redacted
                action per redaction (reason c2pa.PII.present); thumbnails
                off; the title image.<ext>; the plugin as claim generator
  linked-all    as linked, with the ingredient assertions redacted as well
  linked-one    as linked, with c2pa.opened given in the same actions
                assertion as the c2pa.redacted actions

and reports per result: whether c2patool signed it, how long it took and the
size; whether the original is unchanged (SHA-256); c2patool's validation
state; the plugin's verifier (state, failures, number of manifests); what
the new manifest holds (claim fields, assertions, actions, the ingredient's
fields); which assertions are left in the original's manifests and which
were redacted; marked values left in the bytes; the plugin's own findings
in the file and the manifests; whether the pixels are the copy's.

Usage: tests/measurements/link-original.py [--verbose] [--keep]
Needs on the host: ImageMagick 7, ExifTool, c2patool (to make the signed
originals), openssl, Docker (image docker-resourcespace, with c2patool).
Leaves nothing behind, unless --keep: the work folder under the home folder
(Docker can read it) and the container it starts are removed.
"""
import hashlib
import json
import pathlib
import re
import shutil
import subprocess
import sys
import tempfile

ROOT = pathlib.Path(__file__).resolve().parents[2]
VERBOSE = '--verbose' in sys.argv
KEEP = '--keep' in sys.argv
CONTAINER = 'c2pa-measure-link'
CLEAN = ['exiftool', '-m', '-overwrite_original', '-all=', '-CommonIFD0=', '-IFD0:DocumentName=',
         '-IFD0:HostComputer=', '-IFD1:all=', '--icc_profile:all', '-tagsfromfile', '@', '-Orientation',
         '-ColorSpaceTags']
FIXTURES = ['C-signed.jpg', 'D-signed-personal.jpg', 'E-signed.tif', 'E-signed-changed.tif',
            'F-signed-expired.jpg', 'I-signed-ingredient.jpg', 'J-signed-people-places.jpg',
            'K-signed-earlier-signer.jpg', 'L-signed-redacted-thumbnail.jpg']
MARKS = [b'ZQ-', b'fictitious', b'52,24.0N']
KEPT = re.compile(r'/c2pa\.(actions|ingredient|hash)[^/]*$')
KEPT_ALL = re.compile(r'/c2pa\.(actions|hash)[^/]*$')


def run(*args, **kw):
    return subprocess.run([str(a) for a in args], check=True, capture_output=True, **kw).stdout


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def signer(work, name, common_name):
    """A throw-away test CA and signer: <name>.key and <name>-chain.pem."""
    config = ('[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=C2PA_ResourceSpace TEST\nCN={cn}\n'
              '[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n'
              'subjectKeyIdentifier=hash\n[leaf]\nbasicConstraints=critical,CA:FALSE\n'
              'keyUsage=critical,digitalSignature\nextendedKeyUsage=1.3.6.1.4.1.62558.2.1,emailProtection\n'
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
    return name


def originals(work):
    """The signed originals, by name."""
    signer(work, 'person', 'ZQ-SIGNER Test Person - not trusted')
    base = work / 'base.png'
    run('magick', '-size', '640x480', 'gradient:#2b5876-#4e4376', '-fill', '#e0a040',
        '-draw', 'rectangle 380,160 540,320', base)
    manifest = work / 'person.json'
    manifest.write_text(json.dumps({
        'alg': 'es256', 'private_key': str(work / 'person.key'), 'sign_cert': str(work / 'person-chain.pem'),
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
    for name, size, options in (('jpeg.jpg', '640x480', []), ('png.png', '640x480', []),
                                ('webp.webp', '640x480', ['-quality', '90']),
                                ('tiff.tif', '640x480', ['-compress', 'none', '-endian', 'LSB']),
                                ('large.jpg', '6000x4000', ['-quality', '92'])):
        unsigned = work / f'unsigned-{name}'
        source = base if size == '640x480' else work / 'large-base.png'
        if size != '640x480':
            run('magick', '-size', size, '-seed', '1', 'plasma:', source)
        run('magick', source, *options, unsigned)
        run('exiftool', '-q', '-m', '-overwrite_original', '-EXIF:Artist=ZQ-EXIF', '-EXIF:GPSLatitude=52.4',
            '-EXIF:GPSLatitudeRef=N', '-XMP-iptcExt:PersonInImage=ZQ-PERSON', unsigned)
        signed = work / name
        run('c2patool', unsigned, '-m', manifest, '-o', signed, '-f')
        files[name] = signed
    for name in FIXTURES:
        shutil.copy(ROOT / 'tests/fixtures/images' / name, work / name)
        files[name] = work / name
    return files


def redactable(original, kept):
    """The URIs of the assertions of the original's manifests that are not matched by kept."""
    store = json.loads(run('c2patool', original, '-d'))
    uris = []
    done = set()  # what the original itself already redacted: there is nothing left to redact
    for manifest in store['manifests'].values():
        claim = manifest.get('claim', manifest.get('claim_v2', {}))
        done.update(claim.get('redacted_assertions') or [])
    for label, manifest in store['manifests'].items():
        claim = manifest.get('claim', manifest.get('claim_v2', {}))
        refs = claim.get('created_assertions', []) + claim.get('gathered_assertions', []) + claim.get('assertions', [])
        for ref in refs:
            uri = f"self#jumbf=/c2pa/{label}/c2pa.assertions/{ref['url'].rsplit('/', 1)[-1]}"
            if not kept.search(uri) and uri not in done:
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
$short = fn ($uri) => preg_replace('#^self\#jumbf=(/c2pa/[^/]+/)?c2pa\.assertions/#', '', (string) $uri);
foreach (array_slice($argv, 1) as $path) {
    $json = c2pa_check_run_exiftool('exiftool', $path);
    $file = is_array($json) ? array_column(c2pa_check_file_findings($json), 'category') : ['exiftool failed'];
    try {
        $report = (new Provemark\C2paVerifier\Verifier\Verifier())->verify(fopen($path, 'rb'));
        $v = c2pa_check_verification_summary($report);
        $cr = json_decode($report->toCrJson(), true);
        $manifests = $cr['manifests'] ?? [];
        $active = $manifests[0] ?? [];
        $claim = $active['claim.v2'] ?? $active['claim'] ?? [];
        $actions = [];
        $all = [];
        foreach (($active['assertions'] ?? []) as $label => $data) {
            if (str_starts_with($label, 'c2pa.actions')) { $all = array_merge($all, $data['actions'] ?? []); }
        }
        foreach ($all as $a) {
            $actions[] = ($a['action'] ?? '?') . '(' . implode(',', array_keys($a['parameters'] ?? [])) . ')'
                . (isset($a['reason']) ? '[' . $a['reason'] . ']' : '');
        }
        $ingredient = $active['assertions']['c2pa.ingredient.v3'] ?? $active['assertions']['c2pa.ingredient.v2'] ?? null;
        $earlier = [];
        foreach (array_slice($manifests, 1) as $m) {
            $earlier[] = ['assertions' => array_keys($m['assertions'] ?? []),
                'claim' => array_keys($m['claim.v2'] ?? $m['claim'] ?? [])];
        }
        $out = ['state' => $v['has_manifest'] ? $v['state'] : 'none', 'failures' => array_column($v['failures'], 'code'),
            'manifests' => count($manifests),
            'claim' => array_keys($claim),
            'title' => $claim['dc:title'] ?? null,
            'generator' => $claim['claim_generator_info'] ?? null,
            'assertions' => array_keys($active['assertions'] ?? []),
            'actions' => array_count_values($actions),
            'ingredient' => is_array($ingredient) ? array_keys($ingredient) : null,
            'relationship' => is_array($ingredient) ? ($ingredient['relationship'] ?? null) : null,
            'redacted' => count($claim['redacted_assertions'] ?? []),
            'earlier' => $earlier,
            'manifest' => array_values(array_unique(array_map(fn ($f) => $f['category'] . '@' . $f['where'] . ':' . $f['item'], $v['manifest_findings'])))];
    } catch (Throwable $e) { $out = ['state' => 'error: ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 160)]; }
    echo json_encode(['file' => basename($path),
        'file_findings' => array_values(array_unique($file))] + $out, JSON_UNESCAPED_SLASHES), "\n";
}
'''


def main():
    work = pathlib.Path(tempfile.mkdtemp(prefix='.c2pa-link.', dir=pathlib.Path.home()))  # Docker can read it
    subprocess.run(['docker', 'rm', '-f', CONTAINER], capture_output=True)
    try:
        files = originals(work)
        signer(work, 'org', 'C2PA_ResourceSpace TEST Organisation - not trusted')
        (work / 'settings.toml').write_text('[builder.thumbnail]\nenabled = false\n')
        run('docker', 'run', '-d', '--name', CONTAINER, '-v', f'{work}:/work', '-v',
            f"{ROOT / 'plugin/c2pa_check'}:/plugin:ro", '--entrypoint', 'sleep', 'docker-resourcespace', '3600')
        box = lambda command: subprocess.run(['docker', 'exec', CONTAINER, 'sh', '-c', command],  # noqa: E731
                                             capture_output=True, text=True)
        print('c2patool in the image:', box('c2patool --version').stdout.strip(),
              '- on the host:', run('c2patool', '--version').decode().strip())
        out = work / 'out'
        out.mkdir()
        results = []
        for name, original in files.items():
            stem, suffix = original.stem, original.suffix
            ext = suffix.lstrip('.')
            copy = out / f'{stem}@copy{suffix}'
            shutil.copy(original, copy)
            run(*CLEAN, copy)
            results.append((name, 'original', original, None, None, None))
            for way, kept in (('linked', KEPT), ('linked-all', KEPT_ALL), ('linked-one', KEPT)):
                try:
                    redactions = redactable(original, kept)
                except subprocess.CalledProcessError:
                    redactions = []
                definition = {
                    'alg': 'es256', 'private_key': '/work/org.key', 'sign_cert': '/work/org-chain.pem',
                    'title': f'image.{ext}',
                    'claim_generator_info': [{'name': 'c2pa_check', 'version': '0.1'}],
                    'redactions': redactions,
                    'assertions': [{'label': 'c2pa.actions', 'data': {'actions': [
                        {'action': 'c2pa.redacted', 'parameters': {'redacted': uri}, 'reason': 'c2pa.PII.present'}
                        for uri in redactions]}}],
                }
                if way == 'linked-one':
                    definition['assertions'][0]['data']['actions'].insert(0, {'action': 'c2pa.opened'})
                (work / f'{stem}-{way}.json').write_text(json.dumps(definition))
                target = out / f'{stem}@{way}{suffix}'
                before = sha(original)
                done = box(f"s=$(date +%s%N); c2patool '/work/out/{copy.name}' -m '/work/{stem}-{way}.json'"
                           f" -p '/work/{original.name}' -o '/work/out/{target.name}' -f"
                           f" --settings /work/settings.toml >/dev/null 2>/work/err.txt; e=$?;"
                           f" echo $e $(( ($(date +%s%N) - s) / 1000000 )); tail -1 /work/err.txt")
                lines = done.stdout.strip().splitlines()
                code, millis = lines[0].split()
                error = None if code == '0' else (lines[1] if len(lines) > 1 else f'exit {code}')[:200]
                unchanged = sha(original) == before
                results.append((name, way, target, int(millis), error, unchanged))
        (work / 'inspect.php').write_text(INSPECT)
        names = ['/work/out/' + p.name for _, _, p, _, e, _ in results if e is None and p.parent == out] \
            + ['/work/' + p.name for _, w, p, _, _, _ in results if w == 'original']
        inspected = {}
        for line in box('php -d memory_limit=1G /work/inspect.php ' + ' '.join(f"'{n}'" for n in names)).stdout.splitlines():
            if line.startswith('{'):
                row = json.loads(line)
                inspected[row['file']] = row
        for name, way, path, millis, error, unchanged in results:
            row = inspected.get(path.name, {})
            if way == 'original':
                print(f"\n== {name}: verifier {row.get('state')} {','.join(row.get('failures', []))};"
                      f" manifests {row.get('manifests')}; marked {len(marks(path))}")
                print(f"   plugin, file: {row.get('file_findings')}; manifests: {row.get('manifest')}")
                continue
            if error is not None:
                left = path.exists() and path.stat().st_size
                print(f"  {way:11} not signed ({millis} ms): {error}; output left: {left}; original unchanged: {unchanged}")
                continue
            state = json.loads(run('c2patool', path) or b'{}').get('validation_state', 'none')
            same = 'same' if pixels(path) == pixels(path.parent / f'{path.stem.split("@")[0]}@copy{path.suffix}') else 'DIFFER'
            print(f"  {way:11} {millis} ms {path.stat().st_size / 1e6:6.2f} MB; original unchanged: {unchanged};"
                  f" c2patool {state}; verifier {row.get('state')} {','.join(row.get('failures', []))};"
                  f" manifests {row.get('manifests')}; pixels {same}")
            print(f"  {'':11} new claim {row.get('claim')}; title {row.get('title')}; generator {row.get('generator')}")
            print(f"  {'':11} new assertions {row.get('assertions')}; ingredient {row.get('ingredient')}"
                  f" {row.get('relationship')}; redacted {row.get('redacted')}")
            print(f"  {'':11} actions {row.get('actions')}")
            print(f"  {'':11} earlier manifests: {row.get('earlier')}")
            print(f"  {'':11} marked left: {marks(path)}")
            print(f"  {'':11} plugin, file: {row.get('file_findings')}; manifests: {row.get('manifest')}")
            if VERBOSE and str(row.get('state', '')).startswith('error'):
                print(f"  {'':11} {row.get('state')}")
    finally:
        subprocess.run(['docker', 'rm', '-f', CONTAINER], capture_output=True)
        if KEEP:
            print('kept:', work)
        else:
            shutil.rmtree(work)


if __name__ == '__main__':
    main()
