<?php

declare(strict_types=1);

// Test fixture (SPEC-001 AC6, amendment 1): an installed verifier whose class
// version does not match the version in vendor/composer/installed.json.

namespace Provemark\C2paVerifier\Verifier;

final class Verifier
{
    public const string VERSION = '0.0.1';
}
