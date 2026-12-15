<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-031 step 4 at unit level: the report and its CSV (AC6), and the
 * setup page without a usable key (AC7). What they count in ResourceSpace is
 * tested by tests/integration/link-report.sh.
 */
#[Group('SPEC-031')]
#[RunTestsInSeparateProcesses]
final class LinkReportTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IN_SCOPE = 'SELECT l.resource, l.kind, l.hash FROM c2pa_check_link l'
        . ' JOIN resource r ON r.ref = l.resource WHERE r.ref > 0 AND r.archive <> ?';
    private const GROUPS = 'SELECT kind, hash, COUNT(DISTINCT resource) n FROM (%s) s'
        . ' GROUP BY kind, hash HAVING n > 1';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/include/linkability.php';
        require_once self::PLUGIN . '/include/link_data.php';
        require_once self::PLUGIN . '/include/report.php';
        FakeResourceSpace::reset('');
        $GLOBALS['resource_deletion_state'] = 3;
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    private static function inScope(bool $collection): string
    {
        return self::IN_SCOPE
            . ($collection ? ' AND r.ref IN (SELECT resource FROM collection_resource WHERE collection = ?)' : '')
            . ' AND l.key_id = ?';
    }

    // --- AC6: what is read ---

    #[Test]
    public function ac6TheKindsEachResourceSharesInTheLibrary(): void
    {
        FakeResourceSpace::$selectRows = [
            ['resource' => '5', 'kinds' => 'serial_body signer_certificate'],
            ['resource' => '9', 'kinds' => 'serial_lens'],
        ];

        $shares = c2pa_check_link_scope_shares(null, 'abcd1234');

        self::assertSame([5 => ['serial_body', 'signer_certificate'], 9 => ['serial_lens']], $shares);
        self::assertCount(1, FakeResourceSpace::$queries);
        $in = self::inScope(false);
        self::assertSame(
            "SELECT s.resource, GROUP_CONCAT(DISTINCT s.kind ORDER BY s.kind SEPARATOR ' ') kinds FROM ($in) s"
                . ' JOIN (' . sprintf(self::GROUPS, $in) . ') g ON g.kind = s.kind AND g.hash = s.hash'
                . ' GROUP BY s.resource',
            FakeResourceSpace::$queries[0]['sql']
        );
        self::assertSame(
            ['i', 3, 's', 'abcd1234', 'i', 3, 's', 'abcd1234'],
            FakeResourceSpace::$queries[0]['parameters']
        );
    }

    #[Test]
    public function ac6OnlyWithinTheCollection(): void
    {
        FakeResourceSpace::$selectRows = [];

        self::assertSame([], c2pa_check_link_scope_shares(44, 'abcd1234'));
        self::assertStringContainsString(self::inScope(true), FakeResourceSpace::$queries[0]['sql']);
        self::assertSame(
            ['i', 3, 'i', 44, 's', 'abcd1234', 'i', 3, 'i', 44, 's', 'abcd1234'],
            FakeResourceSpace::$queries[0]['parameters']
        );
    }

    #[Test]
    public function ac6NoKindThatIsNotTheirs(): void
    {
        FakeResourceSpace::$selectRows = [
            ['resource' => '5', 'kinds' => 'serial_body other'],
            ['resource' => 'x', 'kinds' => 'serial_body'],
            ['resource' => '6', 'kinds' => null],
        ];

        self::assertSame([5 => ['serial_body']], c2pa_check_link_scope_shares(null, 'abcd1234'));
    }

    #[Test]
    public function ac6TheLargestGroupPerKind(): void
    {
        FakeResourceSpace::$selectRows = [
            ['what' => 'serial', 'largest' => '3'],
            ['what' => 'certificate', 'largest' => '2'],
        ];

        self::assertSame(['serial' => 3, 'certificate' => 2], c2pa_check_link_scope_largest(44, 'abcd1234'));
        $in = self::inScope(true);
        self::assertSame(
            "SELECT IF(kind = 'signer_certificate', 'certificate', 'serial') what, MAX(n) largest"
                . ' FROM (' . sprintf(self::GROUPS, $in) . ') g GROUP BY what',
            FakeResourceSpace::$queries[0]['sql']
        );
        self::assertSame(['i', 3, 'i', 44, 's', 'abcd1234'], FakeResourceSpace::$queries[0]['parameters']);
    }

    #[Test]
    public function ac6NoGroupsNoLargest(): void
    {
        FakeResourceSpace::$selectRows = [];
        self::assertSame(['serial' => 0, 'certificate' => 0], c2pa_check_link_scope_largest(null, 'abcd1234'));
    }

    #[Test]
    public function ac8AFailedQueryThrows(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'c2pa_check_link';
        $failed = 0;
        foreach (['c2pa_check_link_scope_shares', 'c2pa_check_link_scope_largest'] as $read) {
            try {
                $read(null, 'abcd1234');
            } catch (\Throwable) {
                $failed++;
            }
        }
        self::assertSame(2, $failed);
    }

    #[Test]
    public function ac6ABodyAndALensNumberCountOnce(): void
    {
        $summary = c2pa_check_link_scope_summary(
            [1 => ['serial_body', 'serial_lens'], 2 => ['serial_body'], 3 => ['serial_lens', 'signer_certificate'],
                4 => ['signer_certificate']],
            ['serial' => 2, 'certificate' => 2]
        );

        self::assertSame(
            ['serial' => ['resources' => 3, 'largest' => 2], 'certificate' => ['resources' => 2, 'largest' => 2]],
            $summary
        );
    }

    // --- AC6: the page ---

    #[Test]
    public function ac6TheCollectionsNumbers(): void
    {
        $html = c2pa_check_render_link_report(
            ['serial' => ['resources' => 3, 'largest' => 3], 'certificate' => ['resources' => 0, 'largest' => 0]],
            true,
            self::lang()
        );

        self::assertSame(
            '<div class="c2pa-check-report-same" data-c2pa-same-report="ok">'
                . '<h2>Shared serial numbers and certificates</h2>'
                . '<p>Resources that share a serial number or a signer certificate with another resource'
                . ' in this collection.</p>'
                . '<table class="InfoTable"><tr><th></th><th>Resources</th><th>Largest group</th></tr>'
                . '<tr><th>Serial number of camera or lens</th><td data-count="same-serial">3</td>'
                . '<td data-count="same-serial-largest">3</td></tr>'
                . '<tr><th>Signer certificate</th><td data-count="same-certificate">0</td>'
                . '<td data-count="same-certificate-largest">0</td></tr>'
                . '</table></div>',
            $html
        );
    }

    #[Test]
    public function ac6TheLibrarysNumbers(): void
    {
        $html = c2pa_check_render_link_report(
            ['serial' => ['resources' => 7, 'largest' => 4], 'certificate' => ['resources' => 2, 'largest' => 2]],
            false,
            self::lang()
        );

        self::assertStringContainsString('with another resource in the library.</p>', $html);
        self::assertStringContainsString(
            '<td data-count="same-serial">7</td><td data-count="same-serial-largest">4</td>',
            $html
        );
    }

    #[Test]
    public function ac8NotReadable(): void
    {
        self::assertSame(
            '<div class="c2pa-check-report-same" data-c2pa-same-report="unreadable">'
                . '<h2>Shared serial numbers and certificates</h2>'
                . '<p>Which resources share a serial number or certificate could not be read.</p></div>',
            c2pa_check_render_link_report(null, true, self::lang())
        );
    }

    #[Test]
    public function ac9TheReportInDutch(): void
    {
        $html = c2pa_check_render_link_report(
            ['serial' => ['resources' => 3, 'largest' => 3], 'certificate' => ['resources' => 2, 'largest' => 2]],
            true,
            self::lang('nl')
        );

        self::assertStringContainsString('<h2>Gedeelde serienummers en certificaten</h2>', $html);
        self::assertStringContainsString(
            'Bestanden die een serienummer of het certificaat van een ondertekenaar delen met een ander bestand'
                . ' in deze collectie.',
            $html
        );
        self::assertStringContainsString('<th>Bestanden</th><th>Grootste groep</th>', $html);
        self::assertStringContainsString('<th>Serienummer van camera of lens</th>', $html);
        self::assertStringContainsString('<th>Certificaat van een ondertekenaar</th>', $html);
        self::assertStringContainsString(
            'in de bibliotheek.',
            c2pa_check_render_link_report(
                ['serial' => ['resources' => 0, 'largest' => 0], 'certificate' => ['resources' => 0, 'largest' => 0]],
                false,
                self::lang('nl')
            )
        );
        self::assertStringContainsString(
            'Welke bestanden een serienummer of certificaat delen, kon niet worden gelezen.',
            c2pa_check_render_link_report(null, false, self::lang('nl'))
        );
    }

    // --- AC6: the CSV ---

    /** @return array{ref: int, verdict: string, places: array<string, list<string>>, map: bool, checked_at: string} */
    private static function item(int $ref): array
    {
        return ['ref' => $ref, 'verdict' => 'valid', 'places' => [], 'map' => false,
            'checked_at' => '2026-12-15 10:00:00'];
    }

    #[Test]
    public function ac6TheCsvHasAColumnWithTheKinds(): void
    {
        $shares = [5 => ['serial_body', 'signer_certificate']];

        self::assertSame(
            "resource,verdict,personal_data,map_position_copied,checked_at,level,reviewed_at,shares\r\n",
            c2pa_check_report_csv_header($shares)
        );
        self::assertSame(
            "5,valid,,no,2026-12-15 10:00:00,,,serial_body signer_certificate\r\n",
            c2pa_check_report_csv_line(self::item(5), $shares)
        );
        self::assertSame("6,valid,,no,2026-12-15 10:00:00,,,\r\n", c2pa_check_report_csv_line(self::item(6), $shares));
        self::assertSame("6,valid,,no,2026-12-15 10:00:00,,,\r\n", c2pa_check_report_csv_line(self::item(6), []));
    }

    #[Test]
    public function ac7WithoutAKeyTheCsvIsAsBefore(): void
    {
        self::assertSame(
            "resource,verdict,personal_data,map_position_copied,checked_at,level,reviewed_at\r\n",
            c2pa_check_report_csv_header(null)
        );
        self::assertSame("5,valid,,no,2026-12-15 10:00:00,,\r\n", c2pa_check_report_csv_line(self::item(5), null));
    }

    #[Test]
    public function ac6TheWholeCsvWithTheKinds(): void
    {
        $rows = [
            ['ref' => 5, 'status' => 'invalid', 'pstatus' => 'done', 'findings' => '[]', 'geo_lat' => null,
                'geo_long' => null, 'verified_at' => '2026-12-15 10:00:00'],
        ];
        $out = fopen('php://memory', 'w+');
        self::assertNotFalse($out);

        self::assertTrue(c2pa_check_report_csv_write(
            static fn (int $after): array => $after === 0 ? $rows : [],
            10,
            $out,
            'general',
            null,
            'all',
            [5 => ['serial_lens']]
        ));
        rewind($out);
        $csv = (string) stream_get_contents($out);

        self::assertStringStartsWith(
            "resource,verdict,personal_data,map_position_copied,checked_at,level,reviewed_at,shares\r\n",
            $csv
        );
        self::assertStringEndsWith(",serial_lens\r\n", $csv);
    }

    // --- AC7: the setup page ---

    #[Test]
    public function ac7TheSetupPageSaysComparingIsOff(): void
    {
        self::assertSame(
            '<p data-c2pa-same-off>Comparing serial numbers and certificates across files is off:'
                . ' ResourceSpace has no secret key of its own ($scramble_key is empty or still the default).'
                . ' Set one in ResourceSpace&#039;s configuration file to turn it on.</p>',
            c2pa_check_render_link_setup(false, self::lang())
        );
        self::assertStringContainsString(
            'Het vergelijken van serienummers en certificaten tussen bestanden staat uit:',
            c2pa_check_render_link_setup(false, self::lang('nl'))
        );
    }

    #[Test]
    public function ac7WithAUsableKeyTheSetupPageSaysNothing(): void
    {
        self::assertSame('', c2pa_check_render_link_setup(true, self::lang()));
    }
}
