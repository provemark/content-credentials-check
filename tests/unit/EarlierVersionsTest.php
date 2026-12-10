<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-015: earlier versions in the Content Credentials: the titles and
 * thumbnails of ingredients, and of the manifests of ingredients. Reports
 * are shaped as the verifier's `toArray()` gives them for the Adobe test
 * files (measured at v0.13.0), with fictitious values.
 *
 * @phpstan-type Finding array{category: string, where: string, item: string}
 */
#[Group('SPEC-015')]
#[RunTestsInSeparateProcesses]
final class EarlierVersionsTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';
    private const THUMB = [
        'format' => 'image/jpeg',
        'identifier' => 'self#jumbf=/c2pa/urn:test:a/c2pa.assertions/c2pa.thumbnail.ingredient.jpeg',
    ];
    private const CLAIM_THUMB = [
        'format' => 'image/jpeg',
        'identifier' => 'self#jumbf=c2pa.assertions/c2pa.thumbnail.claim.jpeg',
    ];

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/privacy.php';
    }

    /** @return Finding */
    private static function f(string $category, string $where, string $item): array
    {
        return ['category' => $category, 'where' => $where, 'item' => $item];
    }

    /** @return array<string, mixed> the active manifest, shaped as adobe-20220124-CAI.jpg */
    private static function active(): array
    {
        return [
            'claim_generator' => 'Test Generator',
            'title' => 'test-active.jpg',
            'format' => 'image/jpeg',
            'instance_id' => 'xmp:iid:test-a',
            'ingredients' => [
                ['title' => 'portrait-test-person-fictitious.jpg', 'format' => 'image/jpeg',
                    'instance_id' => 'xmp:iid:test-1', 'thumbnail' => self::THUMB, 'relationship' => 'parentOf',
                    'active_manifest' => 'urn:test:b'],
                ['title' => 'test-placed.jpg', 'format' => 'image/jpeg', 'instance_id' => 'xmp:iid:test-2',
                    'thumbnail' => self::THUMB, 'relationship' => 'componentOf'],
            ],
            'thumbnail' => self::CLAIM_THUMB,
            'assertions' => [['label' => 'c2pa.actions', 'data' => ['actions' => [['action' => 'c2pa.opened']]]]],
            'label' => 'urn:test:a',
            'signature_info' => ['alg' => 'Es256', 'issuer' => 'Test Org', 'common_name' => 'Test Signer'],
        ];
    }

    /** @return array<string, mixed> the manifest of an ingredient */
    private static function earlier(): array
    {
        return [
            'claim_generator' => 'Test Generator',
            'title' => 'portrait-test-person-fictitious.jpg',
            'instance_id' => 'xmp:iid:test-b',
            'ingredients' => [['title' => 'older-test-person-fictitious.jpg', 'thumbnail' => self::THUMB,
                'relationship' => 'parentOf']],
            'thumbnail' => self::CLAIM_THUMB,
            'assertions' => [],
            'label' => 'urn:test:b',
        ];
    }

    /**
     * @param array<array-key, mixed> $manifests
     * @return list<Finding>
     */
    private static function findings(array $manifests, string $active = 'urn:test:a'): array
    {
        return c2pa_check_manifest_findings(['active_manifest' => $active, 'manifests' => $manifests]);
    }

    // --- AC1 ---

    #[Test]
    public function ac1IngredientsOfTheActiveManifest(): void
    {
        self::assertSame([
            self::f('file_name', 'manifest', 'ingredient.title'),
            self::f('embedded_image', 'manifest', 'ingredient.thumbnail'),
        ], self::findings(['urn:test:a' => self::active()]));
    }

    // --- AC2 ---

    #[Test]
    public function ac2ManifestsOfIngredients(): void
    {
        self::assertSame([
            self::f('file_name', 'manifest', 'ingredient.title'),
            self::f('embedded_image', 'manifest', 'ingredient.thumbnail'),
            self::f('file_name', 'ingredient_manifest', 'ingredient.title'),
            self::f('file_name', 'ingredient_manifest', 'claim.title'),
            self::f('embedded_image', 'ingredient_manifest', 'ingredient.thumbnail'),
            self::f('embedded_image', 'ingredient_manifest', 'claim.thumbnail'),
        ], self::findings(['urn:test:b' => self::earlier(), 'urn:test:a' => self::active()]));
    }

    #[Test]
    public function ac2AManifestOfAnIngredientWithOnlyATitle(): void
    {
        $earlier = ['title' => 'portrait-test-person-fictitious.jpg', 'label' => 'urn:test:b'];

        self::assertSame(
            [self::f('file_name', 'ingredient_manifest', 'claim.title')],
            self::findings(['urn:test:a' => ['title' => 'x.jpg'], 'urn:test:b' => $earlier])
        );
    }

    // --- AC3 ---

    #[Test]
    public function ac3TheActiveManifestsOwnTitleAndThumbnailGiveNothing(): void
    {
        $active = self::active();
        unset($active['ingredients']);

        self::assertSame([], self::findings(['urn:test:a' => $active]));
    }

    #[Test]
    public function ac3TheSignedFixturesGiveNothingNew(): void
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        $signed = [
            'C-signed.jpg', 'D-signed-personal.jpg', 'F-signed-expired.jpg', 'G-signed-metadata.jpg', 'E-signed.tif',
        ];
        foreach ($signed as $name) {
            $stream = fopen(self::IMAGES . '/' . $name, 'rb');
            self::assertIsResource($stream);
            $report = (new \Provemark\C2paVerifier\Verifier\Verifier())->verify($stream)->toArray();
            fclose($stream);

            $new = array_filter(
                c2pa_check_manifest_findings($report),
                static fn (array $f): bool => in_array($f['category'], ['file_name', 'embedded_image'], true)
            );
            self::assertSame([], $new, $name);
        }
    }

    // --- AC4: fixture I, read by the verifier ---

    #[Test]
    public function ac4FixtureI(): void
    {
        require_once self::PLUGIN . '/include/autoload.php';
        c2pa_check_register_autoloader(self::PLUGIN . '/vendor/provemark/c2pa-verifier/src');
        $stream = fopen(self::IMAGES . '/I-signed-ingredient.jpg', 'rb');
        self::assertIsResource($stream);
        $report = (new \Provemark\C2paVerifier\Verifier\Verifier())->verify($stream)->toArray();
        fclose($stream);

        self::assertSame([
            self::f('embedded_image', 'manifest', 'ingredient.thumbnail'),
            self::f('file_name', 'ingredient_manifest', 'claim.title'),
            self::f('embedded_image', 'ingredient_manifest', 'claim.thumbnail'),
        ], c2pa_check_manifest_findings($report));
    }

    // --- AC5 ---

    #[Test]
    public function ac5OddShapesGiveNothingUnexpectedAndNoWarning(): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            self::assertSame([], self::findings([
                'urn:test:a' => ['ingredients' => 'not a list', 'title' => 'x.jpg'],
                'urn:test:b' => ['title' => '  ', 'thumbnail' => null, 'ingredients' => [
                    'not a map', 7, null, ['title' => ''], ['title' => ['x']], ['title' => 5], ['thumbnail' => null],
                ]],
                'urn:test:c' => 'not a map',
                'urn:test:d' => ['title' => false],
            ]));
            self::assertSame([
                self::f('embedded_image', 'manifest', 'ingredient.thumbnail'),
                self::f('embedded_image', 'ingredient_manifest', 'claim.thumbnail'),
            ], self::findings([
                'urn:test:a' => ['ingredients' => [['thumbnail' => 'odd']]],
                'urn:test:b' => ['thumbnail' => 'odd'],
            ]));
            self::assertSame([], c2pa_check_manifest_findings(['active_manifest' => 7, 'manifests' => 'x']));
        } finally {
            restore_error_handler();
        }
    }

    // --- AC7 ---

    #[Test]
    public function ac7NoTitleOrReferenceIsStored(): void
    {
        $json = json_encode(self::findings(['urn:test:b' => self::earlier(), 'urn:test:a' => self::active()]));

        self::assertIsString($json);
        foreach (['fictitious', 'portrait', 'jumbf', 'image/jpeg', 'urn:test'] as $value) {
            self::assertStringNotContainsString($value, $json);
        }
    }

    // --- AC6 ---

    #[Test]
    public function ac6TheRulesAreAtLeastVersionFour(): void
    {
        self::assertGreaterThanOrEqual(4, C2PA_CHECK_PRIVACY_RULES); // 5 since SPEC-017
    }
}
