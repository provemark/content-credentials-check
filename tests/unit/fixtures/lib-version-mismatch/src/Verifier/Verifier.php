<?php

declare(strict_types=1);

// Test fixture (SPEC-001 AC6): a bundled verifier whose class version does
// not match the VERSION file next to it.

namespace Provemark\C2paVerifier\Verifier;

final class Verifier
{
    public const string VERSION = '0.0.1';
}
