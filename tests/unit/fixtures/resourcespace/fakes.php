<?php

declare(strict_types=1);

// SPEC-002 and SPEC-004 test fixture: stand-ins for the ResourceSpace functions the upload
// hook and the view hook call, with the signatures in tests/stubs/resourcespace.php. Loaded
// only in a separate test process, after FakeResourceSpace.php, which holds
// their state. Excluded from PHPStan, which reads the signatures from the
// stubs.

use C2paCheck\Tests\Unit\Fixtures\FakeResourceSpace;

/** debug() of ResourceSpace 11.0: when the log is on, it undoes the exception mode */
function debug($text): void
{
    if (($GLOBALS['debug_log'] ?? false) || ($GLOBALS['debug_log_override'] ?? false)) {
        FakeResourceSpace::$debugLines++;
        unset($GLOBALS['use_error_exception']);
    }
}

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
    if (!isset($GLOBALS['debug_log_override'])) {
        $GLOBALS['debug_log_override'] = FakeResourceSpace::$debugLog; // check_debug_log_override()
    }
    debug($sql);
    $mode = $GLOBALS['use_error_exception'] ?? null;
    if (str_contains($sql, 'resource_type_field')) {
        FakeResourceSpace::$valueQueries[] = ['sql' => $sql, 'exceptionMode' => $mode];
        if (
            FakeResourceSpace::$queryThrows
            || (FakeResourceSpace::$queryThrowsFor !== null && str_contains($sql, FakeResourceSpace::$queryThrowsFor))
        ) {
            throw new ErrorException('fake database failure');
        }
        return [['value' => FakeResourceSpace::$writableFields]];
    }
    if (str_contains($sql, 'information_schema') || str_starts_with($sql, 'SELECT file_extension value')) {
        FakeResourceSpace::$otherQueries[] = ['sql' => $sql, 'exceptionMode' => $mode, 'dbstruct' => $dbstruct];
        if (FakeResourceSpace::$queryThrowsFor !== null && str_contains($sql, FakeResourceSpace::$queryThrowsFor)) {
            throw new ErrorException('fake database failure');
        }
        return str_contains($sql, 'information_schema')
            ? c2pa_fake_columns()
            : [['value' => FakeResourceSpace::$extension]];
    }
    if (str_starts_with($sql, 'SELECT kind, sha256, content FROM c2pa_check_trust')) { // SPEC-035: before a check
        FakeResourceSpace::$otherQueries[] = ['sql' => $sql, 'exceptionMode' => $mode, 'dbstruct' => $dbstruct];
        if (FakeResourceSpace::$queryThrowsFor !== null && str_contains($sql, FakeResourceSpace::$queryThrowsFor)) {
            throw new ErrorException('fake database failure');
        }
        return FakeResourceSpace::$trustRows;
    }
    FakeResourceSpace::$queries[] = [
        'sql' => $sql,
        'parameters' => $parameters,
        'exceptionMode' => $mode,
        'dbstruct' => $dbstruct,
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
    if (str_contains($sql, 'FROM c2pa_check_review')) {
        return FakeResourceSpace::$reviewRows;
    }
    if (str_contains($sql, 'FROM c2pa_check_trust')) {
        return FakeResourceSpace::$trustRows;
    }
    if (str_contains($sql, 'FROM c2pa_check_privacy')) {
        return FakeResourceSpace::$privacyRows;
    }
    if (preg_match('/\bFROM resource\b/', $sql) === 1) {
        return FakeResourceSpace::$resourceRows;
    }
    return FakeResourceSpace::$selectRows;
}

function get_resource_access($resource)
{
    if (FakeResourceSpace::$accessThrows) {
        throw new ErrorException('fake database failure');
    }
    return FakeResourceSpace::$access;
}

function get_data_by_field($resource, $field, bool $flatten = true)
{
    return $field === 8 ? FakeResourceSpace::$titles[$resource] ?? '' : 'another field';
}

function generateFormToken($form_id): void
{
    echo '<input type="hidden" name="CSRFToken" value="fake">';
}

function checkperm($perm): bool
{
    return in_array($perm, FakeResourceSpace::$permissions, true);
}

/** The plugin's columns as information_schema gives them, without FakeResourceSpace::$missing. */
function c2pa_fake_columns(): array
{
    $rows = [];
    foreach (glob(__DIR__ . '/../../../../plugin/c2pa_check/dbstruct/table_*.txt') ?: [] as $file) {
        $table = substr(basename($file, '.txt'), strlen('table_'));
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $column = explode(',', $line)[0];
            if (!in_array($table . '.' . $column, FakeResourceSpace::$missing, true)) {
                $rows[] = ['t' => $table, 'c' => $column];
            }
        }
    }
    return $rows;
}

function CheckDBStruct($path, $verbose = false)
{
    debug('begin transaction');
    FakeResourceSpace::$structCalls[] = ['path' => $path, 'exceptionMode' => $GLOBALS['use_error_exception'] ?? null];
    if (FakeResourceSpace::$structAdds) {
        FakeResourceSpace::$missing = [];
    }
    if (FakeResourceSpace::$structThrows) {
        throw new ErrorException('fake: Duplicate column name');
    }
}

function db_rollback_transaction($name)
{
    debug('rollback transaction');
    FakeResourceSpace::$rollbacks[] = $name;
    return true;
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
    return match ($utilityname) {
        'exiftool' => FakeResourceSpace::$exiftool,
        'im-identify' => FakeResourceSpace::$identify,
        default => false,
    };
}

function get_temp_dir($asUrl = false, $uniqid = '')
{
    return FakeResourceSpace::$tempDir;
}

function collection_readable($collection)
{
    if (FakeResourceSpace::$queryThrows) {
        throw new ErrorException('fake database failure');
    }
    return FakeResourceSpace::$collections[$collection]['readable'] ?? false;
}

function get_collection($ref, $usecache = false)
{
    return isset(FakeResourceSpace::$collections[$ref])
        ? ['ref' => (string) $ref, 'name' => FakeResourceSpace::$collections[$ref]['name']] : false;
}

function i18n_get_translated($text, $i18n_split_keywords = true)
{
    return $text;
}

// ResourceSpace gives HTML, with the names it makes itself in the user's language
function i18n_get_collection_name($mixedcollection, $index = 'name')
{
    $name = $mixedcollection[$index] ?? '';
    return htmlspecialchars($name === 'Default Collection' ? 'Standard collectie' : $name, ENT_QUOTES | ENT_SUBSTITUTE);
}

final class PreparedStatementQuery // phpcs:ignore PSR1.Classes.ClassDeclaration.MissingNamespace
{
    public function __construct(public string $sql = '', public array $parameters = [])
    {
    }
}

/** include/render_functions.php: a permission with its box, here as [name|text|way|open or fixed]. */
function DrawOption($permission, $description, $reverse = false, $reload = false, $disabled = false): void
{
    echo '[' . $permission . '|' . $description . '|' . ($reverse ? 'reverse' : 'normal') . '|'
        . ($disabled ? 'fixed' : 'open') . ']';
}
