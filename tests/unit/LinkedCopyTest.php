<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-030 step 3: a cleaned copy signed with the original as its parent
 * ingredient, the original's assertions redacted (AC3), the check after
 * signing (AC4), and what happens when it fails or the original cannot be
 * linked (AC2's outcome, AC5, AC7), without a download. Runs the c2patool,
 * ExifTool and ImageMagick at hand (the host's, and the ResourceSpace
 * image's in tools/check.sh). Test signers are made here, their names
 * marked TEST and "not trusted"; made originals hold only marked
 * fictitious values.
 */
#[Group('SPEC-030')]
final class LinkedCopyTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    private string $work = '';
    private string $folder = '';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/clean.php';
        require_once self::PLUGIN . '/include/sign.php';
        $this->work = self::directory('c2pa-link-work.');
        $this->folder = self::directory('c2pa-link-temp.');
        mkdir($this->work . '/keys', 0700);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->work) . ' ' . escapeshellarg($this->folder));
    }

    private static function directory(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));
        return $dir;
    }

    private static function tool(): string
    {
        $path = trim((string) shell_exec('command -v c2patool'));
        self::assertNotSame('', $path, 'c2patool is required on PATH');
        return $path;
    }

    /**
     * A test CA and P-256 signer in keys/; the key is 0600.
     *
     * @return array{tool: string, chain: string, key: string}
     */
    private function signer(string $name): array
    {
        $dir = $this->work . '/keys';
        if (!is_file("$dir/$name-chain.pem")) {
            file_put_contents("$dir/$name.cnf", "[req]\ndistinguished_name=dn\nprompt=no\n[dn]\n"
                . "O=C2PA_ResourceSpace TEST\nCN=TEST $name - not trusted\n"
                . "[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n"
                . "subjectKeyIdentifier=hash\n[leaf]\nbasicConstraints=critical,CA:FALSE\n"
                . "keyUsage=critical,digitalSignature\nextendedKeyUsage=1.3.6.1.4.1.62558.2.1,emailProtection\n"
                . "subjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n");
            $p256 = '-algorithm EC -pkeyopt ec_paramgen_curve:P-256';
            foreach (
                [
                    "genpkey $p256 -out $name-ca.key",
                    "req -new -x509 -key $name-ca.key -config $name.cnf -extensions ca -days 30 -out $name-ca.pem",
                    "genpkey $p256 -out $name.key",
                    "req -new -key $name.key -config $name.cnf -out $name.csr",
                    "x509 -req -in $name.csr -CA $name-ca.pem -CAkey $name-ca.key -CAcreateserial"
                        . " -extfile $name.cnf -extensions leaf -days 2 -out $name.pem",
                ] as $command
            ) {
                exec('cd ' . escapeshellarg($dir) . " && openssl $command 2>&1", $output, $status);
                self::assertSame(0, $status, implode("\n", $output));
            }
            file_put_contents("$dir/$name-chain.pem", file_get_contents("$dir/$name.pem")
                . file_get_contents("$dir/$name-ca.pem"));
            chmod("$dir/$name.key", 0600);
        }
        return ['tool' => self::tool(), 'chain' => "$dir/$name-chain.pem", 'key' => "$dir/$name.key"];
    }

    /**
     * An original in the format of $extension, made from fixture A and signed
     * by a test person with a creator, a place and, when $description, an
     * action description, all marked FICTITIOUS.
     */
    private function made(string $extension, bool $description = false): string
    {
        $unsigned = $this->work . '/unsigned.' . $extension;
        // ImageMagick 7 on the host, 6 (convert) in the ResourceSpace image
        $magick = trim((string) shell_exec('command -v magick || command -v convert'));
        exec(escapeshellarg($magick) . ' ' . escapeshellarg(self::IMAGES . '/A-plain.jpg') . ' '
            . escapeshellarg($unsigned), $o, $status);
        self::assertSame(0, $status);
        $person = $this->signer('person');
        $created = ['action' => 'c2pa.created',
            'digitalSourceType' => 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture'];
        if ($description) {
            $created['description'] = 'FICTITIOUS description';
        }
        $definition = $this->work . '/person.json';
        file_put_contents($definition, (string) json_encode([
            'alg' => 'es256', 'private_key' => $person['key'], 'sign_cert' => $person['chain'],
            'title' => 'FICTITIOUS-title.' . $extension,
            'assertions' => [
                ['label' => 'c2pa.actions', 'data' => ['actions' => [$created]]],
                ['label' => 'cawg.metadata', 'data' => ['@context' => ['dc' => 'http://purl.org/dc/elements/1.1/'],
                    'dc:creator' => ['FICTITIOUS creator']]],
                ['label' => 'c2pa.metadata', 'data' => ['@context' => ['exif' => 'http://ns.adobe.com/exif/1.0/'],
                    'exif:GPSLatitude' => '52,24.0N', 'exif:GPSLongitude' => '4,54.0E']],
            ],
        ], JSON_UNESCAPED_SLASHES));
        $original = $this->work . '/original.' . $extension;
        exec(escapeshellarg(self::tool()) . ' ' . escapeshellarg($unsigned) . ' -m ' . escapeshellarg($definition)
            . ' -o ' . escapeshellarg($original) . ' -f 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        return $original;
    }

    /** A fixture, copied into the work folder. */
    private function fixture(string $name): string
    {
        $path = $this->work . '/' . $name;
        copy(self::IMAGES . '/' . $name, $path);
        return $path;
    }

    /** A cleaned copy (SPEC-027) of $original, in the temporary folder. */
    private function copy(string $original): string
    {
        $copy = c2pa_check_clean_copy(
            $original,
            pathinfo($original, PATHINFO_EXTENSION),
            $this->folder,
            escapeshellarg('exiftool'),
            escapeshellarg('identify')
        );
        self::assertNotNull($copy, 'a cleaned copy');
        return $copy;
    }

    /**
     * @param array{tool: string, chain: string, key: string}|null $config
     * @param (Closure(list<string>, int): array{status: string, exit: int|null, output: string})|null $run
     * @return array{status: string, path: string|null}
     */
    private function link(string $original, ?string $copy = null, ?array $config = null, ?Closure $run = null): array
    {
        $extension = pathinfo($original, PATHINFO_EXTENSION);
        return c2pa_check_sign_linked(
            $copy ?? $this->copy($original),
            $extension,
            $original,
            $this->folder,
            $config ?? $this->signer('org'),
            escapeshellarg('exiftool'),
            escapeshellarg('identify'),
            $run
        );
    }

    /**
     * @param array<mixed> $args
     * @return list<string>
     */
    private static function strings(array $args): array
    {
        return array_values(array_map(static fn (mixed $arg): string => is_string($arg) ? $arg : '', $args));
    }

    /** @param list<string> $args */
    private static function argument(array $args, string $flag): string
    {
        return $args[(int) array_search($flag, $args, true) + 1] ?? '';
    }

    /**
     * c2patool as the plugin runs it, after $before has changed its arguments or files.
     *
     * @param Closure(list<string>): list<string> $before
     * @return Closure(list<string>, int): array{status: string, exit: int|null, output: string}
     */
    private static function realAfter(Closure $before): Closure
    {
        return static fn (array $args, int $seconds): array => c2pa_check_run_tool(
            $before(self::strings($args)),
            $seconds
        );
    }

    /** @return list<string> the names in the temporary folder, sorted */
    private function left(): array
    {
        $names = array_values(array_diff((array) scandir($this->folder), ['.', '..']));
        sort($names);
        return array_map('strval', $names);
    }

    /** @return list<array<string, mixed>> the manifests, as crJSON, the active one first */
    private static function manifests(string $path): array
    {
        $stream = fopen($path, 'rb');
        self::assertNotFalse($stream);
        $report = (new \Provemark\C2paVerifier\Verifier\Verifier())->verify($stream);
        fclose($stream);
        $crJson = json_decode($report->toCrJson(), true);
        self::assertIsArray($crJson);
        self::assertIsArray($crJson['manifests'] ?? null);
        /** @var list<array<string, mixed>> */
        return $crJson['manifests'];
    }

    /** @return list<string> */
    private static function redactable(string $original): array
    {
        return c2pa_check_redactable(['manifests' => self::manifests($original)]);
    }

    /**
     * $value put at $path in $array.
     *
     * @param array<mixed> $array
     * @param list<string|int> $path
     * @return array<mixed>
     */
    private static function put(array $array, array $path, mixed $value): array
    {
        $key = array_shift($path);
        if ($key === null) {
            return $array;
        }
        $inner = $array[$key] ?? [];
        $array[$key] = $path === [] ? $value : self::put(is_array($inner) ? $inner : [], $path, $value);
        return $array;
    }

    /** @return iterable<string, array{string}> */
    public static function formats(): iterable
    {
        foreach (['jpg', 'png', 'webp', 'tif'] as $extension) {
            yield $extension => [$extension];
        }
    }

    // --- AC3: what the linked copy holds ---

    #[Test]
    #[DataProvider('formats')]
    public function ac3ALinkedCopyOfEachFormat(string $extension): void
    {
        $original = $this->made($extension);
        $copy = $this->copy($original);
        $was = [hash_file('sha256', $original), hash_file('sha256', $copy)];
        $redactions = self::redactable($original);
        $result = $this->link($original, $copy);

        self::assertSame('linked', $result['status']);
        $signed = $result['path'];
        self::assertIsString($signed);
        self::assertSame($this->folder, dirname($signed));
        self::assertStringEndsWith('.' . $extension, $signed);
        self::assertSame($was, [hash_file('sha256', $original), hash_file('sha256', $copy)], 'only read');
        $manifests = self::manifests($signed);
        self::assertCount(1 + count(self::manifests($original)), $manifests);
        $claim = $manifests[0]['claim.v2'] ?? null;
        self::assertIsArray($claim);
        $redacted = $claim['redacted_assertions'] ?? null;
        self::assertIsArray($redacted);
        sort($redacted);
        sort($redactions);
        self::assertSame($redactions, $redacted);
        self::assertCount(3, $redactions, 'the creator, the place and the thumbnail');
        self::assertTrue(c2pa_check_manifest_linked($manifests[0], $extension, $redactions));
        // nothing of the creator or the place is left; the earlier title and signer are
        $bytes = (string) file_get_contents($signed);
        self::assertStringNotContainsString('FICTITIOUS creator', $bytes);
        self::assertStringNotContainsString('52,24.0N', $bytes);
        self::assertStringContainsString('FICTITIOUS-title', $bytes);
        self::assertStringContainsString('TEST person - not trusted', $bytes);
        // AC7: only the copy and the linked copy remain
        self::assertSame([basename($copy), basename($signed)], array_values(array_intersect(
            $this->left(),
            [basename($copy), basename($signed)]
        )));
        self::assertCount(2, $this->left());
    }

    /** @return iterable<string, array{string}> */
    public static function linkable(): iterable
    {
        foreach (
            ['C-signed.jpg', 'D-signed-personal.jpg', 'E-signed.tif', 'I-signed-ingredient.jpg',
                'J-signed-people-places.jpg', 'L-signed-redacted-thumbnail.jpg'] as $name
        ) {
            yield $name => [$name];
        }
    }

    #[Test]
    #[DataProvider('linkable')]
    public function ac3TheFixturesThatCanBeLinked(string $name): void
    {
        $original = $this->fixture($name);
        $hash = hash_file('sha256', $original);
        $result = $this->link($original);
        self::assertSame('linked', $result['status']);
        self::assertIsString($result['path']);
        self::assertSame($hash, hash_file('sha256', $original));
        self::assertCount(1 + count(self::manifests($original)), self::manifests($result['path']));
    }

    #[Test]
    public function ac3WhatTheOriginalAlreadyRedactedIsNotRedactedAgain(): void
    {
        $original = $this->fixture('L-signed-redacted-thumbnail.jpg');
        $done = [];
        foreach (self::manifests($original) as $manifest) {
            $claim = $manifest['claim.v2'] ?? [];
            $done = [...$done, ...(is_array($claim) && is_array($claim['redacted_assertions'] ?? null)
                ? $claim['redacted_assertions'] : [])];
        }
        self::assertNotSame([], $done);
        $redactable = self::redactable($original);
        self::assertSame([], array_values(array_intersect(self::strings($done), $redactable)));
        self::assertCount(3, $redactable, 'one claim thumbnail per manifest');
    }

    #[Test]
    public function ac3WhatMayBeRedacted(): void
    {
        $crJson = ['manifests' => [
            ['label' => 'urn:c2pa:new', 'claim.v2' => [
                'created_assertions' => [['url' => 'self#jumbf=c2pa.assertions/c2pa.ingredient.v3'],
                    ['url' => 'self#jumbf=c2pa.assertions/c2pa.actions.v2'],
                    ['url' => 'self#jumbf=c2pa.assertions/c2pa.thumbnail.claim'],
                    ['url' => 'self#jumbf=c2pa.assertions/c2pa.hash.data']],
                'gathered_assertions' => [['url' => 'self#jumbf=c2pa.assertions/c2pa.actions.v2__1'],
                    ['url' => 'self#jumbf=c2pa.assertions/cawg.metadata']],
                'redacted_assertions' => ['self#jumbf=/c2pa/urn:c2pa:old/c2pa.assertions/stds.exif'],
            ]],
            ['label' => 'urn:c2pa:old', 'claim' => [
                'assertions' => [['url' => 'self#jumbf=c2pa.assertions/stds.exif'],
                    ['url' => 'self#jumbf=c2pa.assertions/c2pa.hash.bmff.v2'],
                    ['url' => 'self#jumbf=c2pa.assertions/c2pa.soft-binding'],
                    ['url' => 'self#jumbf=c2pa.assertions/cawg.identity']],
            ]],
        ]];
        self::assertSame([
            'self#jumbf=/c2pa/urn:c2pa:new/c2pa.assertions/c2pa.thumbnail.claim',
            'self#jumbf=/c2pa/urn:c2pa:new/c2pa.assertions/cawg.metadata',
            'self#jumbf=/c2pa/urn:c2pa:old/c2pa.assertions/c2pa.soft-binding',
            'self#jumbf=/c2pa/urn:c2pa:old/c2pa.assertions/cawg.identity',
        ], c2pa_check_redactable($crJson));
        self::assertSame([], c2pa_check_redactable([]));
        self::assertSame([], c2pa_check_redactable(['manifests' => [['claim.v2' => []]]]), 'no label');
    }

    // --- AC2's outcome: not linked, so that the caller signs without the link ---

    #[Test]
    public function ac3AnOriginalWithMoreThanEarlierSignersAndTitlesLeftIsNotLinked(): void
    {
        foreach ([$this->made('jpg', true), $this->fixture('K-signed-earlier-signer.jpg')] as $original) {
            $copy = $this->copy($original);
            self::assertSame(['status' => 'unlinkable', 'path' => null], $this->link($original, $copy));
            self::assertSame([basename($copy)], $this->left(), basename($original));
            unlink($copy);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function notValid(): iterable
    {
        yield 'no Content Credentials' => ['A-plain.jpg'];
        yield 'changed' => ['E-signed-changed.tif'];
        yield 'expired' => ['F-signed-expired.jpg'];
    }

    #[Test]
    #[DataProvider('notValid')]
    public function ac2AnOriginalThatIsNotValidIsNotLinkedAndNotSigned(string $name): void
    {
        $original = $this->fixture($name);
        $copy = $this->copy($original);
        $calls = 0;
        $run = static function (array $args, int $seconds) use (&$calls): array {
            $calls++;
            return c2pa_check_run_tool(self::strings($args), $seconds);
        };
        self::assertSame(['status' => 'unlinkable', 'path' => null], $this->link($original, $copy, null, $run));
        self::assertSame(0, $calls);
        self::assertSame([basename($copy)], $this->left());
    }

    // --- AC5: c2patool fails, or the result fails the check ---

    /** @return iterable<string, array{array{status: string, exit: int|null, output: string}, bool}> */
    public static function failures(): iterable
    {
        yield 'an error' => [['status' => 'failed', 'exit' => 1, 'output' => ''], false];
        yield 'too slow' => [['status' => 'timeout', 'exit' => null, 'output' => ''], false];
        yield 'an error after writing a file' => [['status' => 'failed', 'exit' => 1, 'output' => ''], true];
        yield 'no error but an empty file' => [['status' => 'ok', 'exit' => 0, 'output' => ''], true];
    }

    /** @param array{status: string, exit: int|null, output: string} $answer */
    #[Test]
    #[DataProvider('failures')]
    public function ac5WhenC2patoolFailsNothingIsGivenAndNothingIsLeft(array $answer, bool $writes): void
    {
        $original = $this->made('jpg');
        $copy = $this->copy($original);
        $run = static function (array $args) use ($answer, $writes): array {
            if ($writes) {
                file_put_contents(self::argument(self::strings($args), '-o'), '');
            }
            return $answer;
        };
        self::assertSame(['status' => 'failed', 'path' => null], $this->link($original, $copy, null, $run));
        self::assertSame([basename($copy)], $this->left());
    }

    #[Test]
    public function ac5AnErrorAfterACompleteLinkedCopyIsRefused(): void
    {
        // measured: c2patool can end with an error and leave a complete file
        $original = $this->made('jpg');
        $copy = $this->copy($original);
        $run = static function (array $args, int $seconds): array {
            c2pa_check_run_tool(self::strings($args), $seconds);
            return ['status' => 'failed', 'exit' => 1, 'output' => ''];
        };
        self::assertSame(['status' => 'failed', 'path' => null], $this->link($original, $copy, null, $run));
        self::assertSame([basename($copy)], $this->left());
    }

    #[Test]
    public function ac5ASignatureByAnotherCertificateIsRefused(): void
    {
        $other = $this->signer('other');
        $run = self::realAfter(static function (array $args) use ($other): array {
            $path = self::argument($args, '-m');
            $definition = json_decode((string) file_get_contents($path), true);
            self::assertIsArray($definition);
            file_put_contents($path, (string) json_encode(
                ['private_key' => $other['key'], 'sign_cert' => $other['chain']] + $definition
            ));
            return $args;
        });
        $original = $this->made('jpg');
        self::assertSame(['status' => 'failed', 'path' => null], $this->link($original, null, null, $run));
    }

    #[Test]
    public function ac5AnotherOriginalAsTheIngredientIsRefused(): void
    {
        // c2patool is given fixture C as the parent: valid, but not the original's manifests
        $other = $this->fixture('C-signed.jpg');
        $run = self::realAfter(static function (array $args) use ($other): array {
            $args[(int) array_search('-p', $args, true) + 1] = $other;
            return array_values($args);
        });
        $original = $this->made('jpg');
        self::assertSame(['status' => 'failed', 'path' => null], $this->link($original, null, null, $run));
        self::assertCount(1, $this->left());
    }

    #[Test]
    public function ac5WithoutTheRedactionsTheResultIsRefused(): void
    {
        $run = self::realAfter(static function (array $args): array {
            $path = self::argument($args, '-m');
            $definition = json_decode((string) file_get_contents($path), true);
            self::assertIsArray($definition);
            unset($definition['redactions'], $definition['assertions']);
            file_put_contents($path, (string) json_encode($definition));
            return $args;
        });
        $original = $this->made('jpg');
        self::assertSame(['status' => 'failed', 'path' => null], $this->link($original, null, null, $run));
    }

    #[Test]
    public function ac5ACopyInWhichThePluginFindsSomethingIsRefused(): void
    {
        // not a cleaned copy: fixture B with its personal data
        $original = $this->made('jpg');
        $file = $this->folder . '/B.jpg';
        copy(self::IMAGES . '/B-exif-personal.jpg', $file);
        self::assertSame(['status' => 'failed', 'path' => null], $this->link($original, $file));
        self::assertSame(['B.jpg'], $this->left());
    }

    // --- AC4 item 2: the new manifest and the original's ---

    #[Test]
    public function ac4Item2TheOriginalsManifestsAreCounted(): void
    {
        $original = $this->made('jpg');
        $copy = $this->copy($original);
        $config = $this->signer('org');
        $result = $this->link($original, $copy, $config);
        self::assertIsString($result['path']);
        $pem = c2pa_check_first_certificate($config['chain']);
        self::assertIsString($pem);
        $check = static fn (int $manifests): string => c2pa_check_signed_result(
            (string) $result['path'],
            $copy,
            'jpeg',
            'jpg',
            $pem,
            escapeshellarg('exiftool'),
            escapeshellarg('identify'),
            30,
            ['original' => $original, 'redactions' => self::redactable($original), 'manifests' => $manifests]
        );
        self::assertSame('ok', $check(1));
        self::assertSame('failed', $check(0));
        self::assertSame('failed', $check(2));
    }

    // --- AC4 item 4: the new manifest ---

    /** @return iterable<string, array{list<string|int>, mixed}> where in the manifest, and what to put there */
    public static function changes(): iterable
    {
        $opened = ['assertions', 'c2pa.actions.v2', 'actions'];
        $redacted = ['assertions', 'c2pa.actions.v2__1', 'actions'];
        $ingredient = ['assertions', 'c2pa.ingredient.v3'];
        yield 'another title' => [['claim.v2', 'dc:title'], 'FICTITIOUS.jpg'];
        yield 'another generator' => [['claim.v2', 'claim_generator_info', 'name'], 'FICTITIOUS'];
        yield 'a claim field more' => [['claim.v2', 'claim_generator'], 'FICTITIOUS'];
        yield 'something more gathered' => [['claim.v2', 'gathered_assertions', 1], ['url' => 'self#jumbf=x']];
        yield 'a redaction more' => [['claim.v2', 'redacted_assertions', 9], 'self#jumbf=/c2pa/x/c2pa.assertions/y'];
        yield 'a redaction less' => [['claim.v2', 'redacted_assertions'], []];
        yield 'an assertion more' => [['assertions', 'stds.exif'], ['exif:Artist' => 'FICTITIOUS']];
        yield 'an ingredient field more' => [[...$ingredient, 'dc:title'], 'FICTITIOUS.jpg'];
        yield 'an ingredient thumbnail' => [[...$ingredient, 'thumbnail'], ['url' => 'self#jumbf=x']];
        yield 'another relationship' => [[...$ingredient, 'relationship'], 'componentOf'];
        yield 'an ingredient that failed' => [[...$ingredient, 'validationResults', 'activeManifest', 'failure', 0],
            ['code' => 'assertion.dataHash.mismatch', 'url' => 'self#jumbf=x']];
        yield 'another opening' => [[...$opened, 0, 'action'], 'c2pa.edited'];
        yield 'an action more beside the opening' => [[...$opened, 1], ['action' => 'c2pa.published']];
        yield 'another redaction action' => [[...$redacted, 0, 'action'], 'c2pa.edited'];
        yield 'another reason' => [[...$redacted, 0, 'reason'], 'c2pa.invalid.data'];
        yield 'a field more in a redaction action' => [[...$redacted, 0, 'description'], 'FICTITIOUS'];
        yield 'a redaction action for something else' => [[...$redacted, 0, 'parameters', 'redacted'],
            'self#jumbf=/c2pa/x/c2pa.assertions/y'];
        yield 'a redaction action twice' => [[...$redacted, 2], 'twice'];
        yield 'a redaction action less' => [[...$redacted], 'one less'];
    }

    /** @param list<string|int> $path */
    #[Test]
    #[DataProvider('changes')]
    public function ac4Item4TheNewManifest(array $path, mixed $value): void
    {
        $original = $this->made('jpg');
        $redactions = self::redactable($original);
        $result = $this->link($original);
        self::assertIsString($result['path']);
        $manifest = self::manifests($result['path'])[0];
        self::assertTrue(c2pa_check_manifest_linked($manifest, 'jpg', $redactions));
        self::assertTrue(c2pa_check_manifest_linked($manifest, 'JPG', array_reverse($redactions)), 'in any order');
        self::assertFalse(c2pa_check_manifest_linked($manifest, 'png', $redactions));
        self::assertFalse(c2pa_check_manifest_linked($manifest, 'jpg', array_slice($redactions, 1)));
        $assertions = $manifest['assertions'] ?? null;
        self::assertIsArray($assertions);
        $gathered = $assertions['c2pa.actions.v2__1'] ?? null;
        self::assertIsArray($gathered);
        $actions = $gathered['actions'] ?? null;
        self::assertIsArray($actions);
        self::assertCount(3, $actions);
        if ($value === 'twice') {
            $value = $actions[0];
        } elseif ($value === 'one less') {
            $value = array_slice($actions, 1);
        }
        self::assertFalse(c2pa_check_manifest_linked(self::put($manifest, $path, $value), 'jpg', $redactions));
    }

    #[Test]
    public function ac4Item4NothingToRedact(): void
    {
        // an original with only an action and its hard binding, and no thumbnail
        $unsigned = $this->work . '/bare.jpg';
        copy(self::IMAGES . '/A-plain.jpg', $unsigned);
        $person = $this->signer('person');
        $definition = $this->work . '/bare.json';
        file_put_contents($definition, (string) json_encode(['alg' => 'es256', 'private_key' => $person['key'],
            'sign_cert' => $person['chain'], 'title' => 'bare.jpg']));
        $settings = $this->work . '/settings.toml';
        file_put_contents($settings, "[builder.thumbnail]\nenabled = false\n");
        $original = $this->work . '/original-bare.jpg';
        exec(escapeshellarg(self::tool()) . ' ' . escapeshellarg($unsigned) . ' -m ' . escapeshellarg($definition)
            . ' -o ' . escapeshellarg($original) . ' -f --settings ' . escapeshellarg($settings) . ' 2>&1', $o, $s);
        self::assertSame(0, $s, implode("\n", $o));
        self::assertSame([], self::redactable($original));
        $result = $this->link($original);
        self::assertSame('linked', $result['status']);
        self::assertIsString($result['path']);
        $manifest = self::manifests($result['path'])[0];
        self::assertTrue(c2pa_check_manifest_linked($manifest, 'jpg', []));
        $claim = $manifest['claim.v2'] ?? null;
        self::assertIsArray($claim);
        self::assertSame([], $claim['redacted_assertions'] ?? []);
    }
}
