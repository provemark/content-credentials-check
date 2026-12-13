#!/usr/bin/env python3
"""What SPEC-028 relies on, measured on the verifier's corpus (step 1).

Reads the image files of tests/Fixtures/writers/ and
tests/Fixtures/public-testfiles/ of the verifier repository at a tag
(v0.13.0, as bundled), and runs the plugin's bundled verifier on each in
the development image. Per file it prints counts and times only, never a
name, a text or a URI:

  manifests   the manifests in toArray(), and how many are not the active one
  signers     of the manifests that are not the active one: how many have an
              entry in evidence() with a certificate, and how many of those
              certificates give an organisation or a common name
  actions     actions with a non-empty string description, in the active
              manifest and in the others
  redacted    entries of the claims' redacted_assertions in toCrJson(), and
              thumbnail references in toArray() that point at one of them
  ms          verify(), toArray() and toCrJson(), in milliseconds

Usage: tests/measurements/earlier-signers.py <verifier repository> [tag]
Needs on the host: git, Docker (image docker-resourcespace). Writes nothing
into the verifier repository; leaves nothing behind.
"""
import pathlib
import shutil
import subprocess
import sys
import tempfile

ROOT = pathlib.Path(__file__).resolve().parents[2]
PLUGIN = ROOT / 'plugin' / 'c2pa_check'
DIRS = ['tests/Fixtures/writers', 'tests/Fixtures/public-testfiles']
EXTENSIONS = {'.jpg', '.jpeg', '.png', '.webp', '.tif', '.tiff', '.avif', '.heic', '.gif'}

PROBE = r'''<?php
declare(strict_types=1);
require '/plugin/vendor/autoload.php';

function present(mixed $v): bool
{
    return is_string($v) && trim((string) preg_replace('/\p{C}+/u', '', $v)) !== '' && $v !== '(no CN)';
}

$out = [];
foreach (array_slice($argv, 1) as $file) {
    $row = ['file' => basename($file)];
    try {
        $t0 = hrtime(true);
        $report = (new Provemark\C2paVerifier\Verifier\Verifier())->verify(fopen($file, 'rb'));
        $t1 = hrtime(true);
        $array = $report->toArray();
        $t2 = hrtime(true);
        $crjson = $report->hasManifest ? $report->toCrJson() : '{}';
        $t3 = hrtime(true);
        $row['ms'] = [round(($t1 - $t0) / 1e6, 1), round(($t2 - $t1) / 1e6, 1), round(($t3 - $t2) / 1e6, 1)];
    } catch (Throwable $e) {
        $row['error'] = get_class($e);
        $out[] = $row;
        continue;
    }
    $manifests = is_array($array['manifests'] ?? null) ? $array['manifests'] : [];
    $active = $array['active_manifest'] ?? null;
    $others = array_values(array_filter(array_keys($manifests), fn ($l) => (string) $l !== $active));
    $row['manifests'] = [count($manifests), count($others)];

    $evidence = $report->evidence();
    $withCert = 0;
    $named = 0;
    foreach ($others as $label) {
        $e = $evidence[$label] ?? null;
        if ($e === null || $e->certificates === []) {
            continue;
        }
        $withCert++;
        $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($e->certificates[0]), 64) . "-----END CERTIFICATE-----\n";
        $parsed = openssl_x509_parse($pem);
        $subject = is_array($parsed) ? ($parsed['subject'] ?? []) : [];
        if (present($subject['O'] ?? null) || present($subject['CN'] ?? null)) {
            $named++;
        }
    }
    $row['signers'] = [count($others), $withCert, $named];

    $actions = [0, 0];
    foreach ($manifests as $label => $manifest) {
        foreach (is_array($manifest['assertions'] ?? null) ? $manifest['assertions'] : [] as $assertion) {
            if (!preg_match('/^c2pa\.actions(\.v2)?(__\d+)?$/D', (string) ($assertion['label'] ?? ''))) {
                continue;
            }
            foreach (is_array($assertion['data']['actions'] ?? null) ? $assertion['data']['actions'] : [] as $action) {
                if (is_array($action) && is_string($action['description'] ?? null) && trim($action['description']) !== '') {
                    $actions[(string) $label === $active ? 0 : 1]++;
                }
            }
        }
    }
    $row['actions'] = $actions;

    $redacted = [];
    $walk = function (mixed $node) use (&$walk, &$redacted): void {
        if (!is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            if ($key === 'redacted_assertions' && is_array($value)) {
                foreach ($value as $uri) {
                    if (is_string($uri)) {
                        $redacted[$uri] = true;
                    }
                }
            } else {
                $walk($value);
            }
        }
    };
    $walk(json_decode($crjson, true));
    $pointing = 0;
    foreach ($manifests as $manifest) {
        $refs = [$manifest['thumbnail']['identifier'] ?? null];
        foreach (is_array($manifest['ingredients'] ?? null) ? $manifest['ingredients'] : [] as $ingredient) {
            $refs[] = $ingredient['thumbnail']['identifier'] ?? null;
        }
        foreach ($refs as $ref) {
            if (is_string($ref) && isset($redacted[$ref])) {
                $pointing++;
            }
        }
    }
    $row['redacted'] = [count($redacted), $pointing];
    $out[] = $row;
}
echo json_encode($out), "\n";
'''


def main() -> int:
    if len(sys.argv) not in (2, 3):
        print(__doc__.strip().splitlines()[-3], file=sys.stderr)
        return 2
    repo = pathlib.Path(sys.argv[1])
    tag = sys.argv[2] if len(sys.argv) == 3 else 'v0.13.0'
    work = pathlib.Path(tempfile.mkdtemp(prefix='.c2pa-earlier.', dir=pathlib.Path.home()))  # Docker can read it
    try:
        # read one by one: the repository's export-ignore keeps tests out of `git archive`
        listed = subprocess.run(['git', '-C', str(repo), 'ls-tree', '--name-only', tag, *[d + '/' for d in DIRS]],
                                check=True, capture_output=True, text=True).stdout.split('\n')
        files = []
        for name in sorted(n for n in listed if pathlib.PurePosixPath(n).suffix.lower() in EXTENSIONS):
            target = work / name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(subprocess.run(['git', '-C', str(repo), 'show', f'{tag}:{name}'],
                                              check=True, capture_output=True).stdout)
            files.append(target)
        (work / 'probe.php').write_text(PROBE)
        names = ['/work/' + str(p.relative_to(work)) for p in files]
        import json
        result = subprocess.run(['docker', 'run', '--rm', '-v', f'{work}:/work:ro', '-v', f'{PLUGIN}:/plugin:ro',
                                 '--entrypoint', 'php', 'docker-resourcespace', '-d', 'memory_limit=1G',
                                 '/work/probe.php', *names], check=True, capture_output=True)
        rows = json.loads(result.stdout.decode().strip().splitlines()[-1])
    finally:
        shutil.rmtree(work)

    print(f'{len(rows)} files, verifier corpus at {tag}')
    print(f'{"file":48} {"manifests":>9} {"signers":>9} {"actions":>8} {"redacted":>9}  ms verify/toArray/toCrJson')
    totals = {'others': 0, 'with_cert': 0, 'named': 0, 'active_desc': 0, 'other_desc': 0,
              'files_desc': 0, 'files_earlier': 0, 'redacted': 0, 'pointing': 0, 'errors': 0}
    crjson_ms = []
    for row in rows:
        if 'error' in row:
            totals['errors'] += 1
            print(f'{row["file"]:48} error {row["error"]}')
            continue
        m, s, a, r, ms = row['manifests'], row['signers'], row['actions'], row['redacted'], row['ms']
        print(f'{row["file"]:48} {m[0]:>4}/{m[1]:<4} {s[0]:>3}/{s[1]}/{s[2]:<3} {a[0]:>3}/{a[1]:<4} {r[0]:>4}/{r[1]:<4}'
              f'  {ms[0]}/{ms[1]}/{ms[2]}')
        totals['others'] += s[0]
        totals['with_cert'] += s[1]
        totals['named'] += s[2]
        totals['active_desc'] += a[0]
        totals['other_desc'] += a[1]
        totals['files_desc'] += 1 if a[0] + a[1] else 0
        totals['files_earlier'] += 1 if s[0] else 0
        totals['redacted'] += r[0]
        totals['pointing'] += r[1]
        crjson_ms.append(ms[2])
    print()
    print(f'earlier manifests: {totals["others"]} in {totals["files_earlier"]} files; '
          f'with a certificate in evidence(): {totals["with_cert"]}; with an organisation or name: {totals["named"]}')
    print(f'actions with a description: {totals["active_desc"]} in active manifests, '
          f'{totals["other_desc"]} in earlier ones, in {totals["files_desc"]} files')
    print(f'redacted assertions: {totals["redacted"]}; thumbnail references pointing at one: {totals["pointing"]}')
    if crjson_ms:
        print(f'toCrJson(): at most {max(crjson_ms)} ms, median {sorted(crjson_ms)[len(crjson_ms) // 2]} ms')
    print(f'errors: {totals["errors"]}')
    return 0


if __name__ == '__main__':
    sys.exit(main())
