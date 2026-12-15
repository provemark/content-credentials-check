<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-028 step 3: the name of an earlier signer, from the leaf certificate
 * the verifier's evidence() gives for a manifest other than the active one.
 * Reports are shaped as the verifier's toArray() gives them; names are
 * fictitious.
 *
 * @phpstan-type Finding array{category: string, where: string, item: string}
 */
#[Group('SPEC-028')]
#[RunTestsInSeparateProcesses]
final class EarlierSignerTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    private const PERSON = ['organization' => 'Test Org', 'name' => 'Test Person (fictitious)'];

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/verification.php';
        require_once self::PLUGIN . '/include/privacy.php';
    }

    /** @return Finding */
    private static function f(string $category, string $where, string $item): array
    {
        return ['category' => $category, 'where' => $where, 'item' => $item];
    }

    /**
     * @param array<array-key, mixed> $signers
     * @return list<Finding>
     */
    private static function findings(array $signers, string ...$earlier): array
    {
        $manifests = ['urn:test:a' => ['title' => 'test-active.jpg', 'assertions' => [], 'label' => 'urn:test:a']];
        foreach ($earlier as $label) {
            $manifests[$label] = ['assertions' => [], 'label' => $label];
        }
        return c2pa_check_manifest_findings(['active_manifest' => 'urn:test:a', 'manifests' => $manifests], $signers);
    }

    /**
     * A self-signed certificate with this subject, as DER.
     *
     * @param array<string, string> $subject
     */
    private static function der(array $subject): string
    {
        // a configuration of its own: the system's would add default subject fields
        $config = tempnam(sys_get_temp_dir(), 'c2pa-test-cnf');
        self::assertNotFalse($config);
        file_put_contents($config, "[req]\ndistinguished_name = dn\nprompt = no\n[dn]\n");
        $options = ['digest_alg' => 'sha256', 'config' => $config];
        try {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            if (!$key instanceof \OpenSSLAsymmetricKey) {
                self::fail('no test key');
            }
            $csr = openssl_csr_new($subject, $key, $options); // takes the key by reference
            if (!$csr instanceof \OpenSSLCertificateSigningRequest || !$key instanceof \OpenSSLAsymmetricKey) {
                self::fail('no test request');
            }
            $cert = openssl_csr_sign($csr, null, $key, 1, $options);
        } finally {
            unlink($config);
        }
        if (!$cert instanceof \OpenSSLCertificate || !openssl_x509_export($cert, $pem) || !is_string($pem)) {
            self::fail('no test certificate');
        }
        return (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
    }

    /** @return list<Finding> the findings of a fixture through the real verifier */
    private static function fixture(string $file): array
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        $stream = fopen(self::IMAGES . '/' . $file, 'rb');
        self::assertIsResource($stream);
        try {
            return c2pa_check_verify_stream($stream)['manifest_findings'];
        } finally {
            fclose($stream);
        }
    }

    // --- AC1 ---

    #[Test]
    public function ac1AnEarlierSignerIsFound(): void
    {
        self::assertSame([
            self::f('earlier_signer', 'ingredient_manifest', 'signer.organization'),
            self::f('earlier_signer', 'ingredient_manifest', 'signer.name'),
        ], self::findings(['urn:test:b' => self::PERSON], 'urn:test:b'));
    }

    #[Test]
    public function ac1TwoEarlierSignersGiveEachItemOnce(): void
    {
        self::assertSame([
            self::f('earlier_signer', 'ingredient_manifest', 'signer.organization'),
            self::f('earlier_signer', 'ingredient_manifest', 'signer.name'),
        ], self::findings(['urn:test:b' => self::PERSON, 'urn:test:c' => self::PERSON], 'urn:test:b', 'urn:test:c'));
    }

    #[Test]
    public function ac1AnEmptyPartGivesNoItem(): void
    {
        self::assertSame(
            [self::f('earlier_signer', 'ingredient_manifest', 'signer.name')],
            self::findings(['urn:test:b' => ['organization' => '', 'name' => 'Test Person (fictitious)']], 'urn:test:b')
        );
        self::assertSame([], self::findings(['urn:test:b' => ['organization' => '', 'name' => '']], 'urn:test:b'));
    }

    #[Test]
    public function ac1ASignerOfAManifestNotInTheReportGivesNothing(): void
    {
        self::assertSame([], self::findings(['urn:test:x' => self::PERSON], 'urn:test:b'));
    }

    #[Test]
    public function ac1TheCertificateGivesTheOrganisationAndTheName(): void
    {
        $der = self::der(['O' => 'Test Org', 'CN' => 'Test Person (fictitious) - TEST']);

        self::assertSame(
            ['organization' => 'Test Org', 'name' => 'Test Person (fictitious) - TEST'],
            c2pa_check_signer_of($der)
        );
    }

    #[Test]
    public function ac1TheVerifierGivesTheEarlierSignerOfK(): void
    {
        $findings = self::fixture('K-signed-earlier-signer.jpg');

        self::assertContains(self::f('earlier_signer', 'ingredient_manifest', 'signer.organization'), $findings);
        self::assertContains(self::f('earlier_signer', 'ingredient_manifest', 'signer.name'), $findings);
        self::assertNotContains('manifest', array_column(
            array_filter($findings, static fn (array $f): bool => $f['category'] === 'earlier_signer'),
            'where'
        ));
    }

    // --- AC2 (amendment 2) ---

    #[Test]
    public function ac2TheActiveSignerIsNotAFinding(): void
    {
        self::assertSame([], self::findings(['urn:test:a' => self::PERSON]));
    }

    #[Test]
    public function ac2TheFixturesGiveWhatTheyGaveAndIAnEarlierSigner(): void
    {
        $files = ['C-signed.jpg', 'D-signed-personal.jpg', 'E-signed.tif', 'F-signed-expired.jpg',
            'G-signed-metadata.jpg', 'J-signed-people-places.jpg'];
        foreach ($files as $file) {
            self::assertNotContains('earlier_signer', array_column(self::fixture($file), 'category'), $file);
        }
        self::assertSame([
            self::f('embedded_image', 'manifest', 'ingredient.thumbnail'),
            self::f('file_name', 'ingredient_manifest', 'claim.title'),
            self::f('embedded_image', 'ingredient_manifest', 'claim.thumbnail'),
            self::f('earlier_signer', 'ingredient_manifest', 'signer.organization'),
            self::f('earlier_signer', 'ingredient_manifest', 'signer.name'),
        ], self::fixture('I-signed-ingredient.jpg'));
    }

    // --- AC6 ---

    #[Test]
    public function ac6ACertificateThatDoesNotParseGivesNoName(): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            foreach (['', 'not a certificate', "\x30\x03\x02\x01\x01"] as $der) {
                self::assertSame(['organization' => '', 'name' => ''], c2pa_check_signer_of($der));
            }
            // a NUL in its date: it parses, and PHP warns about the date
            $der = self::der(['O' => 'Test Org', 'CN' => 'Test Person (fictitious)']);
            $nul = preg_replace('/(\x17\x0d\d{6})\d(\d{5}Z)/', "$1\0$2", $der, 1, $count);
            self::assertSame(1, $count);
            self::assertSame(
                ['organization' => 'Test Org', 'name' => 'Test Person (fictitious)'],
                c2pa_check_signer_of((string) $nul)
            );
        } finally {
            restore_error_handler();
        }
    }

    #[Test]
    public function ac6ACertificateWithoutOrganisationOrNameGivesThemEmpty(): void
    {
        self::assertSame(['organization' => '', 'name' => ''], c2pa_check_signer_of(self::der(['C' => 'NL'])));
        self::assertSame(
            ['organization' => '', 'name' => 'Test Person (fictitious)'],
            c2pa_check_signer_of(self::der(['CN' => 'Test Person (fictitious)']))
        );
    }

    #[Test]
    public function ac6NamesAreCleanedAsTheActiveSignersName(): void
    {
        // the length limit of c2pa_check_clean_name() is tested in SPEC-016's tests: X.509 allows 64 here
        $der = self::der(['O' => " Test\u{202E} Org ", 'CN' => "Test\u{200B}Person (fictitious)\u{00A0}"]);

        self::assertSame(
            ['organization' => 'Test Org', 'name' => 'TestPerson (fictitious)'],
            c2pa_check_signer_of($der)
        );
    }

    #[Test]
    public function ac6EvidenceWithoutACertificateGivesNoSigner(): void
    {
        self::assertSame([], c2pa_check_signers(['urn:test:b' => 'not evidence', 'urn:test:c' => null, 3 => []]));
    }

    #[Test]
    public function ac6OddSignerShapesGiveNothingAndNoWarning(): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            self::assertSame([], self::findings(['urn:test:b' => 'Test Person'], 'urn:test:b'));
            $odd = ['organization' => 3, 'name' => ['x']];
            self::assertSame([], self::findings(['urn:test:b' => $odd], 'urn:test:b'));
            self::assertSame([], self::findings(['urn:test:b' => []], 'urn:test:b'));
        } finally {
            restore_error_handler();
        }
    }

    // --- AC7 ---

    #[Test]
    public function ac7TheRulesAreVersionSevenOrLater(): void
    {
        self::assertGreaterThanOrEqual(7, C2PA_CHECK_PRIVACY_RULES); // 8 since SPEC-031
    }

    // --- AC8 ---

    #[Test]
    public function ac8NoNameIsStoredInTheFindings(): void
    {
        $json = (string) json_encode(self::fixture('K-signed-earlier-signer.jpg'));

        self::assertStringNotContainsString('Test Person', $json);
        self::assertStringNotContainsString('fictitious', $json);
        self::assertStringNotContainsString('C2PA_ResourceSpace TEST', $json);
    }
}
