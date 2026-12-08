<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-001 amendment 2, AC14: the plugin is active for every user or for
 * none. ResourceSpace reads `disable_group_select` from the YAML
 * (include/plugin_functions.php, get_plugin_yaml(); default 0) and loads a
 * plugin for all users when it is set (include/boot.php).
 */
#[Group('SPEC-001')]
final class PluginYamlTest extends TestCase
{
    #[Test]
    public function ac14DisablesGroupSelection(): void
    {
        $yaml = (string) file_get_contents(__DIR__ . '/../../plugin/c2pa_check/c2pa_check.yaml');

        self::assertSame(1, preg_match_all('/^disable_group_select:\s*(.*?)\s*$/m', $yaml, $m));
        self::assertSame('1', $m[1][0]);
    }
}
