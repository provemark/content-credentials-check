<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-008 AC1-AC3: the Dutch language file against the English one. AC4 is
 * tested by tests/integration/dutch-strings.sh.
 */
#[Group('SPEC-008')]
final class LanguageTest extends TestCase
{
    private const LANGUAGES = __DIR__ . '/../../plugin/c2pa_check/languages';

    /** @return array<string, string> */
    private static function load(string $code): array
    {
        $lang = [];
        require self::LANGUAGES . '/' . $code . '.php';
        /** @var array<string, string> $lang */
        return $lang;
    }

    #[Test]
    public function ac1TheDutchFileHasExactlyTheEnglishKeys(): void
    {
        $en = array_keys(self::load('en'));
        $nl = array_keys(self::load('nl'));
        sort($en);
        sort($nl);

        self::assertSame([], array_values(array_diff($en, $nl)), 'missing in nl.php');
        self::assertSame([], array_values(array_diff($nl, $en)), 'not in en.php');
        self::assertCount(count($en), $nl, 'no key twice');
    }

    #[Test]
    public function ac1EveryDutchStringIsANonEmptyString(): void
    {
        /** @var array<mixed> $lang */
        $lang = [];
        require self::LANGUAGES . '/nl.php';
        foreach ($lang as $key => $value) {
            self::assertIsString($value, (string) $key);
            self::assertNotSame('', trim($value), (string) $key);
        }
    }

    #[Test]
    public function ac2PlaceholdersAreKeptAndThereIsNoMarkup(): void
    {
        $en = self::load('en');
        foreach (self::load('nl') as $key => $value) {
            foreach (['%n', '%shown', '%total'] as $placeholder) {
                self::assertSame(
                    substr_count($en[$key] ?? '', $placeholder),
                    substr_count($value, $placeholder),
                    "$key: $placeholder"
                );
            }
            self::assertDoesNotMatchRegularExpression('/<[a-z\/!]/i', $value, $key);
        }
    }

    #[Test]
    public function ac3SettingNamesAndValuesAreKept(): void
    {
        $en = self::load('en');
        $nl = self::load('nl');
        foreach ($en as $key => $value) {
            preg_match_all('/\$[a-z_]+(?: = (?:true|false))?/', $value, $matches);
            foreach ($matches[0] as $setting) {
                self::assertStringContainsString($setting, $nl[$key] ?? '', "$key: $setting");
            }
        }
    }

    #[Test]
    public function ac3ContentCredentialsStaysInEnglish(): void
    {
        $en = self::load('en');
        $nl = self::load('nl');
        foreach ($en as $key => $value) {
            if (str_contains($value, 'Content Credentials') || str_contains($value, "Content\nCredentials")) {
                self::assertStringContainsString('Content Credentials', $nl[$key] ?? '', $key);
            }
        }
    }

    #[Test]
    public function ac3FixedNamesAreKept(): void
    {
        $en = self::load('en');
        $nl = self::load('nl');
        foreach ($en as $key => $value) {
            $names = ['ExifTool', 'provemark/c2pa-verifier', 'SHA-256', 'CSV', 'PHP', 'openssl', 'mbstring'];
            $names[] = 'Composer';
            foreach ($names as $name) {
                if (str_contains($value, $name)) {
                    self::assertStringContainsString($name, $nl[$key] ?? '', "$key: $name");
                }
            }
        }
    }

    #[Test]
    public function ac5TheFileOnlyAssignsLanguageStrings(): void
    {
        $code = (string) file_get_contents(self::LANGUAGES . '/nl.php');
        $tokens = token_get_all($code);
        $variables = [];
        foreach ($tokens as $token) {
            if (is_array($token) && $token[0] === T_VARIABLE) {
                $variables[$token[1]] = true;
            }
            if (is_array($token)) {
                $forbidden = [T_FUNCTION, T_FN, T_INCLUDE, T_REQUIRE, T_ECHO, T_EVAL];
                self::assertNotContains($token[0], $forbidden, token_name($token[0]));
            }
        }
        self::assertSame(['$lang'], array_keys($variables));
    }
}
