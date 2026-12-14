<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-030 step 4 at unit level: which download gets the linked copy (AC2),
 * which falls back to SPEC-029's signed copy, and that a failed linked copy
 * is not replaced (AC5). The downloads themselves are tested by
 * tests/integration/link-download.sh. Runs the c2patool, ExifTool and
 * ImageMagick at hand; test signers are made here, marked TEST.
 */
#[Group('SPEC-030')]
final class LinkDownloadTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    private string $work = '';
    private string $folder = '';
    /** @var array<string, mixed> */
    private array $globals = [];

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/clean.php';
        require_once self::PLUGIN . '/include/sign.php';
        require_once self::PLUGIN . '/include/guard.php';
        $this->work = sys_get_temp_dir() . '/c2pa-linkdl-work.' . bin2hex(random_bytes(6));
        $this->folder = sys_get_temp_dir() . '/c2pa-linkdl-temp.' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->work, 0700) && mkdir($this->folder, 0700));
        foreach (['c2pa_check_guard', 'c2pa_check_link'] as $name) {
            if (array_key_exists($name, $GLOBALS)) {
                $this->globals[$name] = $GLOBALS[$name];
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (['c2pa_check_guard', 'c2pa_check_link'] as $name) {
            unset($GLOBALS[$name]);
            if (array_key_exists($name, $this->globals)) {
                $GLOBALS[$name] = $this->globals[$name];
            }
        }
        exec('rm -rf ' . escapeshellarg($this->work) . ' ' . escapeshellarg($this->folder));
    }

    /** @return array{tool: string, chain: string, key: string} */
    private function signer(): array
    {
        $dir = $this->work;
        if (!is_file("$dir/org-chain.pem")) {
            file_put_contents("$dir/org.cnf", "[req]\ndistinguished_name=dn\nprompt=no\n[dn]\n"
                . "O=C2PA_ResourceSpace TEST\nCN=TEST org - not trusted\n"
                . "[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n"
                . "subjectKeyIdentifier=hash\n[leaf]\nbasicConstraints=critical,CA:FALSE\n"
                . "keyUsage=critical,digitalSignature\nextendedKeyUsage=1.3.6.1.4.1.62558.2.1,emailProtection\n"
                . "subjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n");
            $p256 = '-algorithm EC -pkeyopt ec_paramgen_curve:P-256';
            foreach (
                [
                    "genpkey $p256 -out ca.key",
                    'req -new -x509 -key ca.key -config org.cnf -extensions ca -days 30 -out ca.pem',
                    "genpkey $p256 -out org.key",
                    'req -new -key org.key -config org.cnf -out org.csr',
                    'x509 -req -in org.csr -CA ca.pem -CAkey ca.key -CAcreateserial -extfile org.cnf'
                        . ' -extensions leaf -days 2 -out org.pem',
                ] as $command
            ) {
                exec('cd ' . escapeshellarg($dir) . " && openssl $command 2>&1", $output, $status);
                self::assertSame(0, $status, implode("\n", $output));
            }
            file_put_contents("$dir/org-chain.pem", file_get_contents("$dir/org.pem")
                . file_get_contents("$dir/ca.pem"));
            chmod("$dir/org.key", 0600);
        }
        $tool = trim((string) shell_exec('command -v c2patool'));
        self::assertNotSame('', $tool, 'c2patool is required on PATH');
        return ['tool' => $tool, 'chain' => "$dir/org-chain.pem", 'key' => "$dir/org.key"];
    }

    /** @return array{0: string, 1: string} a fixture in the work folder, and its cleaned copy */
    private function original(string $name): array
    {
        $original = $this->work . '/' . $name;
        copy(self::IMAGES . '/' . $name, $original);
        $copy = c2pa_check_clean_copy(
            $original,
            pathinfo($name, PATHINFO_EXTENSION),
            $this->folder,
            escapeshellarg('exiftool'),
            escapeshellarg('identify')
        );
        self::assertNotNull($copy);
        return [$original, $copy];
    }

    /** @param (Closure(list<string>, int): array{status: string, exit: int|null, output: string})|null $run */
    private function sign(string $copy, ?string $original, ?Closure $run = null): ?string
    {
        return c2pa_check_sign_download(
            $copy,
            pathinfo($copy, PATHINFO_EXTENSION),
            $original,
            $this->folder,
            $this->signer(),
            escapeshellarg('exiftool'),
            escapeshellarg('identify'),
            $run
        );
    }

    private static function manifests(string $path): int
    {
        $stream = fopen($path, 'rb');
        self::assertNotFalse($stream);
        $report = (new \Provemark\C2paVerifier\Verifier\Verifier())->verify($stream);
        fclose($stream);
        $crJson = json_decode($report->toCrJson(), true);
        self::assertIsArray($crJson);
        self::assertIsArray($crJson['manifests'] ?? null);
        return count($crJson['manifests']);
    }

    /** @return list<string> the names in the temporary folder, sorted */
    private function left(): array
    {
        $names = array_values(array_diff((array) scandir($this->folder), ['.', '..']));
        sort($names);
        return array_map('strval', $names);
    }

    /** @return iterable<string, array{mixed, mixed, bool}> */
    public static function settings(): iterable
    {
        yield 'clean and sign, linked' => ['clean_sign', 'on', true];
        yield 'clean and sign, not linked' => ['clean_sign', 'off', false];
        yield 'clean and sign, never set' => ['clean_sign', null, false];
        yield 'clean and sign, something else' => ['clean_sign', 'On', false];
        yield 'clean, linked stored' => ['clean', 'on', false];
        yield 'block, linked stored' => ['block', 'on', false];
        yield 'off, linked stored' => [null, 'on', false];
    }

    #[Test]
    #[DataProvider('settings')]
    public function ac2OnlyCleanAndSignWithTheLinkOnLinks(mixed $guard, mixed $link, bool $links): void
    {
        unset($GLOBALS['c2pa_check_guard'], $GLOBALS['c2pa_check_link']);
        if ($guard !== null) {
            $GLOBALS['c2pa_check_guard'] = $guard;
        }
        if ($link !== null) {
            $GLOBALS['c2pa_check_link'] = $link;
        }
        self::assertSame($links, c2pa_check_guard_links());
    }

    #[Test]
    public function ac2WithAnOriginalThatCanBeLinkedTheCopyIsLinked(): void
    {
        [$original, $copy] = $this->original('D-signed-personal.jpg');
        $hash = hash_file('sha256', $original);
        $signed = $this->sign($copy, $original);
        self::assertIsString($signed);
        self::assertSame(2, self::manifests($signed));
        self::assertSame($hash, hash_file('sha256', $original));
        self::assertSame([basename($copy), basename($signed)], $this->left());
    }

    #[Test]
    public function ac2WithoutTheLinkTheCopyIsSignedAsSpec029Says(): void
    {
        [, $copy] = $this->original('D-signed-personal.jpg');
        $signed = $this->sign($copy, null);
        self::assertIsString($signed);
        self::assertSame(1, self::manifests($signed));
    }

    /** @return iterable<string, array{string}> */
    public static function unlinkable(): iterable
    {
        yield 'expired' => ['F-signed-expired.jpg'];
        yield 'changed' => ['E-signed-changed.tif'];
        yield 'no Content Credentials' => ['A-plain.jpg'];
        yield 'an action text stays' => ['K-signed-earlier-signer.jpg'];
    }

    #[Test]
    #[DataProvider('unlinkable')]
    public function ac2AnOriginalThatCannotBeLinkedGetsSpec029sCopy(string $name): void
    {
        [$original, $copy] = $this->original($name);
        $signed = $this->sign($copy, $original);
        self::assertIsString($signed);
        self::assertSame(1, self::manifests($signed));
        self::assertSame([basename($copy), basename($signed)], $this->left(), 'nothing else is left');
    }

    #[Test]
    public function ac5AFailedLinkedCopyIsNotReplacedByAnUnlinkedOne(): void
    {
        [$original, $copy] = $this->original('D-signed-personal.jpg');
        $calls = [];
        $run = static function (array $args) use (&$calls): array {
            $calls[] = in_array('-p', $args, true) ? 'linked' : 'unlinked';
            return ['status' => 'failed', 'exit' => 1, 'output' => ''];
        };
        self::assertNull($this->sign($copy, $original, $run));
        self::assertSame(['linked'], $calls);
        self::assertSame([basename($copy)], $this->left());
    }
}
