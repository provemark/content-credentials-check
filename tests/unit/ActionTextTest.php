<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-028 step 4: an action's description, in any manifest, as the
 * category action_text. Reports are shaped as the verifier's toArray()
 * gives them; the shape of the active manifest's action is that of the
 * Pixel 10 file of the verifier's corpus (measured 2026-12-13, counts only);
 * texts are fictitious.
 *
 * @phpstan-type Finding array{category: string, where: string, item: string}
 */
#[Group('SPEC-028')]
#[RunTestsInSeparateProcesses]
final class ActionTextTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const IMAGES = __DIR__ . '/../fixtures/images';

    protected function setUp(): void
    {
        require_once self::PLUGIN . '/include/verification.php';
        require_once self::PLUGIN . '/include/privacy.php';
    }

    /** @return Finding */
    private static function f(string $where): array
    {
        return ['category' => 'action_text', 'where' => $where, 'item' => 'action.description'];
    }

    /**
     * @param list<mixed> $actions
     * @return array<string, mixed>
     */
    private static function actions(array $actions, string $label = 'c2pa.actions.v2'): array
    {
        return ['label' => $label, 'data' => ['actions' => $actions]];
    }

    /**
     * @param list<mixed> $active the active manifest's assertions
     * @param list<mixed> $earlier an earlier manifest's assertions
     * @return list<Finding>
     */
    private static function findings(array $active, array $earlier = []): array
    {
        return c2pa_check_manifest_findings(['active_manifest' => 'urn:test:a', 'manifests' => [
            'urn:test:a' => ['assertions' => $active, 'label' => 'urn:test:a'],
            'urn:test:b' => ['assertions' => $earlier, 'label' => 'urn:test:b'],
        ]]);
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

    // --- AC3 ---

    #[Test]
    public function ac3ATextInTheActiveManifest(): void
    {
        $camera = self::actions([['action' => 'c2pa.created',
            'digitalSourceType' => 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture',
            'description' => 'Test camera text (fictitious)']]);

        self::assertSame([self::f('manifest')], self::findings([$camera]));
    }

    #[Test]
    public function ac3ATextInAnEarlierManifest(): void
    {
        $edited = self::actions([['action' => 'c2pa.opened'],
            ['action' => 'c2pa.edited', 'description' => 'Retouched for Test Person (fictitious)']], 'c2pa.actions');

        self::assertSame([self::f('ingredient_manifest')], self::findings([], [$edited]));
    }

    #[Test]
    public function ac3BothPlacesAndEveryInstanceOfTheAssertion(): void
    {
        $text = [['action' => 'c2pa.edited', 'description' => 'Test text (fictitious)']];

        $active = [self::actions([['action' => 'c2pa.opened']]), self::actions($text, 'c2pa.actions__1')];
        $earlier = [self::actions($text, 'c2pa.actions.v2__2'), self::actions($text)];

        self::assertSame([self::f('manifest'), self::f('ingredient_manifest')], self::findings($active, $earlier));
    }

    #[Test]
    public function ac3NoTextGivesNothing(): void
    {
        foreach ([null, '', '   ', 3, ['x'], true] as $description) {
            $action = ['action' => 'c2pa.edited'] + ($description === null ? [] : ['description' => $description]);
            self::assertSame([], self::findings([self::actions([$action])]), var_export($description, true));
        }
    }

    #[Test]
    public function ac3ADescriptionOutsideAnActionsAssertionGivesNothing(): void
    {
        $other = ['label' => 'c2pa.ingredient.v3', 'data' => ['actions' => [['description' => 'Test (fictitious)']]]];
        $softwareAgent = self::actions([['action' => 'c2pa.edited',
            'softwareAgent' => ['name' => 'Test App'], 'parameters' => ['description' => 'Test (fictitious)']]]);

        self::assertSame([], self::findings([$other, $softwareAgent]));
    }

    #[Test]
    public function ac3TheFixturesGiveTheirTextsOnlyInK(): void
    {
        self::assertContains(self::f('ingredient_manifest'), self::fixture('K-signed-earlier-signer.jpg'));
        self::assertNotContains(self::f('manifest'), self::fixture('K-signed-earlier-signer.jpg'));
        $files = ['C-signed.jpg', 'D-signed-personal.jpg', 'G-signed-metadata.jpg', 'I-signed-ingredient.jpg',
            'J-signed-people-places.jpg', 'L-signed-redacted-thumbnail.jpg'];
        foreach ($files as $file) {
            self::assertNotContains('action_text', array_column(self::fixture($file), 'category'), $file);
        }
    }

    // --- AC6 ---

    #[Test]
    public function ac6OddShapesGiveNothingAndNoWarning(): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            $odd = [
                ['label' => 'c2pa.actions.v2', 'data' => ['actions' => 'Test text']],
                ['label' => 'c2pa.actions.v2', 'data' => 'Test text'],
                ['label' => 'c2pa.actions', 'data' => ['actions' => ['Test text', null, 3]]],
                ['label' => 'c2pa.actions'],
                self::actions([['description' => 'Test text (fictitious)']], 'c2pa.actionsX'),
            ];
            self::assertSame([], self::findings($odd, $odd));
        } finally {
            restore_error_handler();
        }
    }

    // --- AC8 ---

    #[Test]
    public function ac8NoTextIsStoredInTheFindings(): void
    {
        $json = (string) json_encode(self::fixture('K-signed-earlier-signer.jpg'));

        self::assertStringNotContainsString('Retouched', $json);
    }
}
