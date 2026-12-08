<?php

declare(strict_types=1);

// Test fixture (SPEC-001 AC6): the verifier class, loaded from a location
// outside the plugin before the plugin's own check runs.

namespace Provemark\C2paVerifier\Verifier;

final class Verifier
{
    public const string VERSION = '0.12.1';
}
