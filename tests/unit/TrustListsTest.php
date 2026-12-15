<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-035 AC1 to AC3, AC12: adding and removing trust lists, with
 * ResourceSpace's functions replaced by fakes and the real verifier. The
 * real page is tested by tests/integration/trust-lists.sh.
 */
#[Group('SPEC-035')]
#[RunTestsInSeparateProcesses]
final class TrustListsTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const CERTS = __DIR__ . '/../fixtures/certs/';
    private const NOW = 1797336000; // 2026-12-15 12:00:00 UTC

    private string $file = '';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/environment.php';
        require_once self::PLUGIN . '/include/trust.php';
        require_once self::PLUGIN . '/include/trust_data.php';
        FakeResourceSpace::reset('');
        FakeResourceSpace::$permissions = ['a'];
        self::assertTrue(c2pa_check_verifier(self::PLUGIN . '/vendor')['ok']);
        $this->file = (string) tempnam(sys_get_temp_dir(), 'c2pa-trust-test');
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    private static function root(): string
    {
        return (string) file_get_contents(self::CERTS . 'test-root-ca.pem');
    }

    /** The n-th certificate of a PEM file, as base64. */
    private static function der(string $file, int $n = 0): string
    {
        $pem = (string) file_get_contents(self::CERTS . $file);
        preg_match_all('/-----BEGIN CERTIFICATE-----(.+?)-----END/s', $pem, $m);
        return (string) preg_replace('/\s/', '', $m[1][$n] ?? '');
    }

    /** @param list<array{status: string, since?: string, der?: string}> $services */
    private static function lote(array $services = [['status' => 'trusted']], bool $numbered = true): string
    {
        $list = array_map(static fn (array $service): array => ['ServiceInformation' => [
            'ServiceDigitalIdentity' => [
                'X509Certificates' => [['val' => $service['der'] ?? self::der('test-root-ca.pem')]],
            ],
            'ServiceStatus' => 'http://c2pa.org/conformance/trust-list/' . $service['status'],
            'StatusStartingTime' => $service['since'] ?? '2020-01-01T00:00:00Z',
        ]], $services);
        return (string) json_encode(['LoTE' => [
            'ListAndSchemeInformation' => $numbered
                ? ['LoTESequenceNumber' => 7, 'ListIssueDateTime' => '2026-11-26T01:19:43Z'] : [],
            'TrustedEntitiesList' => [['TrustedEntityServices' => $list]],
        ]]);
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $file
     */
    private function post(string $content, array $post = [], array $file = [], bool $active = true): ?string
    {
        file_put_contents($this->file, $content);
        return c2pa_check_trust_post(
            $active,
            'POST',
            $post + ['action' => 'add', 'kind' => 'signers'],
            ['trust_list' => $file
                + ['error' => UPLOAD_ERR_OK, 'tmp_name' => $this->file, 'name' => 'secret-name.pem']],
            '3',
            static fn (string $path): bool => is_file($path)
        );
    }

    /** @return list<array{sql: string, parameters: array<int, mixed>, ...}> */
    private static function writes(): array
    {
        return array_values(array_filter(
            FakeResourceSpace::$queries,
            static fn (array $query): bool => !str_starts_with($query['sql'], 'SELECT')
        ));
    }

    // --- AC1 ---

    #[Test]
    public function ac1APemListIsRead(): void
    {
        $read = c2pa_check_trust_read(self::root(), 'signers');
        self::assertSame([
            'outcome' => 'ok', 'form' => 'pem', 'sha256' => hash('sha256', self::root()),
            'certificates' => 1, 'issued' => null, 'sequence' => null,
        ], $read);
    }

    #[Test]
    public function ac1AJsonListIsReadWithItsDateAndNumber(): void
    {
        $read = c2pa_check_trust_read(self::lote(), 'timestamps');
        self::assertSame(['ok', 'lote', 1, '2026-11-26T01:19:43Z', 7], [
            $read['outcome'], $read['form'], $read['certificates'], $read['issued'], $read['sequence'],
        ]);
        $read = c2pa_check_trust_read(self::lote([['status' => 'trusted']], false), 'signers');
        self::assertSame([null, null], [$read['issued'], $read['sequence']]);
        self::assertSame('ok', c2pa_check_trust_read("\u{FEFF}" . self::lote(), 'signers')['outcome']);
    }

    #[Test]
    public function ac1AnAuthorityThatIsNoLongerTrustedIsNotCounted(): void
    {
        $trusted = ['status' => 'trusted'];
        $other = ['status' => 'untrusted', 'der' => self::der('test-signer-chain.pem')];
        // untrusted from some time on: still used for what was signed before it
        self::assertSame(2, c2pa_check_trust_read(self::lote([$trusted, $other]), 'signers')['certificates']);
        $other['since'] = 'not a time';
        self::assertSame(1, c2pa_check_trust_read(self::lote([$trusted, $other]), 'signers')['certificates']);
        self::assertSame('certificate', c2pa_check_trust_read(self::lote([$other]), 'signers')['outcome']);
    }

    #[Test]
    public function ac1AListCountsForItsOwnUseOnly(): void
    {
        self::assertSame('manifest', c2pa_check_trust_set(self::root(), 'signers', 256)?->kind);
        self::assertSame('tsa', c2pa_check_trust_set(self::lote(), 'timestamps', 256)?->kind);
    }

    #[Test]
    public function ac1AListIsStoredAsItWasUploaded(): void
    {
        $content = "# a comment, not UTF-8: \xE9\r\n" . self::root();
        self::assertSame('added', $this->post($content, ['kind' => 'timestamps']));

        $writes = self::writes();
        self::assertCount(1, $writes);
        self::assertStringStartsWith('INSERT INTO c2pa_check_trust (', $writes[0]['sql']);
        $values = [];
        foreach (array_chunk($writes[0]['parameters'], 2) as [, $value]) {
            $values[] = $value;
        }
        self::assertSame(
            ['timestamps', 'pem', hash('sha256', $content), base64_encode($content), 1, null, null, 3],
            array_slice($values, 0, 8)
        );
        $at = is_string($values[8]) ? $values[8] : '';
        self::assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/', $at);
        self::assertStringNotContainsString('secret-name', (string) json_encode($values));
    }

    // --- AC2 ---

    /** @return array<string, array{string, string}> */
    public static function refused(): array
    {
        $root = self::root();
        $damaged = "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n";
        return [
            'empty' => ['', 'size'],
            'over 1 MB' => [$root . str_repeat('#', 1048577 - strlen($root)), 'size'],
            'a text' => ['hello', 'list'],
            'an empty JSON object' => ['{}', 'list'],
            'broken JSON' => ['{"LoTE": ', 'list'],
            'a certificate request' => ["-----BEGIN CERTIFICATE REQUEST-----\nAAAA\n-----END CERTIFICATE REQUEST-----",
                'list'],
            'a damaged certificate' => [$damaged, 'certificate'],
            'one good, one damaged' => [$root . $damaged, 'certificate'],
            'a JSON list of nothing' => ['{"LoTE": {"TrustedEntitiesList": []}}', 'certificate'],
            '257 certificates' => [str_repeat($root, 257), 'many'],
            'a private key' => [$root . "-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----\n", 'key'],
            'an EC private key' => ["-----BEGIN EC PRIVATE KEY-----\nAAAA\n" . $root, 'key'],
            'an encrypted private key' => ["-----BEGIN ENCRYPTED PRIVATE KEY-----\nAAAA\n", 'key'],
        ];
    }

    #[Test]
    #[DataProvider('refused')]
    public function ac2WhatIsRefusedIsNotStored(string $content, string $outcome): void
    {
        self::assertSame($outcome, $this->post($content));
        self::assertSame([], self::writes());
    }

    #[Test]
    public function ac2TheLimitsThemselvesAreAccepted(): void
    {
        self::assertSame('ok', c2pa_check_trust_read(str_repeat(self::root(), 256), 'signers')['outcome']);
        $full = self::root() . str_repeat('#', 1048576 - strlen(self::root()));
        self::assertSame('ok', c2pa_check_trust_read($full, 'signers')['outcome']);
    }

    #[Test]
    public function ac2AListThatIsThereIsNotAddedTwice(): void
    {
        FakeResourceSpace::$trustRows = [['ref' => 1]];
        self::assertSame('there', $this->post(self::root()));
        self::assertSame([], self::writes());
        $asked = FakeResourceSpace::$queries[0];
        self::assertStringContainsString('WHERE kind = ? AND sha256 = ?', $asked['sql']);
        self::assertSame(['s', 'signers', 's', hash('sha256', self::root())], $asked['parameters']);
    }

    #[Test]
    public function ac2AnUploadThatFailed(): void
    {
        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE, UPLOAD_ERR_NO_FILE] as $error) {
            self::assertSame('size', $this->post(self::root(), [], ['error' => $error]));
        }
        self::assertSame('failed', $this->post(self::root(), [], ['error' => UPLOAD_ERR_CANT_WRITE]));
        self::assertSame('failed', $this->post(self::root(), [], ['tmp_name' => ['a', 'b']]));
        self::assertSame('failed', $this->post(self::root(), [], ['tmp_name' => $this->file . '-none']));
        self::assertSame('failed', c2pa_check_trust_post(
            true,
            'POST',
            ['action' => 'add', 'kind' => 'signers'],
            ['trust_list' => ['error' => UPLOAD_ERR_OK, 'tmp_name' => self::CERTS . 'test-root-ca.pem']],
            '3'
        ), 'a file that was not uploaded');
        self::assertSame([], self::writes());
        FakeResourceSpace::$queryThrows = true;
        self::assertSame('failed', $this->post(self::root()));
    }

    // --- AC1: removing ---

    #[Test]
    public function ac1RemovingOne(): void
    {
        self::assertSame('removed', $this->post('', ['action' => 'remove', 'list' => '12']));
        self::assertSame('DELETE FROM c2pa_check_trust WHERE ref = ?', self::writes()[0]['sql']);
        self::assertSame(['i', 12], self::writes()[0]['parameters']);
        FakeResourceSpace::$queryThrows = true;
        self::assertSame('failed', $this->post('', ['action' => 'remove', 'list' => '12']));
    }

    // --- AC3 ---

    #[Test]
    public function ac3WhoMayNot(): void
    {
        foreach ([[], ['c2pa_review', 'c2pa_report'], ['A']] as $permissions) {
            FakeResourceSpace::$permissions = $permissions;
            self::assertNull($this->post(self::root()));
            self::assertNull($this->post('', ['action' => 'remove', 'list' => '12']));
        }
        FakeResourceSpace::$permissions = ['a'];
        self::assertNull($this->post(self::root(), [], [], false), 'the plugin is not active');
        foreach (
            [['action' => 'other'], ['kind' => 'cawg'], ['kind' => ['signers']],
            ['action' => 'remove'], ['action' => 'remove', 'list' => '0'], ['action' => 'remove', 'list' => '1 OR 1'],
            ['action' => 'remove', 'list' => ['1']]] as $post
        ) {
            self::assertNull($this->post(self::root(), $post), (string) json_encode($post));
        }
        $add = ['action' => 'add', 'kind' => 'signers'];
        $file = ['trust_list' => ['error' => UPLOAD_ERR_OK, 'tmp_name' => $this->file]];
        self::assertNull(c2pa_check_trust_post(true, 'GET', $add, $file, '3', is_file(...)));
        self::assertNull(c2pa_check_trust_post(true, 'POST', $add, $file, null, is_file(...)));
        self::assertNull(c2pa_check_trust_post(true, 'POST', $add, $file, '0', is_file(...)));
        self::assertSame([], FakeResourceSpace::$queries);
    }

    // --- the section on the setup page ---

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private static function row(array $change = []): array
    {
        return $change + ['ref' => '4', 'kind' => 'signers', 'form' => 'lote', 'sha256' => str_repeat('ab', 32),
            'certificates' => '23', 'issued' => '2026-11-26T01:19:43Z', 'sequence' => '7', 'added_by' => '3',
            'added_at' => '2026-12-01 10:00:00', 'fullname' => 'Test <b>Person</b>', 'username' => 'tester'];
    }

    /** @param list<array<string, mixed>>|null $rows */
    private static function section(?array $rows, mixed $outcome = null, string $language = 'en'): string
    {
        return c2pa_check_render_trust($rows, self::lang($language), '/rs/trust.php', '<token>', $outcome, self::NOW);
    }

    #[Test]
    public function ac1TheSectionShowsEachList(): void
    {
        $html = self::section([self::row(), self::row(['ref' => '5', 'kind' => 'timestamps', 'form' => 'pem',
            'issued' => null, 'sequence' => null, 'fullname' => null, 'username' => null])]);
        self::assertSame(2, substr_count($html, 'data-c2pa-trust="'));
        foreach (
            ['<h2>Trust lists</h2>', 'not that the picture is true.', 'For signers', 'JSON', '<td>23</td>',
            '2026-11-26 (7)', '2026-12-01 10:00:00', 'Test &lt;b&gt;Person&lt;/b&gt;', str_repeat('ab', 32),
            'For time-stamps', 'PEM', 'a removed user', 'name="list" value="4"', 'name="list" value="5"'] as $part
        ) {
            self::assertStringContainsString($part, $html);
        }
        self::assertStringNotContainsString('There is no trust list', $html);
        self::assertStringNotContainsString('tester', $html);
        self::assertStringContainsString('tester', self::section([self::row(['fullname' => ''])]));
        self::assertSame(3, substr_count($html, '<token>'), 'a token in each of the three forms');
        self::assertStringContainsString('enctype="multipart/form-data"', $html);
    }

    #[Test]
    public function ac1WithoutListsOrWhenTheyCannotBeRead(): void
    {
        self::assertStringContainsString('There is no trust list. Signers are not checked.', self::section([]));
        self::assertStringContainsString('name="trust_list"', self::section([]));
        $html = self::section(null);
        self::assertStringContainsString('The trust lists cannot be read.', $html);
        self::assertStringNotContainsString('There is no trust list', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    #[Test]
    public function ac12AnOldListIsSaidToBeOld(): void
    {
        $old = static fn (string $at): bool => str_contains(
            self::section([self::row(['added_at' => $at])]),
            'This list was added more than 90 days ago'
        );
        self::assertFalse($old('2026-12-01 10:00:00'));
        self::assertFalse($old('2026-09-16 12:00:00'), 'exactly 90 days');
        self::assertTrue($old('2026-09-16 11:59:59'));
        self::assertTrue($old('unreadable'), 'an age that is not known is not called young');
    }

    #[Test]
    public function ac2EveryOutcomeHasItsSentence(): void
    {
        $outcomes = ['added', 'removed', 'size', 'list', 'certificate', 'many', 'key', 'there', 'failed'];
        $said = [];
        foreach (['en', 'nl'] as $language) {
            foreach ($outcomes as $outcome) {
                $html = self::section([], $outcome, $language);
                $sentence = '/<p role="status" data-c2pa-trust-outcome="' . $outcome . '">(.+?)<\/p>/';
                self::assertSame(1, preg_match($sentence, $html, $m));
                self::assertStringNotContainsString('c2pa_check_', $m[1] ?? '');
                $said[] = $m[1] ?? '';
            }
            $html = strip_tags(self::section([self::row()], null, $language));
            self::assertStringNotContainsString('c2pa_check_trust_', $html);
        }
        self::assertCount(18, array_unique($said));
        foreach ([null, 'other', '<b>', ['added']] as $unknown) {
            self::assertStringNotContainsString('role="status"', self::section([], $unknown));
        }
    }

    #[Test]
    public function theListsAreReadWithoutTheirContent(): void
    {
        FakeResourceSpace::$trustRows = [self::row()];
        self::assertSame([self::row()], c2pa_check_trust_rows());
        self::assertStringNotContainsString('content', FakeResourceSpace::$queries[0]['sql']);
        FakeResourceSpace::$queryThrows = true;
        self::assertNull(c2pa_check_trust_rows());
    }
}
