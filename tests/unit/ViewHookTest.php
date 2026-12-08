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
        FakeResourceSpace::$permissions = ['a'];

        $html = self::runHook();

        self::assertStringContainsString('data-c2pa-privacy="done"', $html);
        self::assertCount(2, FakeResourceSpace::$queries);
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
}
