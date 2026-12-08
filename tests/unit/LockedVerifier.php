<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

/**
 * The verifier version pinned in plugin/c2pa_check/composer.lock, without the
 * leading "v" (SPEC-001 amendment 4): tests that read the installed version
 * compare it with this, so that an update changes AC8 and its test only.
 */
final class LockedVerifier
{
    private const LOCK = __DIR__ . '/../../plugin/c2pa_check/composer.lock';

    public static function version(): string
    {
        $lock = json_decode((string) file_get_contents(self::LOCK), true, 512, JSON_THROW_ON_ERROR);
        $packages = is_array($lock) && is_array($lock['packages'] ?? null) ? $lock['packages'] : [];
        foreach ($packages as $package) {
            if (is_array($package) && ($package['name'] ?? null) === 'provemark/c2pa-verifier') {
                $version = $package['version'] ?? null;
                if (is_string($version)) {
                    return ltrim($version, 'v');
                }
            }
        }
        throw new \RuntimeException('composer.lock does not pin provemark/c2pa-verifier');
    }
}
