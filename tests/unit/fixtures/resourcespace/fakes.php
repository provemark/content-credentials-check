<?php

declare(strict_types=1);

// SPEC-002 and SPEC-004 test fixture: stand-ins for the ResourceSpace functions the upload
// hook and the view hook call, with the signatures in tests/stubs/resourcespace.php. Loaded
// only in a separate test process, after FakeResourceSpace.php, which holds
// their state. Excluded from PHPStan, which reads the signatures from the
// stubs.

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;

function ps_query(
    $sql,
    array $parameters = array(),
    $cache = "",
    $fetchrows = -1,
    $dbstruct = true,
    $logthis = 2,
    $reconnect = true,
    $fetch_specific_columns = false
): array {
    FakeResourceSpace::$queries[] = [
        'sql' => $sql,
        'parameters' => $parameters,
        'exceptionMode' => $GLOBALS['use_error_exception'] ?? null,
    ];
    if (
        FakeResourceSpace::$queryThrows
        || (FakeResourceSpace::$queryThrowsFor !== null && str_contains($sql, FakeResourceSpace::$queryThrowsFor))
        || (FakeResourceSpace::$queryThrowsForValue !== null
            && in_array(FakeResourceSpace::$queryThrowsForValue, $parameters, true))
    ) {
        throw new ErrorException('fake database failure');
    }
    if (!str_starts_with(ltrim($sql), 'SELECT')) {
        return [];
    }
    if (str_contains($sql, 'FROM c2pa_check_privacy')) {
        return FakeResourceSpace::$privacyRows;
    }
    if (preg_match('/\bFROM resource\b/', $sql) === 1) {
        return FakeResourceSpace::$resourceRows;
    }
    return FakeResourceSpace::$selectRows;
}

function checkperm($perm): bool
{
    return in_array($perm, FakeResourceSpace::$permissions, true);
}

function ps_value($query, $parameters, $default, $cache = "")
{
    if (str_contains($query, 'resource_type_field')) {
        FakeResourceSpace::$valueQueries[] = [
            'sql' => $query,
            'exceptionMode' => $GLOBALS['use_error_exception'] ?? null,
        ];
        if (
            FakeResourceSpace::$queryThrows
            || (FakeResourceSpace::$queryThrowsFor !== null && str_contains($query, FakeResourceSpace::$queryThrowsFor))
        ) {
            throw new ErrorException('fake database failure');
        }
        return FakeResourceSpace::$writableFields;
    }
    return FakeResourceSpace::$extension;
}

function get_resource_path(
    int $ref,
    bool $getfilepath,
    ?string $size = '',
    bool $generate = true,
    ?string $extension = 'jpg',
    bool $scramble = true,
    int $page = 1,
    bool $watermarked = false,
    ?string $file_modified = '',
    int $alternative = -1,
    bool $includemodified = true
): string {
    FakeResourceSpace::$paths[] = [$ref, $getfilepath, $size, $generate, $extension];
    return FakeResourceSpace::$path;
}

function get_utility_path(string $utilityname, &$checked_path = null): string|false
{
    return $utilityname === 'exiftool' ? FakeResourceSpace::$exiftool : false;
}
