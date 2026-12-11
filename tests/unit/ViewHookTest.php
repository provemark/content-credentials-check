<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-004: the custompanels hook on the resource page, with ResourceSpace's
 * functions replaced by fakes. The real page is tested by
 * tests/integration/view-panel.sh.
 */
#[Group('SPEC-004')]
#[RunTestsInSeparateProcesses]
final class ViewHookTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/view.php';
        FakeResourceSpace::reset('');
        $lang = [];
        require self::PLUGIN . '/languages/en.php';
        $GLOBALS['lang'] = $lang;
        $GLOBALS['ref'] = '38';
        $GLOBALS['k'] = '';
    }

    /** @return array<string, string|null> */
    private static function validRow(): array
    {
        return [
            'status' => 'valid',
            'format' => 'jpeg',
            'failure_codes' => '[{"code":"signingCredential.untrusted","url":"u"}]',
            'error' => null,
            'file_sha256' => str_repeat('cd', 32),
            'verifier_version' => '0.12.1',
            'verified_at' => '2026-12-08 11:04:47',
        ];
    }

    private static function runHook(): string
    {
        ob_start();
        try {
            $result = HookC2pa_checkViewCustompanels();
        } finally {
            $html = (string) ob_get_clean();
        }
        self::assertFalse($result, 'returns false so further panels render');
        return $html;
    }

    #[Test]
    public function ac1PrintsThePanelForTheStoredRow(): void
    {
        FakeResourceSpace::$selectRows = [self::validRow()];

        $html = self::runHook();

        self::assertStringContainsString('data-c2pa-status="valid"', $html);
        self::assertCount(1, FakeResourceSpace::$queries);
        $query = FakeResourceSpace::$queries[0];
        $select = '/^SELECT .+ FROM c2pa_check_verification WHERE resource = \?$/';
        self::assertMatchesRegularExpression($select, $query['sql']);
        self::assertSame(['i', 38], $query['parameters']);
        self::assertStringNotContainsString('data-c2pa-admin', $html);
    }

    #[Test]
    public function ac3NoRowIsNotChecked(): void
    {
        self::assertStringContainsString('data-c2pa-status="not-checked"', self::runHook());
    }

    #[Test]
    public function ac4AdministratorGetsTheDetails(): void
    {
        FakeResourceSpace::$selectRows = [self::validRow()];
        FakeResourceSpace::$permissions = ['a'];

        self::assertStringContainsString('data-c2pa-admin', self::runHook());
    }

    #[Test]
    public function ac5ShareLinkPrintsNothingAndReadsNothing(): void
    {
        FakeResourceSpace::$selectRows = [self::validRow()];
        $GLOBALS['k'] = 'abcdef1234';

        self::assertSame('', self::runHook());
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function aDatabaseFailurePrintsNothingAndRestoresTheMode(): void
    {
        FakeResourceSpace::$queryThrows = true;
        $GLOBALS['use_error_exception'] = 'before';

        self::assertSame('', self::runHook());
        self::assertSame('before', $GLOBALS['use_error_exception']);
        self::assertTrue(FakeResourceSpace::$queries[0]['exceptionMode'], 'query errors throw instead of exit()');
    }

    #[Test]
    public function ac9ShowingNeedsNoVerifierAndNoEnvironmentCheck(): void
    {
        FakeResourceSpace::$selectRows = [self::validRow()];

        self::runHook();

        self::assertFalse(function_exists('c2pa_check_environment'));
        self::assertFalse(class_exists('Provemark\\C2paVerifier\\Verifier\\Verifier', false));
    }

    #[Test]
    public function ac8OnlyOneSelectAndNoWrite(): void
    {
        FakeResourceSpace::$selectRows = [self::validRow()];

        self::runHook();

        self::assertCount(1, FakeResourceSpace::$queries);
        self::assertStringStartsWith('SELECT ', FakeResourceSpace::$queries[0]['sql']);
    }

    // --- SPEC-003 AC9: personal data, administrators only ---

    #[Test]
    public function spec003AdministratorGetsThePrivacyPart(): void
    {
        FakeResourceSpace::$selectRows = [self::validRow()];
        FakeResourceSpace::$privacyRows = [[
            'status' => 'done',
            'findings' => '[{"category":"location","where":"manifest","item":"stds.exif/exif:GPSLatitude"}]',
        ]];
        FakeResourceSpace::$resourceRows = [['geo_lat' => null, 'geo_long' => null, 'file_extension' => 'jpg']];
        FakeResourceSpace::$permissions = ['a'];

        $html = self::runHook();

        self::assertStringContainsString('data-c2pa-privacy="done"', $html);
        self::assertCount(4, FakeResourceSpace::$queries, 'verdict, privacy, (SPEC-005) resource, (SPEC-022) mark');
        self::assertCount(1, FakeResourceSpace::$valueQueries, 'SPEC-005 AC9: the writable field count');
        $query = FakeResourceSpace::$queries[1];
        $select = '/^SELECT .+ FROM c2pa_check_privacy WHERE resource = \?$/';
        self::assertMatchesRegularExpression($select, $query['sql']);
        self::assertSame(['i', 38], $query['parameters']);
    }

    #[Test]
    public function spec003UserGetsNoPrivacyPartAndNoPrivacyQuery(): void
    {
        FakeResourceSpace::$selectRows = [self::validRow()];
        FakeResourceSpace::$privacyRows = [['status' => 'done', 'findings' => '[]']];

        $html = self::runHook();

        self::assertStringNotContainsString('data-c2pa-privacy', $html);
        self::assertCount(1, FakeResourceSpace::$queries);
    }

    // --- SPEC-005 AC7, AC8: map position, administrators only ---

    /** @return list<array<string, string|null>> */
    private static function dPrivacy(): array
    {
        return [[
            'status' => 'done',
            'findings' => '[{"category":"location","where":"file","item":"GPS:GPSLatitude"}]',
        ]];
    }

    #[Test]
    public function spec005AdministratorGetsTheMapWarning(): void
    {
        FakeResourceSpace::$selectRows = [self::validRow()];
        FakeResourceSpace::$privacyRows = self::dPrivacy();
        FakeResourceSpace::$resourceRows = [['geo_lat' => '52.4', 'geo_long' => '3.6', 'file_extension' => 'jpg']];
        FakeResourceSpace::$permissions = ['a'];

        $html = self::runHook();

        self::assertStringContainsString('data-c2pa-map-warning', $html);
        $resource = array_values(array_filter(
            FakeResourceSpace::$queries,
            static fn (array $q): bool => preg_match('/\bFROM resource\b/', $q['sql']) === 1
        ));
        self::assertCount(1, $resource);
        $select = '/^SELECT geo_lat, geo_long, file_extension FROM resource WHERE ref = \?$/';
        self::assertMatchesRegularExpression($select, $resource[0]['sql']);
        self::assertSame(['i', 38], $resource[0]['parameters']);
    }

    #[Test]
    public function spec005Ac8AFailingResourceQueryLeavesThePanelWithoutTheWarning(): void
    {
        FakeResourceSpace::$selectRows = [self::validRow()];
        FakeResourceSpace::$privacyRows = self::dPrivacy();
        FakeResourceSpace::$queryThrowsFor = 'FROM resource ';
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['use_error_exception'] = 'before';

        $html = self::runHook();

        self::assertStringContainsString('data-c2pa-status="valid"', $html);
        self::assertStringContainsString('data-c2pa-privacy="done"', $html);
        self::assertStringNotContainsString('data-c2pa-map-warning', $html);
        self::assertSame('before', $GLOBALS['use_error_exception']);
    }

    #[Test]
    public function spec005UserCausesNoResourceQuery(): void
    {
        FakeResourceSpace::$selectRows = [self::validRow()];
        FakeResourceSpace::$resourceRows = [['geo_lat' => '52.4', 'geo_long' => '3.6', 'file_extension' => 'jpg']];

        self::assertStringNotContainsString('data-c2pa-map-warning', self::runHook());
        self::assertCount(1, FakeResourceSpace::$queries);
    }

    // --- SPEC-005 AC9, AC10: the short line about downloads ---

    private static function stripSettings(): void
    {
        $GLOBALS['exiftool_write'] = false;
        $GLOBALS['exiftool_write_option'] = false;
        $GLOBALS['force_exiftool_write_metadata'] = false;
        $GLOBALS['exiftool_remove_existing'] = true;
        $GLOBALS['exiftool_no_process'] = [];
        $GLOBALS['baseurl_short'] = '/rs/';
    }

    #[Test]
    public function spec005Ac9AdministratorWithACauseGetsTheLine(): void
    {
        self::stripSettings();
        FakeResourceSpace::$selectRows = [self::validRow()];
        FakeResourceSpace::$resourceRows = [['geo_lat' => null, 'geo_long' => null, 'file_extension' => 'jpg']];
        FakeResourceSpace::$permissions = ['a'];

        $html = self::runHook();

        self::assertStringContainsString('data-c2pa-download-line="can-break"', $html);
        self::assertStringContainsString('href="/rs/plugins/c2pa_check/pages/setup.php"', $html);
        self::assertCount(1, FakeResourceSpace::$valueQueries);
        self::assertTrue(FakeResourceSpace::$valueQueries[0]['exceptionMode'], 'query errors throw instead of exit()');
    }

    #[Test]
    public function spec005Ac9DefaultsGiveNoLine(): void
    {
        // ResourceSpace's defaults; no writable mapped field (as measured, SPEC-005 AC1)
        $GLOBALS['exiftool_write'] = true;
        $GLOBALS['exiftool_write_option'] = false;
        $GLOBALS['force_exiftool_write_metadata'] = false;
        $GLOBALS['exiftool_remove_existing'] = false;
        $GLOBALS['exiftool_no_process'] = [];
        FakeResourceSpace::$selectRows = [self::validRow()];
        FakeResourceSpace::$resourceRows = [['geo_lat' => null, 'geo_long' => null, 'file_extension' => 'jpg']];
        FakeResourceSpace::$writableFields = '0';
        FakeResourceSpace::$permissions = ['a'];

        self::assertStringNotContainsString('data-c2pa-download-line', self::runHook());
        self::assertCount(1, FakeResourceSpace::$valueQueries, 'the count was read');
    }

    #[Test]
    public function spec005Ac9OtherVerdictsCauseNoFieldCount(): void
    {
        self::stripSettings();
        FakeResourceSpace::$selectRows = [['status' => 'invalid'] + self::validRow()];
        FakeResourceSpace::$permissions = ['a'];

        self::assertStringNotContainsString('data-c2pa-download-line', self::runHook());
        self::assertSame([], FakeResourceSpace::$valueQueries);
    }

    #[Test]
    public function spec005Ac9AFailingFieldCountSaysSoAndThePanelStays(): void
    {
        self::stripSettings();
        FakeResourceSpace::$selectRows = [self::validRow()];
        FakeResourceSpace::$resourceRows = [['geo_lat' => null, 'geo_long' => null, 'file_extension' => 'jpg']];
        FakeResourceSpace::$queryThrowsFor = 'resource_type_field';
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['use_error_exception'] = 'before';

        $html = self::runHook();

        self::assertStringContainsString('data-c2pa-status="valid"', $html);
        self::assertStringContainsString('data-c2pa-download-line="unknown"', $html);
        self::assertSame('before', $GLOBALS['use_error_exception']);
    }

    #[Test]
    public function spec005Ac9NoResourceRowSaysSo(): void
    {
        self::stripSettings();
        FakeResourceSpace::$selectRows = [self::validRow()];
        FakeResourceSpace::$queryThrowsFor = 'FROM resource ';
        FakeResourceSpace::$permissions = ['a'];

        self::assertStringContainsString('data-c2pa-download-line="unknown"', self::runHook());
    }

    #[Test]
    public function spec005Ac10UserGetsNoLineAndNoFieldCount(): void
    {
        self::stripSettings();
        FakeResourceSpace::$selectRows = [self::validRow()];

        self::assertStringNotContainsString('data-c2pa-download-line', self::runHook());
        self::assertSame([], FakeResourceSpace::$valueQueries);
        self::assertCount(1, FakeResourceSpace::$queries);
    }

    #[Test]
    public function spec005Ac10ShareLinkGetsNothing(): void
    {
        self::stripSettings();
        FakeResourceSpace::$selectRows = [self::validRow()];
        FakeResourceSpace::$permissions = ['a'];
        $GLOBALS['k'] = 'abcdef1234';

        self::assertSame('', self::runHook());
        self::assertSame([], FakeResourceSpace::$valueQueries);
    }
}
