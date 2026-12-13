<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-028 step 5: a thumbnail (ingredient or claim) whose assertion is
 * listed in a claim's redacted_assertions gives no embedded_image. Reports
 * are shaped as the verifier's toArray() gives them, and crJSON as its
 * toCrJson() does (both measured on fixture L, 2026-12-13); labels are
 * made up.
 *
 * @phpstan-type Finding array{category: string, where: string, item: string}
 */
#[Group('SPEC-028')]
#[RunTestsInSeparateProcesses]
final class RedactedThumbnailTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    private const ING = 'self#jumbf=/c2pa/urn:test:b/c2pa.assertions/c2pa.thumbnail.ingredient';
    private const CLAIM = 'self#jumbf=/c2pa/urn:test:b/c2pa.assertions/c2pa.thumbnail.claim';
    private const ACTIVE_ING = 'self#jumbf=/c2pa/urn:test:c/c2pa.assertions/c2pa.thumbnail.claim';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/verification.php';
        require_once self::PLUGIN . '/include/privacy.php';
    }

    /** @return Finding */
    private static function f(string $where, string $item): array
    {
        return ['category' => 'embedded_image', 'where' => $where, 'item' => $item];
    }

    /** @return array{format: string, identifier: string} */
    private static function thumb(string $identifier, string $format = 'image/jpeg'): array
    {
        return ['format' => $format, 'identifier' => $identifier];
    }

    /**
     * An active manifest a whose ingredient is the earlier version b; b has
     * an ingredient c with a thumbnail and its own claim thumbnail.
     *
     * @param list<string> $redacted
     * @return list<Finding>
     */
    private static function findings(array $redacted): array
    {
        return c2pa_check_manifest_findings(['active_manifest' => 'urn:test:a', 'manifests' => [
            'urn:test:a' => ['label' => 'urn:test:a', 'assertions' => [], 'ingredients' => [
                ['thumbnail' => self::thumb(self::ACTIVE_ING)],
            ]],
            'urn:test:b' => [
                'label' => 'urn:test:b',
                'assertions' => [],
                'thumbnail' => self::thumb(self::CLAIM),
                'ingredients' => [['thumbnail' => self::thumb(self::ING, 'application/octet-stream')]],
            ],
        ]], [], $redacted);
    }

    /**
     * @param list<mixed> $manifests the crJSON manifests
     */
    private static function crJson(array $manifests): string
    {
        return (string) json_encode(['@context' => [], 'manifests' => $manifests], JSON_UNESCAPED_SLASHES);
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

    // --- AC4 ---

    #[Test]
    public function ac4WithoutARedactionEveryThumbnailIsAFinding(): void
    {
        $findings = self::findings([]);
        self::assertContains(self::f('manifest', 'ingredient.thumbnail'), $findings);
        self::assertContains(self::f('ingredient_manifest', 'ingredient.thumbnail'), $findings);
        self::assertContains(self::f('ingredient_manifest', 'claim.thumbnail'), $findings);
    }

    #[Test]
    public function ac4ARedactedIngredientThumbnailIsNoFinding(): void
    {
        $findings = self::findings([self::ING]);
        self::assertNotContains(self::f('ingredient_manifest', 'ingredient.thumbnail'), $findings);
        self::assertContains(self::f('manifest', 'ingredient.thumbnail'), $findings);
        self::assertContains(self::f('ingredient_manifest', 'claim.thumbnail'), $findings);
    }

    #[Test]
    public function ac4ARedactedClaimThumbnailIsNoFinding(): void
    {
        $findings = self::findings([self::CLAIM]);
        self::assertNotContains(self::f('ingredient_manifest', 'claim.thumbnail'), $findings);
        self::assertContains(self::f('ingredient_manifest', 'ingredient.thumbnail'), $findings);
    }

    #[Test]
    public function ac4TheActiveManifestsIngredientThumbnailRedactedIsNoFinding(): void
    {
        self::assertNotContains(self::f('manifest', 'ingredient.thumbnail'), self::findings([self::ACTIVE_ING]));
    }

    #[Test]
    public function ac4AnotherIngredientsThumbnailStillCounts(): void
    {
        $findings = c2pa_check_manifest_findings(['active_manifest' => 'urn:test:a', 'manifests' => [
            'urn:test:a' => ['label' => 'urn:test:a', 'assertions' => []],
            'urn:test:b' => ['label' => 'urn:test:b', 'assertions' => [], 'ingredients' => [
                ['thumbnail' => self::thumb(self::ING)],
                ['thumbnail' => self::thumb(self::ING . '__1')],
            ]],
        ]], [], [self::ING]);
        self::assertContains(self::f('ingredient_manifest', 'ingredient.thumbnail'), $findings);
    }

    #[Test]
    public function ac4ARedactionOfSomethingElseChangesNothing(): void
    {
        self::assertSame(
            self::findings([]),
            self::findings(['self#jumbf=/c2pa/urn:test:b/c2pa.assertions/stds.exif'])
        );
    }

    #[Test]
    public function ac4TheRedactionsAreReadFromEveryClaim(): void
    {
        $json = self::crJson([
            ['label' => 'urn:test:a', 'claim.v2' => ['redacted_assertions' => [self::ING]]],
            ['label' => 'urn:test:b', 'claim' => ['redacted_assertions' => [self::CLAIM]]],
            ['label' => 'urn:test:c', 'claim.v2' => ['redacted_assertions' => []]],
        ]);
        self::assertSame([self::ING, self::CLAIM], c2pa_check_redacted($json));
    }

    #[Test]
    public function ac4FixtureLGivesNoIngredientThumbnailAtTheEarlierVersion(): void
    {
        $findings = self::fixture('L-signed-redacted-thumbnail.jpg');
        self::assertNotContains(self::f('ingredient_manifest', 'ingredient.thumbnail'), $findings);
        // what is not redacted stays: I's and its parent's own thumbnails, and L's ingredient thumbnail
        self::assertContains(self::f('ingredient_manifest', 'claim.thumbnail'), $findings);
        self::assertContains(self::f('manifest', 'ingredient.thumbnail'), $findings);
    }

    #[Test]
    public function ac4FixtureIStillGivesItsIngredientThumbnail(): void
    {
        self::assertContains(
            self::f('manifest', 'ingredient.thumbnail'),
            self::fixture('I-signed-ingredient.jpg')
        );
    }

    // --- AC6 ---

    /** @return iterable<string, array{string, list<string>}> */
    public static function oddCrJson(): iterable
    {
        yield 'not JSON' => ['{"manifests": [', []];
        yield 'empty' => ['', []];
        yield 'a list, not a document' => ['[1, 2]', []];
        yield 'no manifests' => ['{"@context": []}', []];
        yield 'manifests not a list' => ['{"manifests": "x"}', []];
        yield 'a manifest not a map' => [self::crJson(['x', 3, null]), []];
        yield 'a claim not a map' => [self::crJson([['claim.v2' => 'x']]), []];
        yield 'redacted_assertions not a list' => [self::crJson([
            ['claim.v2' => ['redacted_assertions' => self::ING]],
            ['claim.v2' => ['redacted_assertions' => [self::CLAIM]]],
        ]), [self::CLAIM]];
        yield 'redacted_assertions a map, not a list' => [self::crJson([
            ['claim.v2' => ['redacted_assertions' => ['a' => self::ING]]],
        ]), []];
        yield 'entries not strings' => [self::crJson([
            ['claim.v2' => ['redacted_assertions' => [1, null, ['x'], self::ING]]],
        ]), [self::ING]];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('oddCrJson')]
    public function ac6OddCrJsonGivesNothingForThatPart(string $json, array $expected): void
    {
        self::assertSame($expected, c2pa_check_redacted($json));
    }

    #[Test]
    public function ac6WhenTheRedactionsCannotBeReadThumbnailsAreReportedAsNow(): void
    {
        self::assertSame(self::findings([]), self::findings(c2pa_check_redacted('not json')));
    }

    #[Test]
    public function ac6CrJsonThatCannotBeWrittenGivesNothing(): void
    {
        self::assertSame([], c2pa_check_redacted_of(static fn (): string => throw new \JsonException('test')));
        self::assertSame([self::ING], c2pa_check_redacted_of(static fn (): string => self::crJson([
            ['claim.v2' => ['redacted_assertions' => [self::ING]]],
        ])));
    }

    #[Test]
    public function ac6AThumbnailWithoutAnIdentifierIsStillReported(): void
    {
        $findings = c2pa_check_manifest_findings(['active_manifest' => 'urn:test:a', 'manifests' => [
            'urn:test:a' => ['label' => 'urn:test:a', 'assertions' => []],
            'urn:test:b' => ['label' => 'urn:test:b', 'assertions' => [], 'thumbnail' => true, 'ingredients' => [
                ['thumbnail' => ['format' => 'image/jpeg']],
                ['thumbnail' => ['identifier' => 7]],
            ]],
        ]], [], [self::ING, self::CLAIM]);
        self::assertContains(self::f('ingredient_manifest', 'ingredient.thumbnail'), $findings);
        self::assertContains(self::f('ingredient_manifest', 'claim.thumbnail'), $findings);
    }
}
