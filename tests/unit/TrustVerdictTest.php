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
 * SPEC-035 AC4 to AC7, AC11, AC13: checking with the trust lists, through
 * the upload hook with the real verifier and ResourceSpace's functions
 * replaced by fakes. Cron and the page: tests/integration/trust-verdict.sh.
 */
#[Group('SPEC-035')]
#[RunTestsInSeparateProcesses]
final class TrustVerdictTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const FIXTURES = __DIR__ . '/../fixtures/';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        foreach (['environment', 'upload_hook', 'trust', 'trust_data', 'library_scan', 'setup_page'] as $file) {
            require_once self::PLUGIN . '/include/' . $file . '.php';
        }
        FakeResourceSpace::reset('');
        c2pa_check_verifier(self::PLUGIN . '/vendor');
    }

    /** @return array{kind: string, sha256: string, content: string} */
    private static function listOf(string $kind, string $certificate): array
    {
        $pem = (string) file_get_contents(self::FIXTURES . 'certs/' . $certificate . '.pem');
        return ['kind' => $kind, 'sha256' => hash('sha256', $pem), 'content' => base64_encode($pem)];
    }

    /**
     * The row that a check of $image stores.
     *
     * @param list<array<string, mixed>> $lists
     * @return array<string, mixed>
     */
    private static function check(string $image, array $lists): array
    {
        $extension = pathinfo($image, PATHINFO_EXTENSION);
        FakeResourceSpace::reset(self::FIXTURES . 'images/' . $image);
        FakeResourceSpace::$extension = $extension;
        FakeResourceSpace::$exiftool = false;
        FakeResourceSpace::$trustRows = $lists;
        return self::stored();
    }

    /** @return array<string, mixed> */
    private static function stored(): array
    {
        c2pa_check_upload_hook(42, static fn (): array => ['operational' => true, 'checks' => [
            ['id' => 'verifier', 'ok' => true, 'reason' => 'ok', 'value' => '0.13.0'],
        ]]);
        foreach (FakeResourceSpace::$queries as $query) {
            if (preg_match('/^REPLACE INTO c2pa_check_verification \((.+?)\)/', $query['sql'], $m) === 1) {
                $values = array_map(static fn (array $pair): mixed => $pair[1], array_chunk($query['parameters'], 2));
                return array_combine(explode(', ', $m[1]), $values);
            }
        }
        self::fail('nothing was stored');
    }

    // --- AC4, AC5, AC6, AC13 ---

    /** @return array<string, array{string, array<string, string>, string, string}> */
    public static function verdicts(): array
    {
        $root = ['signers' => 'test-root-ca'];
        $stamps = ['timestamps' => 'test-timestamp-root-ca'];
        $c = 'C-signed.jpg';
        $m = 'M-signed-expired-timestamp.jpg';
        return [
            'AC13 no list' => [$c, [], 'valid', ''],
            'AC4 its authority' => [$c, $root, 'trusted', 's'],
            'AC4 the same for time-stamps' => [$c, ['timestamps' => 'test-root-ca'], 'valid', 't'],
            'AC4 another authority' => [$c, ['signers' => 'test-m-root-ca'], 'valid', 's'],
            'AC5 changed' => ['E-signed-changed.tif', $root, 'invalid', 's'],
            'AC5 expired' => ['F-signed-expired.jpg', $root, 'expired', 's'],
            'AC6 no list' => [$m, [], 'expired', ''],
            'AC6 the signer only' => [$m, ['signers' => 'test-m-root-ca'], 'expired', 's'],
            'AC6 the time-stamp only' => [$m, $stamps, 'valid', 't'],
            'AC6 both' => [$m, $stamps + ['signers' => 'test-m-root-ca'], 'trusted', 's'],
            'AC6 both, the wrong way round' => [$m,
                ['signers' => 'test-timestamp-root-ca', 'timestamps' => 'test-m-root-ca'], 'expired', 's'],
            'no Content Credentials' => ['A-plain.jpg', $root, 'none', 's'],
        ];
    }

    /** @param array<string, string> $lists */
    #[Test]
    #[DataProvider('verdicts')]
    public function theVerdictWithLists(string $image, array $lists, string $status, string $start): void
    {
        $rows = [];
        foreach ($lists as $kind => $certificate) {
            $rows[] = self::listOf($kind, $certificate);
        }
        $row = self::check($image, $rows);
        self::assertSame($status, $row['status']);
        self::assertIsString($row['trust_lists']);
        $id = $start === '' ? '/\A\z/' : '/\A' . $start . '[0-9a-f]{64}\z/';
        self::assertMatchesRegularExpression($id, $row['trust_lists']);
        self::assertSame(
            str_starts_with($image, 'M-') ? ($lists['timestamps'] ?? '') === 'test-timestamp-root-ca' : false,
            $row['timestamp_status'] === 'trusted'
        );
    }

    #[Test]
    public function ac10TheVerdictWithoutListsIsKeptForATimeStamp(): void
    {
        $stamps = self::listOf('timestamps', 'test-timestamp-root-ca');
        $signer = self::listOf('signers', 'test-m-root-ca');
        $m = 'M-signed-expired-timestamp.jpg';
        self::assertSame('expired', self::check($m, [$stamps, $signer])['without_lists']);
        self::assertSame('expired', self::check($m, [$stamps])['without_lists']);
        self::assertNull(self::check($m, [$signer])['without_lists'], 'expired either way');
        self::assertNull(self::check($m, [])['without_lists']);
        $root = self::listOf('signers', 'test-root-ca');
        self::assertNull(self::check('C-signed.jpg', [$root])['without_lists'], 'no time-stamp');
        self::assertNull(self::check('not-there.jpg', [$root])['without_lists']);
    }

    /** @return array<string, array{string, list<array{string, string}>, bool}> */
    public static function originals(): array
    {
        $both = [['signers', 'test-m-root-ca'], ['timestamps', 'test-timestamp-root-ca']];
        return [
            'valid, no list' => ['C-signed.jpg', [], true],
            'trusted' => ['C-signed.jpg', [['signers', 'test-root-ca']], true],
            'trusted by its time-stamp only' => ['M-signed-expired-timestamp.jpg', $both, false],
            'expired' => ['M-signed-expired-timestamp.jpg', [], false],
            'changed' => ['E-signed-changed.tif', [['signers', 'test-root-ca']], false],
        ];
    }

    /** @param list<array{string, string}> $lists */
    #[Test]
    #[DataProvider('originals')]
    public function ac10WhatCanBeLinkedIsWhatIsPredicted(string $image, array $lists, bool $linked): void
    {
        require_once self::PLUGIN . '/include/sign.php';
        require_once self::PLUGIN . '/include/guard.php';
        $row = self::check($image, array_map(static fn (array $l): array => self::listOf($l[0], $l[1]), $lists));
        self::assertSame($linked, c2pa_check_original_link(self::FIXTURES . 'images/' . $image) !== null);
        $privacy = ['status' => 'done', 'findings' => '[]'];
        self::assertSame($linked, c2pa_check_link_prediction($row, $privacy) === 'linked');
    }

    #[Test]
    public function ac10AnOriginalThatIsInvalidWithTheListsIsNotLinked(): void
    {
        require_once self::PLUGIN . '/include/verification.php';
        self::assertTrue(c2pa_check_linkable_status('valid', null));
        self::assertTrue(c2pa_check_linkable_status('trusted', 'valid'));
        $not = [['invalid', 'valid'], ['trusted', 'expired'], ['expired', null], ['none', null], [null, null]];
        foreach ($not as $s) {
            self::assertFalse(c2pa_check_linkable_status($s[0], $s[1]), (string) json_encode($s));
        }
    }

    // --- AC8: the panel ---

    #[Test]
    public function ac8ThePanelTellsNotCheckedFromNotOnAList(): void
    {
        require_once self::PLUGIN . '/include/panel.php';
        $panel = static fn (string $status, ?string $lists, string $language = 'en'): string => c2pa_check_render_panel(
            ['status' => $status, 'failure_codes' => '[]', 'trust_lists' => $lists],
            self::lang($language),
            false
        );
        $unchecked = 'The signer is not checked against a trust list.';
        $unlisted = 'The signer is not on a trust list of this organisation; '
            . 'that does not mean that something is wrong.';
        foreach ([null, '', 't' . str_repeat('a', 64)] as $lists) {
            self::assertStringContainsString($unchecked, $panel('valid', $lists));
            self::assertStringNotContainsString($unlisted, $panel('valid', $lists));
        }
        $html = $panel('valid', 's' . str_repeat('a', 64));
        self::assertStringContainsString('has not changed since it was signed. ' . $unlisted, $html);
        self::assertStringNotContainsString($unchecked, $html);
        self::assertStringContainsString('De ondertekenaar staat niet op een vertrouwenslijst van deze organisatie; '
            . 'dat betekent niet dat er iets mis is.', $panel('valid', 's' . str_repeat('a', 64), 'nl'));
        self::assertStringContainsString(
            'the signer is on a trust list.',
            $panel('trusted', 's' . str_repeat('a', 64))
        );
        self::assertStringContainsString('data-c2pa-status="valid"', $html, 'the verdict itself is the same');
    }

    // --- which lists ---

    #[Test]
    public function ac7TheIdentityIsThatOfTheListsTogether(): void
    {
        $id = static fn (array ...$rows): ?string => c2pa_check_trust_settings(array_values($rows))['id'] ?? null;
        $a = self::listOf('signers', 'test-root-ca');
        $b = self::listOf('signers', 'test-m-root-ca');
        $c = self::listOf('timestamps', 'test-root-ca');
        self::assertSame('', $id());
        self::assertSame($id($a, $b), $id($b, $a), 'in whatever order');
        self::assertSame($id($a), $id($a, $a), 'twice is once');
        self::assertCount(5, array_unique([$id($a), $id($b), $id($c), $id($a, $b), $id($a, $c)]));
    }

    // --- AC11 ---

    /** @return array<string, array{array<string, mixed>}> */
    public static function damaged(): array
    {
        return [
            'another content' => [['content' => base64_encode('changed')]],
            'another certificate' => [['content' => self::listOf('signers', 'test-m-root-ca')['content']]],
            'not base64' => [['content' => '***']],
            'no content' => [['content' => null]],
            'another use' => [['kind' => 'cawg']],
            'no list any more' => [['content' => base64_encode('x'), 'sha256' => hash('sha256', 'x')]],
        ];
    }

    /** @param array<string, mixed> $change */
    #[Test]
    #[DataProvider('damaged')]
    public function ac11OneDamagedListAndNoneIsUsed(array $change): void
    {
        $damaged = $change + self::listOf('timestamps', 'test-timestamp-root-ca');
        $row = self::check('C-signed.jpg', [self::listOf('signers', 'test-root-ca'), $damaged]);
        self::assertSame(['valid', ''], [$row['status'], $row['trust_lists']]);
        self::assertSame(['settings' => null, 'id' => '', 'ok' => false], c2pa_check_trust_used());
    }

    #[Test]
    public function ac11ListsThatCannotBeReadDoNotStopTheCheck(): void
    {
        self::check('C-signed.jpg', [self::listOf('signers', 'test-root-ca')]);
        FakeResourceSpace::$queries = [];
        FakeResourceSpace::$queryThrowsFor = 'FROM c2pa_check_trust';
        $row = self::stored();
        self::assertSame(['valid', ''], [$row['status'], $row['trust_lists']]);
        self::assertFalse(c2pa_check_trust_used()['ok']);
    }

    #[Test]
    public function ac13WithoutListsNothingIsWrong(): void
    {
        self::assertSame(['settings' => null, 'id' => '', 'ok' => true], c2pa_check_trust_used());
    }

    #[Test]
    public function anErrorIsNotACheckWithLists(): void
    {
        $row = self::check('not-there.jpg', [self::listOf('signers', 'test-root-ca')]);
        self::assertSame(['error', null], [$row['status'], $row['trust_lists']]);
    }

    // --- AC7: checked again ---

    #[Test]
    public function ac7TheSelectionAndItsCount(): void
    {
        FakeResourceSpace::$resourceRows = [['ref' => '5', 'value' => '5'], ['ref' => '8', 'value' => '8']];
        self::assertSame([5, 8], c2pa_check_scan_trust_outdated(3, 100, 'sabc'));
        self::assertSame(5, c2pa_check_scan_trust_outdated_count('sabc'));
        self::assertCount(2, FakeResourceSpace::$queries);
        foreach (FakeResourceSpace::$queries as $query) {
            self::assertStringContainsString(
                "v.has_manifest = 1 AND IFNULL(v.trust_lists, '') <> ?",
                $query['sql']
            );
            self::assertContains('sabc', $query['parameters']);
        }
    }

    private static function cron(): void
    {
        c2pa_check_cron_scan(static fn (): array => ['operational' => true, 'checks' => [
            ['id' => 'verifier', 'ok' => true, 'reason' => 'ok', 'value' => '0.13.0'],
        ]]);
    }

    #[Test]
    public function ac7CronAsksForThemLastWithTheListsThereAre(): void
    {
        $lists = [self::listOf('signers', 'test-root-ca')];
        foreach ([[], $lists] as $rows) {
            FakeResourceSpace::reset('');
            FakeResourceSpace::$trustRows = $rows;
            self::cron();
            $last = end(FakeResourceSpace::$queries);
            self::assertIsArray($last);
            self::assertStringContainsString("IFNULL(v.trust_lists, '') <> ?", $last['sql']);
            self::assertContains(c2pa_check_trust_used()['id'], $last['parameters']);
        }
    }

    #[Test]
    public function ac11CronDoesNotAskWhileTheListsCannotBeUsed(): void
    {
        FakeResourceSpace::$trustRows = [['content' => '***'] + self::listOf('signers', 'test-root-ca')];
        self::cron();
        self::assertNotSame([], FakeResourceSpace::$queries);
        foreach (FakeResourceSpace::$queries as $query) {
            self::assertStringNotContainsString('trust_lists', $query['sql']);
        }
    }

    // --- the setup page ---

    /** @return array<string, string> */
    private static function lang(string $language): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    #[Test]
    public function ac7TheSetupPageSaysHowManyAreLeft(): void
    {
        $en = self::lang('en');
        $html = c2pa_check_render_scan_status(0, $en, '/rep', 0, 0, 1234);
        self::assertStringContainsString('<p data-c2pa-trust-outdated="1234">'
            . 'Still to be checked again with the current trust lists: 1234.</p>', $html);
        self::assertStringNotContainsString('trust', c2pa_check_render_scan_status(0, $en, '/rep', 0, 0, 0));
        self::assertStringNotContainsString('trust', c2pa_check_render_scan_status(0, $en, '/rep'));
        foreach (['en', 'nl'] as $language) {
            $html = c2pa_check_render_scan_status(0, self::lang($language), '/rep', 0, 0, null);
            self::assertStringContainsString('data-c2pa-trust-outdated="unknown"', $html);
            self::assertStringNotContainsString('c2pa_check_scan_', $html);
        }
        self::assertStringContainsString(
            'Nog opnieuw te controleren met de huidige vertrouwenslijsten: 3.',
            c2pa_check_render_scan_status(0, self::lang('nl'), '/rep', 0, 0, 3)
        );
    }

    #[Test]
    public function ac11TheSetupPageSaysThatTheyCannotBeUsed(): void
    {
        $html = static fn (string $language, bool $usable): string
            => c2pa_check_render_trust([], self::lang($language), '/t', '', null, 0, $usable);
        self::assertStringContainsString('The trust lists cannot be used. Files are checked without a list. '
            . 'Remove the lists and add them again.', $html('en', false));
        self::assertStringContainsString('De vertrouwenslijsten kunnen niet worden gebruikt.', $html('nl', false));
        self::assertStringNotContainsString('data-c2pa-trust-unusable', $html('en', true));
    }
}
