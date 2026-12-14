<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-029 AC2: whether signing works, from the paths in include/config.php,
 * checked in order; the setup page's state. Test signers are made here with
 * the openssl command, their names marked; the measurement is
 * docs/measurements/2026-12-14-signing-a-copy.md.
 *
 * @phpstan-type State array{ok: bool, reason: string, version: ?string, organization: ?string,
 *     name: ?string, until: ?string, alg: ?string}
 */
#[Group('SPEC-029')]
#[RunTestsInSeparateProcesses]
final class SigningStateTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const CLAIM_SIGNING = '1.3.6.1.4.1.62558.2.1';

    private string $work;
    private string $web;
    private string $temp;

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/sign.php';
        $this->work = sys_get_temp_dir() . '/c2pa-sign-test-' . bin2hex(random_bytes(6));
        $this->web = $this->work . '/web';
        $this->temp = $this->work . '/temp';
        foreach ([$this->work, $this->web, $this->temp, $this->work . '/keys'] as $dir) {
            mkdir($dir, 0700, true);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->work));
    }

    private static function openssl(string $workDir, string ...$args): void
    {
        $command = 'openssl ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        exec('cd ' . escapeshellarg($workDir) . ' && ' . $command, $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }

    /**
     * A test CA and signer in keys/; the key is 0600.
     *
     * @param list<string> $leaf extensions of the signer's certificate
     * @param array{string, string}|null $dates not before, not after
     * @return array{key: string, chain: string}
     */
    private function signer(
        string $name,
        array $leaf = ['extendedKeyUsage=1.3.6.1.4.1.62558.2.1,emailProtection'],
        string $key = 'EC:P-256',
        ?array $dates = null,
        bool $digitalSignature = true,
        string $organization = 'C2PA_ResourceSpace TEST',
    ): array {
        $dir = $this->work . '/keys';
        $base = ['basicConstraints=critical,CA:FALSE', 'subjectKeyIdentifier=hash',
            'authorityKeyIdentifier=keyid:always'];
        if ($digitalSignature) {
            $base[] = 'keyUsage=critical,digitalSignature';
        }
        $config = "[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nO=%s\nCN=%s\n"
            . "[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n"
            . "subjectKeyIdentifier=hash\n[leaf]\n" . implode("\n", [...$base, ...$leaf]) . "\n";
        file_put_contents("$dir/$name-ca.cnf", sprintf($config, 'C2PA_ResourceSpace TEST', 'TEST CA - not trusted'));
        file_put_contents("$dir/$name.cnf", sprintf($config, $organization, "TEST $name - not trusted"));
        $p256 = ['-algorithm', 'EC', '-pkeyopt', 'ec_paramgen_curve:P-256'];
        self::openssl($dir, 'genpkey', ...[...$p256, '-out', "$name-ca.key"]);
        [$kind, $parameter] = explode(':', $key . ':');
        $options = match ($kind) {
            'EC' => ['-algorithm', 'EC', '-pkeyopt', "ec_paramgen_curve:$parameter"],
            'RSA' => ['-algorithm', 'RSA', '-pkeyopt', "rsa_keygen_bits:$parameter"],
            default => ['-algorithm', $kind],
        };
        self::openssl($dir, 'genpkey', ...[...$options, '-out', "$name.key"]);
        self::openssl(
            $dir,
            'req',
            '-new',
            '-x509',
            '-key',
            "$name-ca.key",
            '-config',
            "$name-ca.cnf",
            '-extensions',
            'ca',
            '-days',
            '30',
            '-sha256',
            '-out',
            "$name-ca.pem"
        );
        self::openssl($dir, 'req', '-new', '-utf8', '-key', "$name.key", '-config', "$name.cnf", '-out', "$name.csr");
        if ($dates === null) {
            self::openssl(
                $dir,
                'x509',
                '-req',
                '-in',
                "$name.csr",
                '-CA',
                "$name-ca.pem",
                '-CAkey',
                "$name-ca.key",
                '-CAcreateserial',
                '-extfile',
                "$name.cnf",
                '-extensions',
                'leaf',
                '-days',
                '2',
                '-sha256',
                '-out',
                "$name.pem"
            );
        } else {
            // x509 -not_before needs OpenSSL 3.4; "ca -startdate" also works with 3.0 (PHP 8.3's image)
            file_put_contents("$dir/$name-db.txt", '');
            file_put_contents("$dir/$name-ca-sign.cnf", "[ca]\ndefault_ca=test\n[test]\n"
                . "database=$name-db.txt\nnew_certs_dir=.\nserial=$name-serial.txt\ndefault_md=sha256\n"
                . "policy=any\nunique_subject=no\n[any]\norganizationName=optional\ncommonName=optional\n");
            file_put_contents("$dir/$name-serial.txt", "01\n");
            self::openssl(
                $dir,
                'ca',
                '-batch',
                '-notext',
                '-utf8',
                '-preserveDN',
                '-config',
                "$name-ca-sign.cnf",
                '-cert',
                "$name-ca.pem",
                '-keyfile',
                "$name-ca.key",
                '-in',
                "$name.csr",
                '-extfile',
                "$name.cnf",
                '-extensions',
                'leaf',
                '-startdate',
                $dates[0],
                '-enddate',
                $dates[1],
                '-out',
                "$name.pem"
            );
        }
        $chain = file_get_contents("$dir/$name.pem") . file_get_contents("$dir/$name-ca.pem");
        file_put_contents("$dir/$name-chain.pem", $chain);
        chmod("$dir/$name.key", 0600);
        return ['key' => "$dir/$name.key", 'chain' => "$dir/$name-chain.pem"];
    }

    /** @return Closure(list<string>, int): array{status: string, exit: int|null, output: string} */
    private static function version(string $output, string $status = 'ok'): Closure
    {
        return static function (array $args, int $seconds) use ($output, $status): array {
            if ($args[1] === '--version') {
                return ['status' => $status, 'exit' => $status === 'ok' ? 0 : null, 'output' => $output];
            }
            return ['status' => 'ok', 'exit' => 0, 'output' => '']; // signs nothing
        };
    }

    /**
     * @param array{key: string, chain: string}|null $signer
     * @return State
     */
    private function state(?array $signer, ?Closure $run = null, string $tool = '/usr/local/bin/c2patool'): array
    {
        $config = $signer === null ? ['tool' => null, 'chain' => null, 'key' => null]
            : ['tool' => $tool, 'chain' => $signer['chain'], 'key' => $signer['key']];
        return c2pa_check_signing_state($config, $this->web, $this->temp, $run ?? self::version('c2patool 0.29.0'));
    }

    /** the real c2patool on the host, as the check runs it */
    private static function host(): string
    {
        $path = trim((string) shell_exec('command -v c2patool'));
        self::assertNotSame('', $path, 'c2patool is required on PATH');
        return $path;
    }

    // --- the configuration ---

    #[Test]
    public function ac2NothingSetIsNotConfigured(): void
    {
        self::assertSame(['tool' => null, 'chain' => null, 'key' => null], c2pa_check_signing_config([]));
        $state = $this->state(null);
        self::assertFalse($state['ok']);
        self::assertSame('not_configured', $state['reason']);
    }

    #[Test]
    public function ac2ThePathsAreReadFromTheGlobals(): void
    {
        self::assertSame(
            ['tool' => '/a/c2patool', 'chain' => '/b/chain.pem', 'key' => '/c/x.key'],
            c2pa_check_signing_config([
                'c2pa_check_c2patool' => '/a/c2patool', 'c2pa_check_sign_chain' => '/b/chain.pem',
                'c2pa_check_sign_key' => '/c/x.key',
            ])
        );
        self::assertSame(
            ['tool' => null, 'chain' => null, 'key' => null],
            c2pa_check_signing_config(['c2pa_check_c2patool' => '', 'c2pa_check_sign_chain' => ['x'],
                'c2pa_check_sign_key' => 7])
        );
    }

    #[Test]
    public function ac2SomePathsMissingIsIncomplete(): void
    {
        $state = c2pa_check_signing_state(
            ['tool' => '/usr/bin/c2patool', 'chain' => null, 'key' => null],
            $this->web,
            $this->temp,
            self::version('c2patool 0.29.0')
        );
        self::assertSame('incomplete', $state['reason']);
    }

    // --- item 1: c2patool ---

    /** @return iterable<string, array{string, string, string}> */
    public static function tools(): iterable
    {
        yield 'no answer' => ['', 'failed', 'tool_not_working'];
        yield 'too slow' => ['', 'timeout', 'tool_timed_out'];
        yield 'not a version' => ['something else 1.2', 'ok', 'tool_not_working'];
        yield 'older than measured' => ['c2patool 0.28.9', 'ok', 'tool_too_old'];
        yield 'the GitHub build for Linux' => ['c2patool 0.27.23', 'ok', 'tool_too_old'];
    }

    #[Test]
    #[DataProvider('tools')]
    public function ac2Item1TheTool(string $output, string $status, string $reason): void
    {
        $state = $this->state($this->signer('org'), self::version($output, $status));
        self::assertFalse($state['ok']);
        self::assertSame($reason, $state['reason']);
        self::assertNull($state['version']);
    }

    #[Test]
    public function ac2Item1TheVersionIsKept(): void
    {
        $versions = ['c2patool 0.29.0' => '0.29.0', "c2patool 0.30.2\n" => '0.30.2', 'c2patool 1.0.0' => '1.0.0'];
        foreach ($versions as $out => $v) {
            self::assertSame($v, $this->state($this->signer('org'), self::version($out))['version']);
        }
    }

    #[Test]
    public function ac2Item1TheToolIsCheckedFirst(): void
    {
        $expired = $this->signer('old', dates: ['20250101000000Z', '20250201000000Z']);
        self::assertSame('tool_not_working', $this->state($expired, self::version('', 'failed'))['reason']);
    }

    // --- item 2: the chain and its dates ---

    #[Test]
    public function ac2Item2AChainThatCannotBeRead(): void
    {
        file_put_contents($this->work . '/keys/garbage.pem', 'not a certificate');
        $signer = $this->signer('org');
        foreach ([$this->work . '/keys/missing.pem', $this->work . '/keys/garbage.pem', $signer['key']] as $chain) {
            $state = $this->state(['chain' => $chain, 'key' => $signer['key']]);
            self::assertSame('chain_unreadable', $state['reason'], $chain);
        }
    }

    #[Test]
    public function ac2Item2TheDates(): void
    {
        self::assertSame(
            'certificate_expired',
            $this->state($this->signer('old', dates: ['20250101000000Z', '20250201000000Z']))['reason']
        );
        self::assertSame(
            'certificate_not_yet_valid',
            $this->state($this->signer('new', dates: ['20300101000000Z', '20300201000000Z']))['reason']
        );
    }

    // --- item 3: what the certificate is for ---

    /** @return iterable<string, array{list<string>, bool}> */
    public static function purposes(): iterable
    {
        yield 'c2pa-kp-claimSigning' => [['extendedKeyUsage=' . self::CLAIM_SIGNING], true];
        yield 'emailProtection' => [['extendedKeyUsage=emailProtection'], true];
        yield 'documentSigning' => [['extendedKeyUsage=1.3.6.1.5.5.7.3.36'], true];
        yield 'claimSigning and emailProtection' => [
            ['extendedKeyUsage=' . self::CLAIM_SIGNING . ',emailProtection'],
            true,
        ];
        yield 'claimSigning and serverAuth' => [['extendedKeyUsage=' . self::CLAIM_SIGNING . ',serverAuth'], true];
        yield 'no EKU' => [[], false];
        yield 'serverAuth only' => [['extendedKeyUsage=serverAuth'], false];
        yield 'anyExtendedKeyUsage' => [['extendedKeyUsage=anyExtendedKeyUsage,emailProtection'], false];
        yield 'timeStamping only' => [['extendedKeyUsage=timeStamping'], false];
        yield 'timeStamping and emailProtection' => [['extendedKeyUsage=timeStamping,emailProtection'], false];
        yield 'OCSPSigning' => [['extendedKeyUsage=OCSPSigning'], false];
    }

    /** @param list<string> $leaf */
    #[Test]
    #[DataProvider('purposes')]
    public function ac2Item3TheExtendedKeyUsage(array $leaf, bool $accepted): void
    {
        $reason = $this->state($this->signer('org', $leaf))['reason'];
        if ($accepted) {
            self::assertNotSame('certificate_purpose', $reason);
        } else {
            self::assertSame('certificate_purpose', $reason);
        }
    }

    #[Test]
    public function ac2Item3WithoutDigitalSignatureOrAsACa(): void
    {
        self::assertSame('certificate_purpose', $this->state($this->signer('org', digitalSignature: false))['reason']);
        $ca = $this->signer('ca', ['extendedKeyUsage=emailProtection']);
        // the CA's own certificate first in the chain
        file_put_contents($this->work . '/keys/ca-first.pem', file_get_contents($this->work . '/keys/ca-ca.pem'));
        self::assertSame(
            'certificate_purpose',
            $this->state(['chain' => $this->work . '/keys/ca-first.pem', 'key' => $ca['key']])['reason']
        );
    }

    #[Test]
    public function ac2Item3ACaCertificateWithEverythingElseIsRefused(): void
    {
        $parsed = ['extensions' => ['keyUsage' => 'Digital Signature', 'basicConstraints' => 'CA:TRUE',
            'extendedKeyUsage' => 'E-mail Protection, 1.3.6.1.4.1.62558.2.1']];
        self::assertFalse(c2pa_check_signing_purpose($parsed));
        $parsed['extensions']['basicConstraints'] = 'CA:FALSE';
        self::assertTrue(c2pa_check_signing_purpose($parsed));
    }

    // --- item 4: the key's place ---

    #[Test]
    public function ac2Item4AKeyInTheWebFolder(): void
    {
        $signer = $this->signer('org');
        mkdir($this->web . '/filestore');
        copy($signer['key'], $this->web . '/filestore/org.key');
        chmod($this->web . '/filestore/org.key', 0600);
        foreach ([$this->web . '/filestore/org.key', $this->work . '/web/filestore/../filestore/org.key'] as $key) {
            self::assertSame('key_in_web_folder', $this->state(['chain' => $signer['chain'], 'key' => $key])['reason']);
        }
        symlink($this->web . '/filestore/org.key', $this->work . '/keys/link.key');
        self::assertSame(
            'key_in_web_folder',
            $this->state(['chain' => $signer['chain'], 'key' => $this->work . '/keys/link.key'])['reason']
        );
    }

    #[Test]
    public function ac2Item4AKeyEveryoneCanRead(): void
    {
        $signer = $this->signer('org');
        chmod($signer['key'], 0644);
        self::assertSame('key_readable_by_all', $this->state($signer)['reason']);
    }

    #[Test]
    public function ac2Item4AKeyThatCannotBeRead(): void
    {
        $signer = $this->signer('org');
        self::assertSame(
            'key_unreadable',
            $this->state(['chain' => $signer['chain'], 'key' => $this->work . '/keys/missing.key'])['reason']
        );
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can read a file without read permission');
        }
        chmod($signer['key'], 0000);
        self::assertSame('key_unreadable', $this->state($signer)['reason']);
    }

    // --- item 5: the key type, and a test signature ---

    /** @return iterable<string, array{string, string|null}> */
    public static function keyTypes(): iterable
    {
        yield 'EC P-256' => ['EC:P-256', 'es256'];
        yield 'EC P-384' => ['EC:P-384', 'es384'];
        yield 'EC P-521' => ['EC:P-521', 'es512'];
        yield 'Ed25519' => ['ED25519', 'ed25519'];
        yield 'RSA 2048' => ['RSA:2048', 'ps256'];
        yield 'RSA 1024' => ['RSA:1024', null];
        yield 'EC secp256k1' => ['EC:secp256k1', null];
    }

    #[Test]
    #[DataProvider('keyTypes')]
    public function ac2Item5TheAlgorithmFollowsTheKeyType(string $key, ?string $alg): void
    {
        $signer = $this->signer('org', key: $key);
        $chain = (string) file_get_contents($signer['chain']);
        self::assertSame($alg, c2pa_check_signing_alg($chain));
        if ($alg === null) {
            self::assertSame('key_type', $this->state($signer)['reason']);
        }
    }

    #[Test]
    public function ac2Item5ATestSignatureThatGivesNothingFails(): void
    {
        $state = $this->state($this->signer('org'));
        self::assertFalse($state['ok']);
        self::assertSame('test_signature', $state['reason']);
        self::assertSame([], array_values(array_diff((array) scandir($this->temp), ['.', '..'])));
    }

    #[Test]
    public function ac2SigningWorksWithTheRealTool(): void
    {
        $tool = self::host();
        foreach (['EC:P-256' => 'es256', 'ED25519' => 'ed25519', 'RSA:2048' => 'ps256'] as $key => $alg) {
            $name = strtolower(str_replace(':', '', $key));
            $state = c2pa_check_signing_state(
                ['tool' => $tool] + $this->signer($name, key: $key),
                $this->web,
                $this->temp
            );
            self::assertTrue($state['ok'], $key . ': ' . $state['reason']);
            self::assertSame('ok', $state['reason']);
            self::assertSame($alg, $state['alg']);
            self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) $state['version']);
            self::assertSame('C2PA_ResourceSpace TEST', $state['organization']);
            self::assertSame("TEST $name - not trusted", $state['name']);
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $state['until']);
        }
        self::assertSame([], array_values(array_diff((array) scandir($this->temp), ['.', '..'])));
    }

    #[Test]
    public function ac2AKeyOfAnotherCertificateFailsTheTestSignature(): void
    {
        $tool = self::host();
        $org = $this->signer('org');
        $other = $this->signer('other');
        $state = c2pa_check_signing_state(
            ['tool' => $tool, 'chain' => $org['chain'], 'key' => $other['key']],
            $this->web,
            $this->temp
        );
        self::assertSame('test_signature', $state['reason']);
        self::assertSame([], array_values(array_diff((array) scandir($this->temp), ['.', '..'])));
    }

    #[Test]
    public function ac2ATestSignatureByAnotherCertificateFails(): void
    {
        // a valid file, but signed by fixture C's test signer, not the configured one
        $signed = __DIR__ . '/../fixtures/images/C-signed.jpg';
        $run = static function (array $args, int $seconds) use ($signed): array {
            if ($args[1] === '--version') {
                return ['status' => 'ok', 'exit' => 0, 'output' => 'c2patool 0.29.0'];
            }
            $out = $args[(int) array_search('-o', $args, true) + 1] ?? '';
            copy($signed, is_string($out) ? $out : '');
            return ['status' => 'ok', 'exit' => 0, 'output' => ''];
        };
        self::assertSame('test_signature', $this->state($this->signer('org'), $run)['reason']);
    }

    #[Test]
    public function ac2TheStateHoldsNoPathAndNothingOfTheKey(): void
    {
        $tool = self::host();
        $signer = $this->signer('org');
        $states = [
            c2pa_check_signing_state(['tool' => $tool] + $signer, $this->web, $this->temp),
            $this->state(['chain' => $signer['chain'], 'key' => $this->work . '/keys/missing.key']),
        ];
        $key = (string) file_get_contents($signer['key']);
        $body = trim((string) preg_replace('/-----[A-Z ]+-----/', '', $key));
        foreach ($states as $state) {
            $text = (string) json_encode($state);
            self::assertStringNotContainsString($this->work, $text);
            self::assertStringNotContainsString('/keys/', $text);
            self::assertStringNotContainsString('PRIVATE', $text);
            self::assertStringNotContainsString(substr($body, 0, 20), $text);
        }
    }

    #[Test]
    public function ac2TheNamesAreCleaned(): void
    {
        $signer = $this->signer('org', organization: "C2PA_ResourceSpace\u{202E} TEST");
        $state = c2pa_check_signing_state(['tool' => self::host()] + $signer, $this->web, $this->temp);
        self::assertSame('C2PA_ResourceSpace TEST', $state['organization']);
    }

    #[Test]
    public function theGeneratorVersionIsThePluginsVersion(): void
    {
        $yaml = (string) file_get_contents(self::PLUGIN . '/c2pa_check.yaml');
        self::assertSame(1, preg_match('/^version:\s*(\S+)$/m', $yaml, $m));
        self::assertSame(['name' => 'c2pa_check', 'version' => $m[1] ?? ''], C2PA_CHECK_GENERATOR);
    }
}
