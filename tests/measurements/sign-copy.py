#!/usr/bin/env python3
"""SPEC-029 step 1: signing a cleaned copy as a new manifest of the organisation.

Measures, with throw-away test signers whose names are marked:

1. what c2patool puts in a manifest without an ingredient from the original,
   and whether anything of the host (a temporary file name, a path, the user)
   ends up in the file; with and without a title;
2. which extended key usages (EKU) c2patool signs with, and what c2patool and
   the plugin's verifier say about the result;
3. the key types and algorithms;
4. the failures: a missing, unreadable or wrong key, a certificate that has
   expired or is not yet valid, a key type that does not match the
   algorithm; what c2patool returns and leaves behind;
5. how long signing and the plugin's check take for a large file of each
   format;
6. optionally (--tool-in-image <path>), a Linux build of c2patool run in the
   ResourceSpace image.

Prints counts, states and times; no local path is printed.

Usage: tests/measurements/sign-copy.py [--keep] [--tool-in-image <c2patool for Linux>]
Needs on the host: ImageMagick 7, ExifTool, c2patool, openssl, Docker (image
docker-resourcespace). Leaves nothing behind, unless --keep.
"""

import getpass
import json
import os
import pathlib
import shutil
import socket
import subprocess
import sys
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parents[2]
KEEP = '--keep' in sys.argv
TOOL_IN_IMAGE = sys.argv[sys.argv.index('--tool-in-image') + 1] if '--tool-in-image' in sys.argv else None
# the cleaning of SPEC-027 (include/clean.php), as in re-sign.py
CLEAN = ['exiftool', '-m', '-overwrite_original', '-all=', '-CommonIFD0=', '-IFD0:DocumentName=',
         '-IFD0:HostComputer=', '-IFD1:all=', '--icc_profile:all', '-tagsfromfile', '@', '-Orientation',
         '-ColorSpaceTags']
FORMATS = {'jpg': [], 'png': [], 'webp': ['-quality', '90'], 'tif': ['-compress', 'none', '-endian', 'LSB']}
EKUS = {
    'c2pa-kp-claimSigning': '1.3.6.1.4.1.62558.2.1',
    'emailProtection': 'emailProtection',
    'documentSigning': '1.3.6.1.5.5.7.3.36',
    'claimSigning+emailProtection': '1.3.6.1.4.1.62558.2.1,emailProtection',
    'serverAuth only': 'serverAuth',
    'timeStamping': 'timeStamping',
    'anyExtendedKeyUsage': 'anyExtendedKeyUsage',
    'no EKU extension': None,
}
TEMP_MARK = 'ZQ-TMP-rs_c2pa_'


def run(*args, **kw):
    return subprocess.run([str(a) for a in args], check=True, capture_output=True, **kw).stdout


def signer(work, name, eku='1.3.6.1.4.1.62558.2.1,emailProtection', key='EC:P-256', start=None, days=2):
    """A throw-away test CA and signer; returns (key path, chain path)."""
    leaf = ['basicConstraints=critical,CA:FALSE', 'keyUsage=critical,digitalSignature',
            'subjectKeyIdentifier=hash', 'authorityKeyIdentifier=keyid:always']
    if eku is not None:
        leaf.append(f'extendedKeyUsage={eku}')
    config = ('[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=C2PA_ResourceSpace TEST\nCN={cn}\n'
              '[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n'
              'subjectKeyIdentifier=hash\n[leaf]\n' + '\n'.join(leaf) + '\n')
    (work / f'{name}-ca.cnf').write_text(config.format(cn='C2PA_ResourceSpace TEST CA - not trusted'))
    (work / f'{name}.cnf').write_text(config.format(cn=f'C2PA_ResourceSpace TEST {name} - not trusted'))
    ssl = lambda *a: run('openssl', *a, cwd=work)  # noqa: E731
    ssl('genpkey', '-algorithm', 'EC', '-pkeyopt', 'ec_paramgen_curve:P-256', '-out', f'{name}-ca.key')
    kind, _, param = key.partition(':')
    if kind == 'EC':
        ssl('genpkey', '-algorithm', 'EC', '-pkeyopt', f'ec_paramgen_curve:{param}', '-out', f'{name}.key')
    elif kind == 'RSA':
        ssl('genpkey', '-algorithm', 'RSA', '-pkeyopt', f'rsa_keygen_bits:{param}', '-out', f'{name}.key')
    else:
        ssl('genpkey', '-algorithm', kind, '-out', f'{name}.key')
    ssl('req', '-new', '-x509', '-key', f'{name}-ca.key', '-config', f'{name}-ca.cnf', '-extensions', 'ca',
        '-days', '30', '-sha256', '-out', f'{name}-ca.pem')
    ssl('req', '-new', '-key', f'{name}.key', '-config', f'{name}.cnf', '-out', f'{name}.csr')
    dates = ['-days', str(days)] if start is None else ['-not_before', start[0], '-not_after', start[1]]
    ssl('x509', '-req', '-in', f'{name}.csr', '-CA', f'{name}-ca.pem', '-CAkey', f'{name}-ca.key',
        '-CAcreateserial', '-extfile', f'{name}.cnf', '-extensions', 'leaf', *dates, '-sha256',
        '-out', f'{name}.pem')
    (work / f'{name}-chain.pem').write_text((work / f'{name}.pem').read_text() + (work / f'{name}-ca.pem').read_text())
    return work / f'{name}.key', work / f'{name}-chain.pem'


def definition(work, name, key, chain, alg='es256', title='image.jpg', **extra):
    path = work / f'{name}.json'
    body = {'alg': alg, 'private_key': str(key), 'sign_cert': str(chain),
            'claim_generator_info': [{'name': 'c2pa_check', 'version': '0.1'}]} | extra
    if title is not None:
        body['title'] = title
    path.write_text(json.dumps(body))
    return path


def sign(tool, copy, manifest, target, settings):
    started = time.monotonic()
    done = subprocess.run([str(tool), str(copy), '-m', str(manifest), '-o', str(target), '-f',
                           '--settings', str(settings)], capture_output=True)
    lines = done.stderr.decode(errors='replace').strip().splitlines()
    return done.returncode, time.monotonic() - started, (lines[-1] if lines else '')


def state(path):
    try:
        report = json.loads(run('c2patool', path))
    except subprocess.CalledProcessError:
        return 'unreadable', []
    failures = report.get('validation_results', {}).get('activeManifest', {}).get('failure', [])
    return report.get('validation_state', 'none'), sorted({f['code'] for f in failures})


def host_traces(path, work):
    data = path.read_bytes()
    traces = {'temporary name': TEMP_MARK, 'work folder': work.name, 'user': getpass.getuser(),
              'host': socket.gethostname().split('.')[0]}
    return sorted(k for k, v in traces.items() if v and v.encode() in data)


def pixels(path):
    return subprocess.run(['magick', 'identify', '-format', '%#', f'{path}[0]'], capture_output=True).stdout


def manifest_shape(path):
    store = json.loads(run('c2patool', path, '-d'))
    manifest = store['manifests'][store['active_manifest']]
    claim = manifest['claim']
    return {'manifests': len(store['manifests']),
            'claim': sorted(k for k in claim if k not in ('signature',)),
            'title': claim.get('dc:title'),
            'generator': claim.get('claim_generator_info'),
            'assertions': {k: v for k, v in manifest['assertion_store'].items() if not k.startswith('c2pa.hash')}}


INSPECT = r'''<?php
require '/plugin/include/autoload.php';
c2pa_check_register_autoloader('/plugin/vendor/provemark/c2pa-verifier/src');
foreach (['privacy', 'verification'] as $f) { require_once "/plugin/include/$f.php"; }
foreach (array_slice($argv, 1) as $path) {
    $started = hrtime(true);
    $json = c2pa_check_run_exiftool('exiftool', $path);
    $file = is_array($json) ? array_column(c2pa_check_file_findings($json), 'category') : ['exiftool failed'];
    $v = c2pa_check_verify_stream(fopen($path, 'rb'));
    echo json_encode(['file' => basename($path), 'file_findings' => array_values(array_unique($file)),
        'state' => $v['has_manifest'] ? $v['state'] : 'none', 'failures' => array_column($v['failures'], 'code'),
        'signer' => [$v['signer_organization'], $v['signer_name']],
        'manifest' => array_map(fn ($f) => $f['category'] . '@' . $f['where'] . ':' . $f['item'], $v['manifest_findings']),
        'seconds' => round((hrtime(true) - $started) / 1e9, 2)], JSON_UNESCAPED_SLASHES), "\n";
}
'''


def inspect(work, names):
    (work / 'inspect.php').write_text(INSPECT)
    out = run('docker', 'run', '--rm', '-v', f'{work}:/work', '-v', f"{ROOT / 'plugin/c2pa_check'}:/plugin:ro",
              '--entrypoint', 'php', 'docker-resourcespace', '-d', 'memory_limit=1G', '/work/inspect.php',
              *[f'/work/{n}' for n in names]).decode()
    return {row['file']: row for row in (json.loads(line) for line in out.splitlines() if line.startswith('{'))}


def copies(work, size):
    """Cleaned copies of each format, under a temporary-looking name."""
    base = work / f'base-{size}.png'
    # noise, so that a large file has the size of a photograph
    run('magick', '-size', size, 'gradient:#2b5876-#4e4376', '-fill', '#e0a040',
        '-draw', 'rectangle 380,160 540,320', '-attenuate', '0.6', '+noise', 'Gaussian', base)
    made = {}
    for ext, options in FORMATS.items():
        copy = work / f'{TEMP_MARK}{size}.{ext}'
        run('magick', base, *options, copy)
        run('exiftool', '-q', '-m', '-overwrite_original', '-EXIF:Artist=ZQ-EXIF', copy)
        run(*CLEAN, copy)
        made[ext] = copy
    return made


def main():
    work = pathlib.Path(tempfile.mkdtemp(prefix='.c2pa-sign.', dir=pathlib.Path.home()))  # Docker can read it
    try:
        settings = work / 'settings.toml'
        settings.write_text('[builder.thumbnail]\nenabled = false\n')
        print('tools: c2patool', run('c2patool', '--version').decode().split()[-1],
              '- ExifTool', run('exiftool', '-ver').decode().strip())
        key, chain = signer(work, 'org')

        print('\n== 1. the new manifest (640x480, cleaned, temporary-looking name)')
        small = copies(work, '640x480')
        signed = []
        for ext, copy in small.items():
            for titled in (True, False):
                target = work / f'{TEMP_MARK}out-{"t" if titled else "n"}.{ext}'
                manifest = definition(work, f'def-{ext}-{titled}', key, chain, title=f'image.{ext}' if titled else None)
                code, seconds, error = sign('c2patool', copy, manifest, target, settings)
                if code != 0:
                    print(f'  {ext} title={titled}: not signed: {error}')
                    continue
                shape = manifest_shape(target)
                title = shape['title']
                title = 'the output file name' if title == target.name else title
                same = 'same' if pixels(target) == pixels(copy) else 'DIFFER'
                print(f"  {ext} title given={titled}: {state(target)}, {seconds:.2f}s, title {title!r},"
                      f" host traces {host_traces(target, work)}, pixels {same}")
                if titled:
                    signed.append(target.name)
                    if ext == 'jpg':
                        print('    claim fields:', shape['claim'])
                        print('    generator:', shape['generator'])
                        for label, value in shape['assertions'].items():
                            print('    assertion', label, json.dumps(value)[:300])
        for name, row in inspect(work, signed).items():
            print(f"  plugin {name.rsplit('.', 1)[1]}: verifier {row['state']} {row['failures']}, signer {row['signer']},"
                  f" file {row['file_findings']}, manifest {row['manifest']}")

        print('\n== 2. extended key usage')
        copy = small['jpg']
        eku_out = []
        for label, eku in EKUS.items():
            name = 'eku' + str(len(eku_out))
            k, c = signer(work, name, eku=eku)
            target = work / f'{name}.jpg'
            code, _, error = sign('c2patool', copy, definition(work, name, k, c), target, settings)
            if code != 0:
                print(f'  {label}: refused by c2patool: {error}')
                eku_out.append(None)
                continue
            print(f'  {label}: signed; c2patool {state(target)}')
            eku_out.append(target.name)
        for name, row in inspect(work, [n for n in eku_out if n]).items():
            label = list(EKUS)[int(name[3:-4])]
            print(f"  {label}: verifier {row['state']} {row['failures']}")

        print('\n== 3. key types')
        keys = {'EC P-256 / es256': ('EC:P-256', 'es256'), 'EC P-384 / es384': ('EC:P-384', 'es384'),
                'EC P-521 / es512': ('EC:P-521', 'es512'), 'Ed25519 / ed25519': ('ED25519', 'ed25519'),
                'RSA 2048 / ps256': ('RSA:2048', 'ps256'), 'RSA 2048 / es256 (wrong)': ('RSA:2048', 'es256'),
                'EC P-256 / es384 (wrong)': ('EC:P-256', 'es384'), 'EC P-256 / ps256 (wrong)': ('EC:P-256', 'ps256')}
        key_out = {}
        for label, (kind, alg) in keys.items():
            name = 'key' + str(len(key_out))
            k, c = signer(work, name, key=kind)
            target = work / f'{name}.jpg'
            code, _, error = sign('c2patool', copy, definition(work, name, k, c, alg=alg), target, settings)
            left = target.stat().st_size if target.exists() else None
            key_out[name] = label
            print(f'  {label}: ' + (f'signed; c2patool {state(target)}' if code == 0 else
                                    f'refused ({code}): {error}; output left: {left} bytes'))
        rows = inspect(work, [f'{n}.jpg' for n in key_out if (work / f'{n}.jpg').exists()
                              and (work / f'{n}.jpg').stat().st_size > 0])
        for name, row in rows.items():
            print(f"  {key_out[name[:-4]]}: verifier {row['state']} {row['failures']}")

        print('\n== 4. failures')
        other_key, _ = signer(work, 'other')
        expired = signer(work, 'expired', start=('20250101000000Z', '20250201000000Z'))
        future = signer(work, 'future', start=('20300101000000Z', '20300201000000Z'))
        unreadable = work / 'unreadable.key'
        shutil.copy(key, unreadable)
        os.chmod(unreadable, 0)
        empty = work / 'empty.key'
        empty.write_text('')
        cases = {'key missing': (work / 'missing.key', chain), 'key unreadable': (unreadable, chain),
                 'key empty': (empty, chain), 'key of another certificate': (other_key, chain),
                 'certificate expired': expired, 'certificate not yet valid': future,
                 'chain missing': (key, work / 'missing.pem')}
        fail_out = {}
        for label, (k, c) in cases.items():
            name = 'fail' + str(len(fail_out))
            target = work / f'{name}.jpg'
            code, _, error = sign('c2patool', copy, definition(work, name, k, c), target, settings)
            left = target.stat().st_size if target.exists() else None
            fail_out[name] = label
            print(f'  {label}: ' + (f'signed; c2patool {state(target)}' if code == 0 else
                                    f'refused ({code}): {error[:150]}; output left: {left} bytes'))
        os.chmod(unreadable, 0o600)
        rows = inspect(work, [f'{n}.jpg' for n in fail_out if (work / f'{n}.jpg').exists()
                              and (work / f'{n}.jpg').stat().st_size > 0])
        for name, row in rows.items():
            print(f"  {fail_out[name[:-4]]}: verifier {row['state']} {row['failures']}")

        print('\n== 5. a large file of each format (6000x4000)')
        large = copies(work, '6000x4000')
        names = []
        for ext, copy in large.items():
            target = work / f'large.{ext}'
            code, seconds, error = sign('c2patool', copy, definition(work, f'large-{ext}', key, chain,
                                                                    title=f'image.{ext}'), target, settings)
            same = 'same' if code == 0 and pixels(target) == pixels(copy) else 'DIFFER'
            print(f'  {ext}: copy {copy.stat().st_size / 1e6:.1f} MB, ' +
                  (f'signed in {seconds:.2f}s, {target.stat().st_size / 1e6:.1f} MB, pixels {same}' if code == 0 else
                   f'refused: {error}'))
            if code == 0:
                names.append(target.name)
        for name, row in inspect(work, names).items():
            print(f"  {name}: plugin's check (ExifTool, verifier, findings) {row['seconds']}s,"
                  f" verifier {row['state']} {row['failures']}")

        if TOOL_IN_IMAGE:
            print('\n== 6. c2patool for Linux in the ResourceSpace image')
            shutil.copy(TOOL_IN_IMAGE, work / 'c2patool')
            (work / 'in-image.sh').write_text(
                'set -e\ncd /work\n./c2patool --version\n'
                'ldd ./c2patool | sed "s/ (0x[0-9a-f]*)//"\n'
                f'./c2patool {small["jpg"].name} -m def-jpg-True.json -o in-image.jpg -f --settings settings.toml'
                ' >/dev/null\n'
                'echo signed in the image\n')
            # the definition holds host paths; give it the image's
            body = json.loads((work / 'def-jpg-True.json').read_text())
            body['private_key'], body['sign_cert'] = '/work/org.key', '/work/org-chain.pem'
            (work / 'def-jpg-True.json').write_text(json.dumps(body))
            done = subprocess.run(['docker', 'run', '--rm', '-v', f'{work}:/work', '--entrypoint', 'sh',
                                   'docker-resourcespace', '/work/in-image.sh'], capture_output=True)
            print('  ' + done.stdout.decode().strip().replace('\n', '\n  '))
            if done.returncode != 0:
                print('  failed:', done.stderr.decode().strip().splitlines()[-1:])
            else:
                print(f"  host c2patool's verdict on it: {state(work / 'in-image.jpg')}")
                row = inspect(work, ['in-image.jpg'])['in-image.jpg']
                print(f"  plugin: verifier {row['state']} {row['failures']}, manifest {row['manifest']}")
    finally:
        if KEEP:
            print('kept:', work)
        else:
            subprocess.run(['chmod', '-R', 'u+rw', str(work)])
            shutil.rmtree(work)


if __name__ == '__main__':
    main()
