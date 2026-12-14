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
 * SPEC-025 step 2 at unit level: the setting, and what the hooks do to
 * ResourceSpace's settings. Real downloads are tested by
 * tests/integration/original-unchanged.sh.
 */
#[Group('SPEC-025')]
#[RunTestsInSeparateProcesses]
final class UnchangedTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/resourcespace/FakeResourceSpace.php';
        require_once __DIR__ . '/fixtures/resourcespace/fakes.php';
        require_once self::PLUGIN . '/hooks/all.php';
        require_once self::PLUGIN . '/include/levels.php';
        require_once self::PLUGIN . '/include/panel.php';
        require_once self::PLUGIN . '/include/setup_page.php';
        FakeResourceSpace::reset('');
        FakeResourceSpace::$selectRows = [['status' => 'valid']];
        $GLOBALS['c2pa_check_unchanged'] = 'on';
        // a download of the original, as pages/download.php has it
        $GLOBALS['ref'] = '38';
        $GLOBALS['size'] = '';
        $GLOBALS['alternative'] = '-1';
        $GLOBALS['ext'] = 'jpg';
        $GLOBALS['page'] = '1';
        $GLOBALS['noattach'] = false;
        $GLOBALS['path'] = '/filestore/a.jpg';
        $GLOBALS['nowmpath'] = '/filestore/a.jpg';
        $GLOBALS['resource_data'] = ['ref' => '38', 'file_extension' => 'jpg'];
        $GLOBALS['exiftool_write'] = true;
        $GLOBALS['exiftool_remove_existing'] = true;
        $GLOBALS['exiftool_write_option'] = true;
        $GLOBALS['exiftool_no_process'] = ['pdf'];
    }

    /** What a hook function gives ResourceSpace. */
    private static function hook(string $function, mixed ...$arguments): mixed
    {
        self::assertTrue(is_callable($function));
        return $function(...$arguments);
    }

    /** Whether ResourceSpace is told to leave the file of a single download as it is. */
    private static function kept(): bool
    {
        HookC2pa_checkAllModifydownloadpath();
        $settings = [$GLOBALS['exiftool_write'], $GLOBALS['exiftool_remove_existing']];
        self::assertContains($settings, [[true, true], [false, false]]);
        return $settings === [false, false];
    }

    /** Whether ResourceSpace is told to leave this file of a collection as it is. */
    private static function keptInCollection(string $size = '', string $ext = 'jpg', mixed $exists = true): bool
    {
        $file = ['ref' => '38', 'file_extension' => 'jpg'];
        self::assertNull(self::hook('HookC2pa_checkAllReplacedownloadfile', $file, $size, $ext, $exists));
        self::assertTrue($GLOBALS['exiftool_write_option']);
        self::assertContains($GLOBALS['exiftool_no_process'], [['pdf'], ['pdf', 'jpg']]);
        return $GLOBALS['exiftool_no_process'] === ['pdf', 'jpg'];
    }

    // --- AC1: the setting ---

    /** @return array<string, array{mixed}> */
    public static function notOn(): array
    {
        return ['never saved' => [null], 'off' => ['off'], 'empty' => [''], 'other case' => ['On'], 'one' => ['1'],
            'number' => [1], 'true' => [true], 'list' => [['on']]];
    }

    #[Test]
    #[DataProvider('notOn')]
    public function ac1AnythingThatIsNotOnIsOffAndAc2ThenNothingHappens(mixed $setting): void
    {
        $GLOBALS['c2pa_check_unchanged'] = $setting;

        self::assertFalse(self::kept());
        self::assertFalse(self::keptInCollection());
        self::assertSame([], FakeResourceSpace::$queries);
    }

    /**
     * @param array<string, mixed> $posted
     * @return array<string, string>|null
     */
    private static function toSave(
        array $posted,
        mixed $profile = 'source',
        mixed $unchanged = 'on',
        bool $active = true,
        mixed $method = 'POST',
    ): ?array {
        $saved = c2pa_check_settings_to_save($active, $method, $posted, $profile, $unchanged);
        if ($saved === null) {
            return null;
        }
        self::assertSame('off', $saved['c2pa_check_guard'], 'SPEC-026: never saved, so off');
        self::assertSame('off', $saved['c2pa_check_link'], 'SPEC-030: never saved, so off');
        unset($saved['c2pa_check_guard'], $saved['c2pa_check_link']);
        return $saved;
    }

    #[Test]
    public function ac1EachSettingIsSavedWithTheOtherKept(): void
    {
        $set = static fn (string $profile, string $unchanged): array =>
            ['c2pa_check_profile' => $profile, 'c2pa_check_unchanged' => $unchanged];

        self::assertSame($set('source', 'off'), self::toSave(['c2pa_check_unchanged' => 'off']));
        self::assertSame($set('source', 'on'), self::toSave(['c2pa_check_unchanged' => 'on'], 'source', null));
        self::assertSame($set('general', 'on'), self::toSave(['c2pa_check_profile' => 'general']));
        self::assertSame($set('general', 'off'), self::toSave(['c2pa_check_profile' => 'general'], 'source', null));
        self::assertSame($set('general', 'on'), self::toSave(['c2pa_check_unchanged' => 'on'], 'nonsense', 'off'));
        self::assertSame(
            $set('general', 'off'),
            self::toSave(['c2pa_check_profile' => 'general', 'c2pa_check_unchanged' => 'off'])
        );
    }

    #[Test]
    public function ac1WhatIsNotAChoiceChangesNothing(): void
    {
        $set = ['c2pa_check_profile' => 'general', 'c2pa_check_unchanged' => 'on'];
        foreach ([null, '', 'On', '1', 1, true, ['on']] as $value) {
            self::assertNull(self::toSave(['c2pa_check_unchanged' => $value]));
            self::assertSame(
                $set,
                self::toSave(['c2pa_check_unchanged' => $value, 'c2pa_check_profile' => 'general'])
            );
        }
        self::assertSame(
            ['c2pa_check_profile' => 'source', 'c2pa_check_unchanged' => 'off'],
            self::toSave(['c2pa_check_unchanged' => 'off', 'c2pa_check_profile' => 'nonsense'])
        );
        self::assertNull(self::toSave([]));
        self::assertNull(self::toSave(['c2pa_check_unchanged' => 'off'], method: 'GET'));
        self::assertNull(self::toSave(['c2pa_check_unchanged' => 'off'], method: null));
        self::assertNull(self::toSave(['c2pa_check_unchanged' => 'off'], active: false));
    }

    #[Test]
    public function ac1TheFormHasTheCheckbox(): void
    {
        $labels = [
            'en' => 'Download files with Content Credentials unchanged',
            'nl' => 'Bestanden met Content Credentials ongewijzigd downloaden',
        ];
        foreach ($labels as $language => $label) {
            $lang = [];
            require self::PLUGIN . '/languages/' . $language . '.php';
            $lang = c2pa_check_lang_strings($lang);
            $box = '<input type="checkbox" id="c2pa_check_unchanged" name="c2pa_check_unchanged" value="on"';
            $off = '<input type="hidden" name="c2pa_check_unchanged" value="off">';

            $html = c2pa_check_render_profile('general', $lang, '/a', '', false, true);
            self::assertStringContainsString($off . $box . ' checked>', $html); // sent when not checked: "off"
            self::assertStringContainsString('<label for="c2pa_check_unchanged">' . $label . '</label>', $html);
            $html = c2pa_check_render_profile('general', $lang, '/a', '', false, false);
            self::assertStringContainsString($off . $box . '>', $html);
        }
    }

    // --- AC3: a single download ---

    #[Test]
    public function ac3TheOriginalIsLeftAsItIs(): void
    {
        self::assertTrue(self::kept());
        self::assertCount(1, FakeResourceSpace::$queries);
        self::assertSame(['i', 38], FakeResourceSpace::$queries[0]['parameters']);
        self::assertFalse(FakeResourceSpace::$queries[0]['dbstruct']);
    }

    /** @return array<string, array{string, bool}> */
    public static function verdicts(): array
    {
        return ['trusted' => ['trusted', true], 'valid' => ['valid', true], 'expired' => ['expired', true],
            'invalid' => ['invalid', false], 'none' => ['none', false], 'unsupported' => ['unsupported', false],
            'error' => ['error', false], 'other' => ['Valid', false]];
    }

    #[Test]
    #[DataProvider('verdicts')]
    public function ac3Ac4Ac5TheVerdictDecides(string $status, bool $kept): void
    {
        FakeResourceSpace::$selectRows = [['status' => $status]];

        self::assertSame($kept, self::kept());
        self::assertSame($kept, self::keptInCollection());
    }

    #[Test]
    public function ac3TheCaseOfTheExtensionDoesNotMatter(): void
    {
        $GLOBALS['resource_data'] = ['ref' => '38', 'file_extension' => 'JPG'];

        self::assertTrue(self::kept());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function otherFiles(): array
    {
        return [
            'another size' => [['size' => 'scr']],
            'an alternative file' => [['alternative' => '3']],
            'another extension' => [['ext' => 'png']],
            'shown in the page' => [['noattach' => true]],
            'another page' => [['page' => '2']],
            'watermarked, or of another plugin' => [['path' => '/filestore/b.jpg']],
            'a file of the user, not of a resource' => [['resource_data' => null]],
            'no path known' => [['path' => null, 'nowmpath' => null]],
            'no reference' => [['ref' => null]],
            'reference zero' => [['ref' => '0']],
        ];
    }

    /** @param array<string, mixed> $globals */
    #[Test]
    #[DataProvider('otherFiles')]
    public function ac5EveryOtherFileIsLeftToResourceSpace(array $globals): void
    {
        foreach ($globals as $name => $value) {
            $GLOBALS[$name] = $value;
        }

        self::assertFalse(self::kept());
        self::assertSame([], FakeResourceSpace::$queries);
    }

    // --- AC4: a collection ---

    #[Test]
    public function ac4TheOriginalIsLeftAsItIs(): void
    {
        self::assertTrue(self::keptInCollection());
        self::assertSame(['i', 38], FakeResourceSpace::$queries[0]['parameters']);
    }

    #[Test]
    public function ac4AlsoWhenItTakesThePlaceOfASizeThatIsNotThere(): void
    {
        self::assertTrue(self::keptInCollection('scr', 'jpg', false));
    }

    #[Test]
    public function ac5AnotherSizeInACollectionIsLeftToResourceSpace(): void
    {
        self::assertFalse(self::keptInCollection('scr'));
        self::assertFalse(self::keptInCollection('', 'mp3'));
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac2NoTableIsReadWhenNothingWouldBeWritten(): void
    {
        $GLOBALS['exiftool_write_option'] = false;
        HookC2pa_checkAllReplacedownloadfile(['ref' => '38', 'file_extension' => 'jpg'], '', 'jpg', true);

        self::assertSame(['pdf'], $GLOBALS['exiftool_no_process']);
        self::assertSame([], FakeResourceSpace::$queries);
    }

    #[Test]
    public function ac4TheNextFileIsHandledAsAsked(): void
    {
        self::assertTrue(self::keptInCollection());
        HookC2pa_checkAllModifydownloadfile();
        self::assertSame(['pdf'], $GLOBALS['exiftool_no_process']);

        self::assertTrue(self::keptInCollection()); // skipped by ResourceSpace: no modifydownloadfile
        FakeResourceSpace::$selectRows = [['status' => 'none']];
        self::assertFalse(self::keptInCollection());
    }

    // --- AC6: not known ---

    #[Test]
    public function ac6NotCheckedOrNotReadable(): void
    {
        FakeResourceSpace::$selectRows = [];
        self::assertFalse(self::kept());
        self::assertFalse(self::keptInCollection());

        FakeResourceSpace::$queryThrows = true;
        self::assertFalse(self::kept());
        self::assertFalse(self::keptInCollection());
        self::assertCount(4, FakeResourceSpace::$queries);
        foreach (FakeResourceSpace::$queries as $query) {
            self::assertTrue($query['exceptionMode']);
        }
    }

    /** @return array<string, array{mixed, mixed}> */
    public static function oddFiles(): array
    {
        return [
            'no list' => ['38', ['pdf']], 'no reference' => [['file_extension' => 'jpg'], ['pdf']],
            'no extension' => [['ref' => '38'], ['pdf']],
            'reference zero' => [['ref' => '0', 'file_extension' => 'jpg'], ['pdf']],
            'no list of extensions' => [['ref' => '38', 'file_extension' => 'jpg'], null],
        ];
    }

    #[Test]
    #[DataProvider('oddFiles')]
    public function ac6WhatResourceSpaceDoesNotSendIsLeftAlone(mixed $file, mixed $extensions): void
    {
        $GLOBALS['exiftool_no_process'] = $extensions;

        self::assertNull(self::hook('HookC2pa_checkAllReplacedownloadfile', $file, '', 'jpg', true));
        self::assertSame($extensions, $GLOBALS['exiftool_no_process']);
    }

    // --- AC7: nothing lasts ---

    #[Test]
    public function ac7AfterTheCollectionTheSettingIsBack(): void
    {
        self::assertTrue(self::keptInCollection()); // the last file, skipped
        self::assertNull(self::hook('HookC2pa_checkAllChangecollectiondownloadname'));
        self::assertSame(['pdf'], $GLOBALS['exiftool_no_process']);
    }

    #[Test]
    public function ac7ASettingThatResourceSpaceChangedMeanwhileIsNotPutBack(): void
    {
        self::assertTrue(self::keptInCollection());
        $GLOBALS['exiftool_no_process'] = ['tif']; // resource_type_config_override()
        HookC2pa_checkAllModifydownloadfile();
        self::assertSame(['tif'], $GLOBALS['exiftool_no_process']);

        $GLOBALS['exiftool_no_process'] = ['pdf', 'jpg']; // and is forgotten
        HookC2pa_checkAllModifydownloadfile();
        self::assertSame(['pdf', 'jpg'], $GLOBALS['exiftool_no_process']);
    }

    // --- AC8: what the administrator reads ---

    /** @return array<string, string> the language strings of $language */
    private static function lang(string $language): array
    {
        $lang = [];
        require self::PLUGIN . '/languages/' . $language . '.php';
        return c2pa_check_lang_strings($lang);
    }

    /** @return array<string, array{string, string, string}> */
    public static function wording(): array
    {
        return [
            'en' => [
                'en',
                'Files with intact Content Credentials are downloaded unchanged. '
                    . 'ResourceSpace writes or removes no metadata in them.',
                'Note: ResourceSpace is set to remove metadata on download. With this option on, it does not do so '
                    . 'for these files, so their personal data, such as a GPS location, stays in.',
            ],
            'nl' => [
                'nl',
                'Bestanden met geldige Content Credentials worden ongewijzigd gedownload. '
                    . 'ResourceSpace schrijft of verwijdert er geen metadata in.',
                'Let op: ResourceSpace is ingesteld om bij downloaden metadata te verwijderen. Met deze optie aan '
                    . 'gebeurt dat bij deze bestanden niet: persoonsgegevens, zoals een GPS-locatie, blijven er dan '
                    . 'in staan.',
            ],
        ];
    }

    #[Test]
    #[DataProvider('wording')]
    public function ac8TheSetupPageSaysWhatTheSettingDoesWhileItIsOn(string $language, string $on, string $note): void
    {
        $lang = self::lang($language);
        $html = c2pa_check_render_profile('general', $lang, '/a', '', false, true);
        self::assertStringContainsString('<p data-c2pa-unchanged="on">' . $on . '</p>', $html);
        foreach ([false, true] as $removes) {
            $html = c2pa_check_render_profile('general', $lang, '/a', '', false, false, $removes);
            self::assertStringNotContainsString('data-c2pa-unchanged="on"', $html);
            self::assertStringNotContainsString($on, $html);
        }
    }

    #[Test]
    #[DataProvider('wording')]
    public function ac8TheNoteIsThereWheneverResourceSpaceRemovesMetadata(
        string $language,
        string $on,
        string $note,
    ): void {
        $lang = self::lang($language);
        foreach ([true, false] as $unchanged) {
            $html = c2pa_check_render_profile('general', $lang, '/a', '', false, $unchanged, true);
            $box = strpos($html, 'id="c2pa_check_unchanged"');
            $at = strpos($html, '<p data-c2pa-unchanged-note><strong>' . $note . '</strong></p>');
            self::assertNotFalse($at, 'the note, setting ' . ($unchanged ? 'on' : 'off'));
            self::assertGreaterThan($box, $at, 'next to the checkbox');
            self::assertLessThan(strpos($html, 'type="submit"'), $at);

            $html = c2pa_check_render_profile('general', $lang, '/a', '', false, $unchanged, false);
            self::assertStringNotContainsString('data-c2pa-unchanged-note', $html);
            self::assertStringNotContainsString($note, $html);
        }
    }

    #[Test]
    public function ac8TheTextsAreEscaped(): void
    {
        $lang = ['c2pa_check_unchanged_on' => '<b>on</b>', 'c2pa_check_unchanged_note' => '<i>note</i>'];
        $html = c2pa_check_render_profile('general', $lang, '/a', '', false, true, true);
        self::assertStringContainsString('&lt;b&gt;on&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;i&gt;note&lt;/i&gt;', $html);
    }

    /** The panel on the resource page of a valid file, for an administrator; the line as data-c2pa-download-line. */
    private static function resourcePage(): string
    {
        require_once self::PLUGIN . '/hooks/view.php';
        $GLOBALS['lang'] = self::lang('en');
        $GLOBALS['k'] = '';
        $GLOBALS['exiftool_write'] = false;
        $GLOBALS['exiftool_write_option'] = false;
        $GLOBALS['force_exiftool_write_metadata'] = false;
        $GLOBALS['exiftool_remove_existing'] = true;
        FakeResourceSpace::$selectRows = [[
            'status' => 'valid', 'format' => 'jpeg', 'failure_codes' => '[]', 'error' => null,
            'file_sha256' => str_repeat('cd', 32), 'verifier_version' => '0.12.1',
            'verified_at' => '2026-12-08 11:04:47',
        ]];
        FakeResourceSpace::$resourceRows = [['geo_lat' => null, 'geo_long' => null, 'file_extension' => 'jpg']];
        FakeResourceSpace::$permissions = ['a'];
        ob_start();
        try {
            self::assertFalse(self::hook('HookC2pa_checkViewCustompanels'));
        } finally {
            $html = (string) ob_get_clean();
        }
        self::assertStringContainsString('data-c2pa-status="valid"', $html);
        return $html;
    }

    #[Test]
    public function ac8TheResourcePageHasNoLineAboutBreakingWhileItIsOn(): void
    {
        $GLOBALS['c2pa_check_unchanged'] = 'off';
        self::assertStringContainsString('data-c2pa-download-line="can-break"', self::resourcePage());
        unset($GLOBALS['c2pa_check_unchanged']); // never saved: off
        self::assertStringContainsString('data-c2pa-download-line="can-break"', self::resourcePage());

        $GLOBALS['c2pa_check_unchanged'] = 'on';
        self::assertStringNotContainsString('data-c2pa-download-line', self::resourcePage());
    }

    #[Test]
    public function ac8NorTheLineThatItCannotBeTold(): void
    {
        FakeResourceSpace::$queryThrowsFor = 'resource_type_field';
        $GLOBALS['c2pa_check_unchanged'] = 'off';
        self::assertStringContainsString('data-c2pa-download-line="unknown"', self::resourcePage());

        $GLOBALS['c2pa_check_unchanged'] = 'on';
        self::assertStringNotContainsString('data-c2pa-download-line', self::resourcePage());
    }
}
