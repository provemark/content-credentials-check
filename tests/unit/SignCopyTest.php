<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-029 step 3: signing a cleaned copy and the check after signing (AC4),
 * and what happens when it fails (AC5, AC7), without a download. Runs the
 * c2patool, ExifTool and ImageMagick at hand (the host's, and the
 * ResourceSpace image's in tools/check.sh). Test signers are made here,
 * their names marked TEST and "not trusted".
 */
#[Group('SPEC-029')]
final class SignCopyTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    private string $work = '';
    private string $folder = '';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/clean.php';
        require_once self::PLUGIN . '/include/sign.php';
        $this->work = self::directory('c2pa-sign-work.');
        $this->folder = self::directory('c2pa-sign-temp.');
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
                "x509 -req -in $name.csr -CA $name-ca.pem -CAkey $name-ca.key -CAcreateserial -extfile $name.cnf"
                    . " -extensions leaf -days 2 -out $name.pem",
            ] as $command
        ) {
            exec('cd ' . escapeshellarg($dir) . " && openssl $command 2>&1", $output, $status);
            self::assertSame(0, $status, implode("\n", $output));
        }
        file_put_contents("$dir/$name-chain.pem", file_get_contents("$dir/$name.pem")
            . file_get_contents("$dir/$name-ca.pem"));
        chmod("$dir/$name.key", 0600);
        return ['tool' => self::tool(), 'chain' => "$dir/$name-chain.pem", 'key' => "$dir/$name.key"];
    }

    /** A cleaned copy (SPEC-027) of fixture A in the format of $extension, in the temporary folder. */
    private function copy(string $extension, string $from = 'A-plain.jpg'): string
    {
        $original = $this->work . '/original.' . $extension;
        // ImageMagick 7 on the host, 6 (convert) in the ResourceSpace image
        $magick = trim((string) shell_exec('command -v magick || command -v convert'));
        exec(escapeshellarg($magick) . ' ' . escapeshellarg(self::IMAGES . '/' . $from) . ' '
            . escapeshellarg($original), $o, $status);
        self::assertSame(0, $status);
        $copy = c2pa_check_clean_copy(
            $original,
            $extension,
            $this->folder,
            escapeshellarg('exiftool'),
            escapeshellarg('identify')
        );
        self::assertNotNull($copy, "a cleaned $extension copy");
        return $copy;
    }

    /**
     * @param array{tool: string, chain: string, key: string} $config
     * @param (Closure(list<string>, int): array{status: string, exit: int|null, output: string})|null $run
     */
    private function sign(string $copy, string $extension, array $config, ?Closure $run = null): ?string
    {
        return c2pa_check_sign_copy(
            $copy,
            $extension,
            $this->folder,
            $config,
            escapeshellarg('exiftool'),
            escapeshellarg('identify'),
            $run
        );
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

    /**
     * @param array<mixed> $args
     * @return list<string>
     */
    private static function strings(array $args): array
    {
        return array_values(array_map(static fn (mixed $arg): string => is_string($arg) ? $arg : '', $args));
    }

    /**
     * A file in the plugin's own working folder (which it removes) to give c2patool instead of the copy, which
     * is left as it is: $args with its path.
     *
     * @param list<string> $args
     * @return list<string>
     */
    private static function instead(array $args, string $bytes): array
    {
        $path = dirname(self::argument($args, '-m')) . '/instead.' . pathinfo($args[1], PATHINFO_EXTENSION);
        file_put_contents($path, $bytes);
        return [$args[0], $path, ...array_slice($args, 2)];
    }

    /** @param list<string> $args */
    private static function argument(array $args, string $flag): string
    {
        return $args[(int) array_search($flag, $args, true) + 1] ?? '';
    }

    /** @return list<string> the names in the temporary folder, sorted */
    private function left(): array
    {
        $names = array_values(array_diff((array) scandir($this->folder), ['.', '..']));
        sort($names);
        return array_map('strval', $names);
    }

    /** @return array<string, mixed> the active manifest, as crJSON */
    private static function manifest(string $path): array
    {
        $stream = fopen($path, 'rb');
        self::assertNotFalse($stream);
        $report = (new \Provemark\C2paVerifier\Verifier\Verifier())->verify($stream);
        fclose($stream);
        $crJson = json_decode($report->toCrJson(), true);
        self::assertIsArray($crJson);
        self::assertIsArray($crJson['manifests'] ?? null);
        self::assertCount(1, $crJson['manifests']);
        self::assertIsArray($crJson['manifests'][0]);
        /** @var array<string, mixed> */
        return $crJson['manifests'][0];
    }

    /** @return iterable<string, array{string}> */
    public static function formats(): iterable
    {
        foreach (['jpg', 'png', 'webp', 'tif'] as $extension) {
            yield $extension => [$extension];
        }
    }

    // --- AC4: a signed copy that passes ---

    #[Test]
    #[DataProvider('formats')]
    public function ac4ASignedCopyOfEachFormat(string $extension): void
    {
        $config = $this->signer('org');
        $copy = $this->copy($extension);
        $hash = hash_file('sha256', $copy);
        $signed = $this->sign($copy, $extension, $config);

        self::assertNotNull($signed);
        self::assertSame($this->folder, dirname($signed));
        self::assertStringEndsWith('.' . $extension, $signed);
        self::assertSame($hash, hash_file('sha256', $copy), 'the copy is only read');
        $claim = self::manifest($signed)['claim.v2'] ?? null;
        self::assertIsArray($claim);
        self::assertSame('image.' . $extension, $claim['dc:title'] ?? null);
        $generator = $claim['claim_generator_info'] ?? null;
        self::assertIsArray($generator);
        self::assertSame(
            array_values(C2PA_CHECK_GENERATOR),
            [$generator['name'] ?? null, $generator['version'] ?? null]
        );
        // AC7: only the copy and the signed copy remain
        self::assertSame([basename($copy), basename($signed)], array_values(array_intersect(
            $this->left(),
            [basename($copy), basename($signed)]
        )));
        self::assertCount(2, $this->left());
    }

    #[Test]
    public function ac4TheSignerIsTheOnlyNameInTheSignedCopy(): void
    {
        $signed = $this->sign($this->copy('jpg'), 'jpg', $this->signer('org'));
        self::assertNotNull($signed);
        $bytes = (string) file_get_contents($signed);
        $traces = [$this->work, $this->folder, 'org.key', 'chain.pem', 'manifest.json', 'settings.toml', gethostname()];
        foreach ($traces as $trace) {
            self::assertStringNotContainsString((string) $trace, $bytes, 'no trace of the host');
        }
    }

    // --- AC4 item 1 and AC5: c2patool fails ---

    /** @return iterable<string, array{array{status: string, exit: int|null, output: string}, bool}> */
    public static function failures(): iterable
    {
        yield 'an error' => [['status' => 'failed', 'exit' => 1, 'output' => ''], false];
        yield 'too slow' => [['status' => 'timeout', 'exit' => null, 'output' => ''], false];
        yield 'an error after writing a file' => [['status' => 'failed', 'exit' => 1, 'output' => ''], true];
        yield 'no error but an empty file' => [['status' => 'ok', 'exit' => 0, 'output' => ''], true];
    }

    #[Test]
    public function ac5AnErrorAfterACompleteSignedCopyIsRefused(): void
    {
        $copy = $this->copy('jpg');
        $run = static function (array $args, int $seconds): array {
            c2pa_check_run_tool(self::strings($args), $seconds);
            return ['status' => 'failed', 'exit' => 1, 'output' => ''];
        };
        self::assertNull($this->sign($copy, 'jpg', $this->signer('org'), $run));
        self::assertSame([basename($copy)], $this->left());
    }

    /** @param array{status: string, exit: int|null, output: string} $answer */
    #[Test]
    #[DataProvider('failures')]
    public function ac5WhenC2patoolFailsNothingIsGivenAndNothingIsLeft(array $answer, bool $writes): void
    {
        $copy = $this->copy('jpg');
        $run = static function (array $args) use ($answer, $writes): array {
            if ($writes) {
                file_put_contents(self::argument(self::strings($args), '-o'), '');
            }
            return $answer;
        };
        self::assertNull($this->sign($copy, 'jpg', $this->signer('org'), $run));
        self::assertSame([basename($copy)], $this->left());
    }

    #[Test]
    public function ac5NothingThatC2patoolWritesToItsErrorOutputIsShownOrLogged(): void
    {
        $tool = $this->work . '/c2patool';
        file_put_contents($tool, "#!/bin/sh\necho 'FICTITIOUS-ERROR-OUTPUT' >&2\nexit 1\n");
        chmod($tool, 0700);
        $config = ['tool' => $tool] + $this->signer('org');
        $log = $this->work . '/error.log';
        $previous = ini_set('error_log', $log);
        ob_start();
        try {
            self::assertNull($this->sign($this->copy('jpg'), 'jpg', $config));
        } finally {
            $shown = (string) ob_get_clean();
            ini_set('error_log', (string) $previous);
        }
        self::assertStringNotContainsString('FICTITIOUS', $shown);
        self::assertFalse(is_file($log) && str_contains((string) file_get_contents($log), 'FICTITIOUS'));
    }

    #[Test]
    public function ac5WhatCannotBeSignedIsNot(): void
    {
        $config = $this->signer('org');
        $copy = $this->copy('jpg');
        self::assertNull($this->sign($copy, 'gif', $config), 'a format SPEC-027 does not clean');
        self::assertNull($this->sign($this->work . '/missing.jpg', 'jpg', $config), 'no copy');
        self::assertNull(
            c2pa_check_sign_copy($copy, 'jpg', $this->folder, ['tool' => null] + $config, 'exiftool', 'identify'),
            'not configured'
        );
        self::assertNull($this->sign($copy, 'jpg', ['chain' => $this->work . '/missing.pem'] + $config), 'no chain');
        self::assertSame([basename($copy)], $this->left());
    }

    // --- AC4 item 2: one manifest, valid ---

    #[Test]
    public function ac4Item2AnInvalidResultIsRefused(): void
    {
        $copy = $this->copy('png');
        // c2patool signs, then a byte of the image changes: the hash no longer matches
        $run = static function (array $args, int $seconds): array {
            $args = self::strings($args);
            $answer = c2pa_check_run_tool($args, $seconds);
            $out = self::argument($args, '-o');
            $bytes = (string) file_get_contents($out);
            $at = strrpos($bytes, 'IDAT') + 12;
            $bytes[$at] = chr(ord($bytes[$at]) ^ 0x01);
            file_put_contents($out, $bytes);
            return $answer;
        };
        self::assertNull($this->sign($copy, 'png', $this->signer('org'), $run));
        self::assertSame([basename($copy)], $this->left());
    }

    #[Test]
    public function ac4Item2AClaimThatNoLongerMatchesItsSignatureIsRefused(): void
    {
        $copy = $this->copy('jpg');
        // one digit of the claim's instance ID changes after signing: the same parts, pixels and fields
        $run = static function (array $args, int $seconds): array {
            $args = self::strings($args);
            $answer = c2pa_check_run_tool($args, $seconds);
            $out = self::argument($args, '-o');
            $bytes = (string) file_get_contents($out);
            $at = strrpos($bytes, 'xmp.iid:');
            self::assertNotFalse($at);
            $at += strlen('xmp.iid:');
            $bytes[$at] = $bytes[$at] === '0' ? '1' : '0';
            file_put_contents($out, $bytes);
            return $answer;
        };
        self::assertNull($this->sign($copy, 'jpg', $this->signer('org'), $run));
        self::assertSame([basename($copy)], $this->left());
    }

    #[Test]
    public function ac4Item2AResultWithMoreThanOneManifestIsRefused(): void
    {
        $copy = $this->copy('jpg');
        // the input already holds Content Credentials: the new manifest gets an ingredient manifest
        $run = self::realAfter(static function (array $args): array {
            return self::instead($args, (string) file_get_contents(self::IMAGES . '/C-signed.jpg'));
        });
        self::assertNull($this->sign($copy, 'jpg', $this->signer('org'), $run));
    }

    // --- AC4 item 3: the configured certificate ---

    #[Test]
    public function ac4Item3ASignatureByAnotherCertificateIsRefused(): void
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
        self::assertNull($this->sign($this->copy('jpg'), 'jpg', $this->signer('org'), $run));
    }

    // --- AC4 item 4: only the fixed list, and nothing the plugin's checks find ---

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function definitions(): iterable
    {
        require_once __DIR__ . '/../../plugin/c2pa_check/include/sign.php';
        yield 'another title' => [['title' => 'FICTITIOUS holiday.jpg']];
        yield 'another generator' => [['claim_generator_info' => [C2PA_CHECK_GENERATOR,
            ['name' => 'FICTITIOUS host']]]];
        yield 'an assertion more' => [['assertions' => [['label' => 'c2pa.actions.v2', 'data' => ['actions' => [
            ['action' => 'c2pa.edited', 'description' => 'FICTITIOUS']]]]]]];
        yield 'a thumbnail' => [['thumbnail' => ['format' => 'image/jpeg', 'identifier' => 'in.jpg']]];
    }

    /** @param array<string, mixed> $change */
    #[Test]
    #[DataProvider('definitions')]
    public function ac4Item4AManifestOutsideTheFixedListIsRefused(array $change): void
    {
        $run = self::realAfter(static function (array $args) use ($change): array {
            $path = self::argument($args, '-m');
            $definition = json_decode((string) file_get_contents($path), true);
            self::assertIsArray($definition);
            if (isset($change['thumbnail'])) {
                $change['thumbnail'] = ['format' => 'image/jpeg', 'identifier' => $args[1]];
            }
            file_put_contents($path, (string) json_encode($change + $definition));
            return $args;
        });
        self::assertNull($this->sign($this->copy('jpg'), 'jpg', $this->signer('org'), $run));
    }

    /** @return iterable<string, array{list<string|int>, mixed}> where in the manifest, and what to put there */
    public static function changes(): iterable
    {
        $action = ['assertions', 'c2pa.actions.v2', 'actions'];
        $ingredient = ['assertions', 'c2pa.ingredient.v3'];
        yield 'another title' => [['claim.v2', 'dc:title'], 'FICTITIOUS.jpg'];
        yield 'another generator' => [['claim.v2', 'claim_generator_info', 'name'], 'FICTITIOUS'];
        yield 'another version' => [['claim.v2', 'claim_generator_info', 'version'], '9'];
        yield 'a generator field more' => [['claim.v2', 'claim_generator_info', 'operating_system'], 'FICTITIOUS'];
        yield 'a claim field more' => [['claim.v2', 'claim_generator'], 'FICTITIOUS'];
        yield 'something gathered' => [['claim.v2', 'gathered_assertions', 0], ['url' => 'self#jumbf=x']];
        yield 'something redacted' => [['claim.v2', 'redacted_assertions', 0], 'self#jumbf=/c2pa/x/c2pa.assertions/y'];
        yield 'an assertion more' => [['assertions', 'stds.exif'], ['exif:Artist' => 'FICTITIOUS']];
        yield 'an assertion not listed in the claim' => [['claim.v2', 'created_assertions', 2, 'url'], 'self#jumbf=x'];
        yield 'an ingredient field more' => [[...$ingredient, 'dc:title'], 'FICTITIOUS.jpg'];
        yield 'another relationship' => [[...$ingredient, 'relationship'], 'componentOf'];
        yield 'another action' => [[...$action, 0, 'action'], 'c2pa.edited'];
        yield 'an action field more' => [[...$action, 0, 'description'], 'FICTITIOUS'];
        yield 'a parameter more' => [[...$action, 0, 'parameters', 'name'], 'FICTITIOUS'];
        yield 'two ingredients' => [[...$action, 0, 'parameters', 'ingredients', 1], ['url' => 'self#jumbf=x']];
        yield 'an action more' => [[...$action, 1], ['action' => 'c2pa.published']];
        yield 'a field more beside the actions' => [['assertions', 'c2pa.actions.v2', 'metadata'], ['x' => true]];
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

    /** @param list<string|int> $path */
    #[Test]
    #[DataProvider('changes')]
    public function ac4Item4TheFixedList(array $path, mixed $value): void
    {
        $signed = $this->sign($this->copy('jpg'), 'jpg', $this->signer('org'));
        self::assertNotNull($signed);
        $manifest = self::manifest($signed);
        self::assertTrue(c2pa_check_manifest_fixed($manifest, 'jpg'));
        self::assertTrue(c2pa_check_manifest_fixed($manifest, 'JPG'));
        self::assertFalse(c2pa_check_manifest_fixed($manifest, 'png'));
        self::assertFalse(c2pa_check_manifest_fixed(self::put($manifest, $path, $value), 'jpg'));
    }

    #[Test]
    public function ac4Item4AnAssertionMoreThatTheClaimListsIsRefused(): void
    {
        $signed = $this->sign($this->copy('jpg'), 'jpg', $this->signer('org'));
        self::assertNotNull($signed);
        $manifest = self::put(self::manifest($signed), ['assertions', 'stds.exif'], ['exif:Artist' => 'FICTITIOUS']);
        $url = 'self#jumbf=c2pa.assertions/stds.exif';
        $manifest = self::put($manifest, ['claim.v2', 'created_assertions', 3, 'url'], $url);
        self::assertFalse(c2pa_check_manifest_fixed($manifest, 'jpg'));
    }

    #[Test]
    public function ac4Item4AFileInWhichThePluginFindsSomethingIsRefused(): void
    {
        // not a cleaned copy: fixture B with its personal data, signed as it is
        $file = $this->folder . '/B.jpg';
        copy(self::IMAGES . '/B-exif-personal.jpg', $file);
        self::assertNull($this->sign($file, 'jpg', $this->signer('org')));
    }

    // --- AC4 item 5: the same parts and pixels ---

    #[Test]
    public function ac4Item5AnotherPartIsRefused(): void
    {
        $copy = $this->copy('png');
        // c2patool signs the copy with an sRGB chunk added: no finding, the same pixels
        $run = self::realAfter(static function (array $args): array {
            $bytes = (string) file_get_contents($args[1]);
            $chunk = pack('N', 1) . 'sRGB' . "\x00";
            $chunk .= pack('N', crc32('sRGB' . "\x00"));
            return self::instead($args, substr($bytes, 0, 33) . $chunk . substr($bytes, 33));
        });
        $hash = hash_file('sha256', $copy);
        self::assertNull($this->sign($copy, 'png', $this->signer('org'), $run));
        self::assertSame($hash, hash_file('sha256', $copy));
        self::assertSame([basename($copy)], $this->left());
    }

    #[Test]
    public function ac4Item5OtherPixelsAreRefused(): void
    {
        $copy = $this->copy('tif');
        // c2patool signs the copy with one byte of its uncompressed image data changed: the same parts
        $bytes = (string) file_get_contents($copy);
        $directory = unpack(str_starts_with($bytes, 'II') ? 'V' : 'N', substr($bytes, 4, 4));
        self::assertLessThan(1000, is_array($directory) ? $directory[1] : 0, 'the image data comes after');
        $middle = intdiv(strlen($bytes), 2);
        $bytes[$middle] = chr(ord($bytes[$middle]) ^ 0xFF);
        $run = self::realAfter(static fn (array $args): array => self::instead($args, $bytes));
        self::assertNull($this->sign($copy, 'tif', $this->signer('org'), $run));
        self::assertSame([basename($copy)], $this->left());
    }
}
