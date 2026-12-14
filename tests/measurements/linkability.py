#!/usr/bin/env python3
"""SPEC-031 step 1: what the plugin can compare across files. No code of
the plugin is changed; its functions are only called.

Part 1, the values. Makes JPEG and PNG files with fictitious serial numbers
of camera and lens (all starting with ZQ), in the file metadata and in a
c2pa.metadata assertion, some written differently (case, spaces), some
placeholders (zeros, a blank, a dash); signs them with two throw-away test
signers whose names are marked; signs one again with the other signer and
the first as its parent ingredient; and takes the test fixtures as they are.
For each file it reports, with the plugin's own functions in the
ResourceSpace image (PHP 8.3, its ExifTool):
  - each `device_serial` value the scan sees (c2pa_check_file_found and
    c2pa_check_manifest_found), with its item and where;
  - for each manifest the verifier judged, the SHA-256 of the leaf
    certificate's DER from its evidence (x5chain, the leaf first), its
    subject's organisation and name, and whether it is the active one.

Part 2, the time. Creates a table of its own, c2pa_measure_link, in the test
database, fills it with about 100,000 rows of made-up fingerprints for 60,000
fictitious resources (serial numbers in groups, certificates in a few large
groups), and times the queries the panel, the search and the reports would
need. The table is dropped afterwards, also on failure.

Usage: tests/measurements/linkability.py [--keep]
Needs on the host: ImageMagick 7, ExifTool, c2patool, openssl, Docker (image
docker-resourcespace; the running test database of tests/lib).
Leaves nothing behind, unless --keep: the work folder under the home folder
(Docker can read it) and the container it starts are removed.
"""
import json
import pathlib
import shutil
import subprocess
import sys
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parents[2]
KEEP = '--keep' in sys.argv
CONTAINER = 'c2pa-measure-linkability'
TABLE = 'c2pa_measure_link'


def run(*args, **kw):
    return subprocess.run([str(a) for a in args], check=True, capture_output=True, **kw).stdout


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


def definition(work, who, body=None, lens=None, parent=False):
    """A manifest definition for c2patool, with the serial numbers in a c2pa.metadata assertion."""
    data = {'@context': {'exifEX': 'http://cipa.jp/exif/1.0/'}}
    if body is not None:
        data['exifEX:BodySerialNumber'] = body
    if lens is not None:
        data['exifEX:LensSerialNumber'] = lens
    # with a parent, c2patool records c2pa.opened itself
    assertions = [] if parent else [{'label': 'c2pa.actions', 'data': {'actions': [
        {'action': 'c2pa.created', 'digitalSourceType': 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture'}]}}]
    if len(data) > 1:
        assertions.append({'label': 'c2pa.metadata', 'data': data})
    path = work / f'def-{len(list(work.glob("def-*.json")))}.json'
    path.write_text(json.dumps({'alg': 'es256', 'private_key': str(work / f'{who}.key'),
                                'sign_cert': str(work / f'{who}-chain.pem'), 'title': 'image',
                                'assertions': assertions}))
    return path


def files(work):
    """The files to look at, by name."""
    signer(work, 'cam1', 'ZQ-SIGNER Camera One - not trusted')
    signer(work, 'cam2', 'ZQ-SIGNER Camera Two - not trusted')
    base = work / 'base.png'
    run('magick', '-size', '320x240', 'gradient:#2b5876-#4e4376', '-fill', '#e0a040',
        '-draw', 'rectangle 180,80 260,160', base)
    made = {}
    # name, format, tags in the file, (signer, body, lens in the manifest) or None
    plan = [
        ('one-a.jpg', ['-ExifIFD:SerialNumber=ZQ1000001', '-ExifIFD:LensSerialNumber=ZQ2000001'],
         ('cam1', 'ZQ1000001', 'ZQ2000001')),
        ('one-b.jpg', ['-ExifIFD:SerialNumber=zq 1000001', '-XMP-aux:LensSerialNumber=ZQ2000001'],
         ('cam1', 'zq1000001', None)),
        ('one-c.png', ['-XMP-aux:SerialNumber=ZQ1000001', '-ExifIFD:SerialNumber=ZQ1000001'],
         ('cam2', 'ZQ1000001', None)),
        ('lens-as-body.jpg', ['-ExifIFD:SerialNumber=ZQ2000001'], None),
        ('zeros.jpg', ['-ExifIFD:SerialNumber=0000000000', '-ExifIFD:LensSerialNumber=0'], ('cam2', '000000', '')),
        ('blank.jpg', ['-ExifIFD:SerialNumber= ', '-XMP-exifEX:LensSerialNumber=-'], None),
    ]
    for name, tags, sign in plan:
        unsigned = work / f'unsigned-{name}'
        run('magick', base, unsigned)
        run('exiftool', '-q', '-m', '-overwrite_original', *tags, unsigned)
        if sign is None:
            shutil.copy(unsigned, work / name)
        else:
            who, body, lens = sign
            run('c2patool', unsigned, '-m', definition(work, who, body, lens), '-o', work / name, '-f')
        made[name] = work / name
    # one-a signed again by the other camera, with one-a as its parent ingredient
    run('c2patool', made['one-a.jpg'], '-m', definition(work, 'cam2', parent=True), '-p', made['one-a.jpg'],
        '-o', work / 'one-a-again.jpg', '-f')
    made['one-a-again.jpg'] = work / 'one-a-again.jpg'
    for fixture in sorted((ROOT / 'tests/fixtures/images').iterdir()):
        shutil.copy(fixture, work / fixture.name)
        made[fixture.name] = work / fixture.name
    return made


INSPECT = r'''<?php
require '/plugin/include/autoload.php';
require '/plugin/vendor/autoload.php';
foreach (['privacy', 'verification'] as $f) { require_once "/plugin/include/$f.php"; }
foreach (array_slice($argv, 1) as $path) {
    $out = ['file' => basename($path), 'serials' => [], 'certificates' => []];
    $json = c2pa_check_run_exiftool('exiftool', $path);
    $found = is_array($json) ? c2pa_check_file_found($json) : [];
    try {
        $report = (new Provemark\C2paVerifier\Verifier\Verifier())->verify(fopen($path, 'rb'));
        $out['verdict'] = c2pa_check_verification_summary($report)['state'] ?? null;
        if ($report->hasManifest) {
            $array = $report->toArray();
            $evidence = $report->evidence();
            array_push($found, ...c2pa_check_manifest_found($array, c2pa_check_signers($evidence),
                c2pa_check_redacted_of($report->toCrJson(...))));
            foreach ($evidence as $label => $entry) {
                if (!$entry instanceof Provemark\C2paVerifier\Verifier\ManifestEvidence) { continue; }
                $leaf = $entry->certificates[0] ?? null;
                $out['certificates'][] = [
                    'active' => (string) $label === ($array['active_manifest'] ?? null),
                    'leaf_sha256' => is_string($leaf) && $leaf !== '' ? substr(hash('sha256', $leaf), 0, 12) : null,
                    'chain' => count($entry->certificates),
                    'signer' => is_string($leaf) && $leaf !== '' ? c2pa_check_signer_of($leaf) : null,
                ];
            }
        }
    } catch (Throwable $e) { $out['verdict'] = 'error: ' . get_class($e); }
    foreach ($found as $f) {
        if ($f['category'] === 'device_serial') {
            $out['serials'][] = [$f['where'], $f['item'], $f['values']];
        }
    }
    echo json_encode($out, JSON_UNESCAPED_SLASHES), "\n";
}
'''


def sql(statement):
    """A statement in the test database, through tests/lib (credentials are not printed)."""
    done = subprocess.run(['bash', '-c', f'root="{ROOT}"; . "{ROOT}/tests/lib/resourcespace.sh"; rs_load_credentials;'
                           ' rs_sql "$1"', '_', statement], capture_output=True, text=True)
    if done.returncode != 0:
        raise RuntimeError(f'SQL failed: {done.stderr.strip()[-300:]}')
    return done.stdout


def timed(label, statement, repeat=5):
    best = None
    for _ in range(repeat):
        start = time.perf_counter()
        out = sql(statement)
        took = time.perf_counter() - start
        best = took if best is None else min(best, took)
    baseline = min(timeit_baseline())
    print(f'  {label:58} {max(best - baseline, 0) * 1000:7.1f} ms   ({len(out.splitlines())} rows)')
    return out


_baseline = []


def timeit_baseline():
    if not _baseline:
        for _ in range(5):
            start = time.perf_counter()
            sql('SELECT 1')
            _baseline.append(time.perf_counter() - start)
    return _baseline


def timing():
    print('\n== Part 2: the time of the queries, 100,000 rows generated for 60,000 resources,'
          ' those that repeat a row dropped (the time of SELECT 1 taken off)')
    sql(f'DROP TABLE IF EXISTS {TABLE}')
    sql(f'CREATE TABLE {TABLE} (resource INT NOT NULL, kind VARCHAR(20) NOT NULL, hash CHAR(64) NOT NULL,'
        f' key_id CHAR(8) NOT NULL, PRIMARY KEY (resource, kind, hash), KEY kind_hash (kind, hash))')
    try:
        # 60,000 resources; 70,000 body serials in 20,000 groups; 10,000 lens serials; 20,000 certificates of 40
        sql(f"""SET SESSION max_recursive_iterations = 200000; INSERT IGNORE INTO {TABLE}
            WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 100000)
            SELECT CASE WHEN i <= 70000 THEN 1 + (i * 7919) % 60000
                                 WHEN i <= 80000 THEN 1 + (i * 104729) % 60000
                                 ELSE 1 + (i * 15485863) % 60000 END,
                   CASE WHEN i <= 70000 THEN 'serial_body' WHEN i <= 80000 THEN 'serial_lens'
                        ELSE 'signer_certificate' END,
                   SHA2(CONCAT(CASE WHEN i <= 70000 THEN i % 20000 WHEN i <= 80000 THEN i ELSE i % 40 END,
                               '-', CASE WHEN i <= 70000 THEN 'b' WHEN i <= 80000 THEN 'l' ELSE 'c' END), 256),
                   'abcd1234'
            FROM n""")
        print('  rows:', sql(f'SELECT COUNT(*), COUNT(DISTINCT resource) FROM {TABLE}').strip())
        ref = sql(f"SELECT resource FROM {TABLE} WHERE kind = 'serial_body' LIMIT 1").strip()
        timed('panel: with how many others one resource shares, per kind',
              f"""SELECT IF(o.kind = 'signer_certificate', o.kind, 'device_serial') k, COUNT(DISTINCT o.resource)
                  FROM {TABLE} me JOIN {TABLE} o ON o.kind = me.kind AND o.hash = me.hash AND o.resource <> me.resource
                  WHERE me.resource = {ref} AND me.key_id = 'abcd1234' AND o.key_id = 'abcd1234' GROUP BY k""")
        timed('search: the resources that share a value with one resource',
              f"""SELECT DISTINCT o.resource FROM {TABLE} me JOIN {TABLE} o
                  ON o.kind = me.kind AND o.hash = me.hash AND o.resource <> me.resource WHERE me.resource = {ref}""")
        for size in (500, 5000):
            timed(f'report of a collection of {size}: resources sharing, largest group',
                  f"""SELECT k, SUM(n), MAX(n) FROM (
                        SELECT IF(kind = 'signer_certificate', kind, 'device_serial') k, hash, COUNT(DISTINCT resource) n
                        FROM {TABLE} WHERE resource <= {size} GROUP BY k, hash HAVING n >= 2) g GROUP BY k""")
        timed('report of the library: resources sharing, largest group',
              f"""SELECT k, SUM(n), MAX(n) FROM (
                    SELECT IF(kind = 'signer_certificate', kind, 'device_serial') k, hash, COUNT(DISTINCT resource) n
                    FROM {TABLE} GROUP BY k, hash HAVING n >= 2) g GROUP BY k""")
        timed('CSV of the library: the kinds each resource shares',
              f"""SELECT t.resource, GROUP_CONCAT(DISTINCT t.kind) FROM {TABLE} t JOIN (
                    SELECT kind, hash FROM {TABLE} GROUP BY kind, hash HAVING COUNT(*) >= 2) g
                  ON g.kind = t.kind AND g.hash = t.hash GROUP BY t.resource""", repeat=3)
    finally:
        sql(f'DROP TABLE IF EXISTS {TABLE}')
        print('  table dropped:', sql(f"SHOW TABLES LIKE '{TABLE}'").strip() == '')


def main():
    work = pathlib.Path(tempfile.mkdtemp(prefix='.c2pa-linkability.', dir=pathlib.Path.home()))  # Docker can read it
    subprocess.run(['docker', 'rm', '-f', CONTAINER], capture_output=True)
    try:
        made = files(work)
        run('docker', 'run', '-d', '--name', CONTAINER, '-v', f'{work}:/work', '-v',
            f"{ROOT / 'plugin/c2pa_check'}:/plugin:ro", '--entrypoint', 'sleep', 'docker-resourcespace', '3600')
        (work / 'inspect.php').write_text(INSPECT)
        out = subprocess.run(['docker', 'exec', CONTAINER, 'php', '-d', 'memory_limit=1G', '/work/inspect.php',
                              *[f'/work/{name}' for name in made]], capture_output=True, text=True)
        print('== Part 1: the values the scan sees')
        for line in out.stdout.splitlines():
            if not line.startswith('{'):
                print('  ', line[:200])
                continue
            row = json.loads(line)
            print(f"\n{row['file']}: verdict {row.get('verdict')}")
            for where, item, values in row['serials']:
                print(f"  serial  {where:20} {item:42} {json.dumps(values)}")
            for c in row['certificates']:
                who = c['signer'] or {}
                print(f"  cert    {'active' if c['active'] else 'earlier':8} leaf {c['leaf_sha256']} chain {c['chain']}"
                      f"  O={who.get('organization')!r} CN={who.get('name')!r}")
        if out.stderr.strip():
            print('stderr:', out.stderr.strip()[:500])
        timing()
    finally:
        subprocess.run(['docker', 'rm', '-f', CONTAINER], capture_output=True)
        if KEEP:
            print('kept:', work)
        else:
            shutil.rmtree(work)


if __name__ == '__main__':
    main()
