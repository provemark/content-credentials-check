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
 * SPEC-031 step 3 at unit level: the line on the panel (AC4) and the search
 * "!c2pasame:<ref>" (AC5). What they find in ResourceSpace is tested by
 * tests/integration/link-same.sh.
 */
#[Group('SPEC-031')]
#[RunTestsInSeparateProcesses]
final class LinkSameTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    // a test value, as pages/setup.php writes one: 64 characters
    private const SCRAMBLE = 'TEST-ONLY-scramble-key-0123456789abcdef0123456789abcdef0123456789';
    private const SEARCH = '/pages/search.php';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/all.php';
        require_once self::PLUGIN . '/include/linkability.php';
        require_once self::PLUGIN . '/include/link_data.php';
        require_once self::PLUGIN . '/include/search.php';
        FakeResourceSpace::reset('');
        FakeResourceSpace::$permissions = ['a'];
        unset($GLOBALS['k'], $GLOBALS['c2pa_check_profile']);
        $GLOBALS['scramble_key'] = self::SCRAMBLE;
    }

    /** @return array<string, string> */
    private static function lang(string $language = 'en'): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    private static function keyId(): string
    {
        $key = c2pa_check_link_key(self::SCRAMBLE);
        self::assertNotNull($key);
        return $key['id'];
    }

    private static function search(mixed $search): \PreparedStatementQuery
    {
        $query = HookC2pa_checkAllAddspecialsearch(
            $search,
            new \PreparedStatementQuery('r.ref, ? chosen', ['s', 'select']),
            new \PreparedStatementQuery(' JOIN j ON j.x = ? ', ['s', 'join']),
            new \PreparedStatementQuery('archive IN (?) OR x', ['i', 0]),
        );
        self::assertNotNull($query);
        return $query;
    }

    private static function assertFindsNothing(\PreparedStatementQuery $query): void
    {
        self::assertStringContainsString(' WHERE r.ref > 0 AND 1 = 0 ', $query->sql);
        self::assertStringNotContainsString('c2pa_check_', $query->sql);
        self::assertSame(['s', 'select', 's', 'join', 'i', 0], $query->parameters);
    }

    /**
     * @param array{serial: int, certificate: int, organizations: list<string>} $shared
     * @param array<string, string>|null $lang
     */
    private static function render(array $shared, ?array $lang = null, int $ref = 12): string
    {
        return c2pa_check_render_link_shared($ref, $shared, $lang ?? self::lang(), self::SEARCH);
    }

    // --- AC5: the search ---

    #[Test]
    public function ac5FindsTheOthersWithTheSameFingerprintUnderThisKey(): void
    {
        $query = self::search('!c2pasame:12');

        self::assertStringContainsString(
            "TRIM(IFNULL(r.file_extension, '')) <> '' AND r.ref IN (SELECT o.resource FROM c2pa_check_link m"
                . ' JOIN c2pa_check_link o ON o.kind = m.kind AND o.hash = m.hash AND o.key_id = m.key_id'
                . ' WHERE m.resource = ? AND m.key_id = ? AND o.resource <> m.resource)',
            $query->sql
        );
        // ResourceSpace's filter, with the rights of the user, comes after it
        self::assertStringContainsString(') AND (archive IN (?) OR x)', $query->sql);
        self::assertSame(['s', 'select', 's', 'join', 'i', 12, 's', self::keyId(), 'i', 0], $query->parameters);
    }

    #[Test]
    public function ac5WithAFurtherWord(): void
    {
        self::assertSame(
            ['i', 345, 's', self::keyId()],
            array_slice(self::search('!c2pasame:345, test')->parameters, 4, -2)
        );
    }

    /** @return array<string, array{string}> */
    public static function notAReference(): array
    {
        return [
            'nothing' => ['!c2pasame:'],
            'no colon' => ['!c2pasame12'],
            'a word' => ['!c2pasame:abc'],
            'zero' => ['!c2pasame:0'],
            'negative' => ['!c2pasame:-12'],
            'a fraction' => ['!c2pasame:1.5'],
            'a number and more' => ['!c2pasame:12abc'],
            'a leading zero' => ['!c2pasame:012'],
            'too long' => ['!c2pasame:12345678901'],
            'SQL' => ["!c2pasame:1' OR '1'='1"],
        ];
    }

    #[Test]
    #[DataProvider('notAReference')]
    public function ac5NotAReferenceFindsNothing(string $search): void
    {
        self::assertFindsNothing(self::search($search));
        self::assertNull(c2pa_check_search_title($search, self::lang()));
    }

    #[Test]
    public function ac5OnlyForAnAdministrator(): void
    {
        FakeResourceSpace::$permissions = [];
        self::assertFindsNothing(self::search('!c2pasame:12'));
    }

    #[Test]
    public function ac5NotThroughAShareLink(): void
    {
        $GLOBALS['k'] = 'abcdef1234';
        self::assertFindsNothing(self::search('!c2pasame:12'));
    }

    #[Test]
    public function ac7WithoutAUsableKeyItFindsNothing(): void
    {
        foreach (['abcdef123', '', null] as $scramble) {
            $GLOBALS['scramble_key'] = $scramble;
            self::assertFindsNothing(self::search('!c2pasame:12'));
        }
        unset($GLOBALS['scramble_key']);
        self::assertFindsNothing(self::search('!c2pasame:12'));
    }

    #[Test]
    public function ac5UnreadableTableFindsNothing(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'c2pa_check_link';
        self::assertFindsNothing(self::search('!c2pasame:12'));
    }

    #[Test]
    public function ac5TheTitle(): void
    {
        self::assertSame(
            'Resources that share a serial number or certificate with resource 12',
            c2pa_check_search_title('!c2pasame:12', self::lang())
        );
        self::assertSame(
            'Bestanden die een serienummer of certificaat delen met bestand 12',
            c2pa_check_search_title('!c2pasame:12 test', self::lang('nl'))
        );
    }

    // --- AC4: what the panel reads ---

    #[Test]
    public function ac4CountsTheOthersPerKindUnderThisKey(): void
    {
        FakeResourceSpace::$selectRows = [
            ['what' => 'serial', 'shared' => '2', 'organization' => null],
            ['what' => 'certificate', 'shared' => '1', 'organization' => 'TEST Org'],
        ];

        $shared = c2pa_check_link_shared(12, 'abcd1234');

        self::assertSame(['serial' => 2, 'certificate' => 1, 'organizations' => ['TEST Org']], $shared);
        self::assertCount(2, FakeResourceSpace::$queries);
        [$counts, $organizations] = FakeResourceSpace::$queries;
        self::assertSame(
            "SELECT IF(o.kind = 'signer_certificate', 'certificate', 'serial') what,"
                . ' COUNT(DISTINCT o.resource) shared FROM c2pa_check_link m'
                . ' JOIN c2pa_check_link o ON o.kind = m.kind AND o.hash = m.hash AND o.key_id = m.key_id'
                . ' WHERE m.resource = ? AND m.key_id = ? AND o.resource <> m.resource GROUP BY what',
            $counts['sql']
        );
        self::assertSame(['i', 12, 's', 'abcd1234'], $counts['parameters']);
        // the organisations of the signers of the resources in the group, this one included
        self::assertSame(
            'SELECT DISTINCT v.signer_organization organization FROM c2pa_check_link m'
                . ' JOIN c2pa_check_link o ON o.kind = m.kind AND o.hash = m.hash AND o.key_id = m.key_id'
                . ' JOIN c2pa_check_verification v ON v.resource = o.resource'
                . " WHERE m.resource = ? AND m.key_id = ? AND m.kind = 'signer_certificate'"
                . " AND v.signer_organization <> '' ORDER BY organization LIMIT 3",
            $organizations['sql']
        );
        self::assertSame(['i', 12, 's', 'abcd1234'], $organizations['parameters']);
    }

    #[Test]
    public function ac4NoCertificateSharedNoQueryForOrganisations(): void
    {
        FakeResourceSpace::$selectRows = [['what' => 'serial', 'shared' => '3']];

        self::assertSame(
            ['serial' => 3, 'certificate' => 0, 'organizations' => []],
            c2pa_check_link_shared(12, 'abcd1234')
        );
        self::assertCount(1, FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac4NothingShared(): void
    {
        FakeResourceSpace::$selectRows = [];
        self::assertSame(
            ['serial' => 0, 'certificate' => 0, 'organizations' => []],
            c2pa_check_link_shared(12, 'abcd1234')
        );
    }

    #[Test]
    public function ac8AFailedQueryThrows(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'c2pa_check_link';
        $this->expectException(\Throwable::class);
        c2pa_check_link_shared(12, 'abcd1234');
    }

    // --- AC4: the lines on the panel ---

    #[Test]
    public function ac4ASerialNumberSharedWithOthers(): void
    {
        $html = self::render(['serial' => 2, 'certificate' => 0, 'organizations' => []]);

        self::assertSame(
            '<p data-c2pa-same="serial">Shares a serial number of camera or lens with 2 other resources.'
                . ' <a href="/pages/search.php?search=%21c2pasame%3A12" onClick="return CentralSpaceLoad(this,true);">'
                . 'Show these resources</a></p>',
            $html
        );
    }

    #[Test]
    public function ac4OneOther(): void
    {
        self::assertStringContainsString(
            'Shares a serial number of camera or lens with 1 other resource. <a',
            self::render(['serial' => 1, 'certificate' => 0, 'organizations' => []])
        );
        self::assertStringContainsString(
            '>Shares a signer&#039;s certificate with 1 other resource. <a',
            self::render(['serial' => 0, 'certificate' => 1, 'organizations' => []])
        );
    }

    #[Test]
    public function ac4ACertificateWithItsOrganisation(): void
    {
        $html = self::render(['serial' => 0, 'certificate' => 4, 'organizations' => ['TEST <Org> & Co']], null, 7);

        self::assertSame(
            '<p data-c2pa-same="certificate">Shares a signer&#039;s certificate with 4 other resources.'
                . ' Organisation in the certificate: <bdi>TEST &lt;Org&gt; &amp; Co</bdi>.'
                . ' <a href="/pages/search.php?search=%21c2pasame%3A7" onClick="return CentralSpaceLoad(this,true);">'
                . 'Show these resources</a></p>',
            $html
        );
    }

    #[Test]
    public function ac4SeveralOrganisationsAtMostThree(): void
    {
        $html = self::render(['serial' => 0, 'certificate' => 9, 'organizations' => ['A', 'B', 'C', 'D']]);

        self::assertStringContainsString(
            'Organisations in the certificates: <bdi>A</bdi>, <bdi>B</bdi>, <bdi>C</bdi>.',
            $html
        );
        self::assertStringNotContainsString('<bdi>D</bdi>', $html);
    }

    #[Test]
    public function ac4BothLines(): void
    {
        $html = self::render(['serial' => 2, 'certificate' => 1, 'organizations' => ['A']]);

        self::assertSame(1, substr_count($html, 'data-c2pa-same="serial"'));
        self::assertSame(1, substr_count($html, 'data-c2pa-same="certificate"'));
        self::assertLessThan(strpos($html, 'certificate"'), strpos($html, 'serial"'));
    }

    #[Test]
    public function ac4NothingSharedNoLine(): void
    {
        self::assertSame('', self::render(['serial' => 0, 'certificate' => 0, 'organizations' => ['A']]));
    }

    #[Test]
    public function ac9InDutch(): void
    {
        $html = self::render(['serial' => 2, 'certificate' => 1, 'organizations' => ['A', 'B']], self::lang('nl'));

        self::assertStringContainsString('Deelt een serienummer van camera of lens met 2 andere bestanden.', $html);
        self::assertStringContainsString('Deelt het certificaat van een ondertekenaar met 1 ander bestand.', $html);
        self::assertStringContainsString('Organisaties in de certificaten: <bdi>A</bdi>, <bdi>B</bdi>.', $html);
        self::assertStringContainsString('>Toon deze bestanden</a>', $html);
        self::assertStringContainsString(
            'met 1 ander bestand.',
            self::render(['serial' => 1, 'certificate' => 0, 'organizations' => []], self::lang('nl'))
        );
        self::assertStringContainsString(
            'Organisatie in het certificaat: <bdi>A</bdi>.',
            self::render(['serial' => 0, 'certificate' => 2, 'organizations' => ['A']], self::lang('nl'))
        );
        self::assertStringContainsString(
            'met 2 andere bestanden.',
            self::render(['serial' => 0, 'certificate' => 2, 'organizations' => []], self::lang('nl'))
        );
    }

    // --- AC4: the panel asks only with a usable key, and never fails ---

    #[Test]
    public function ac4ThePanelUsesThisKey(): void
    {
        require_once self::PLUGIN . '/hooks/view.php';
        $GLOBALS['lang'] = self::lang();
        $GLOBALS['baseurl_short'] = '/';
        FakeResourceSpace::$selectRows = [['what' => 'serial', 'shared' => '2']];

        $html = c2pa_check_view_same(12);

        self::assertStringContainsString('data-c2pa-same="serial"', $html);
        self::assertStringContainsString('href="/pages/search.php?search=%21c2pasame%3A12"', $html);
        self::assertSame(['i', 12, 's', self::keyId()], FakeResourceSpace::$queries[0]['parameters']);
    }

    #[Test]
    public function ac7ThePanelWithoutAUsableKeyAsksNothing(): void
    {
        require_once self::PLUGIN . '/hooks/view.php';
        $GLOBALS['scramble_key'] = 'abcdef123';
        FakeResourceSpace::$selectRows = [['what' => 'serial', 'shared' => '2']];

        self::assertSame('', c2pa_check_view_same(12));
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac8ThePanelWithADatabaseErrorShowsNoLine(): void
    {
        require_once self::PLUGIN . '/hooks/view.php';
        FakeResourceSpace::$queryThrowsFor = 'c2pa_check_link';

        self::assertSame('', c2pa_check_view_same(12));
    }
}
