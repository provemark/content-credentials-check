<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit\Fixtures;

/**
 * SPEC-002 and SPEC-004 test fixture: what the fake ResourceSpace functions in fakes.php
 * return, and what they were called with.
 */
final class FakeResourceSpace
{
    public static string $extension = 'jpg';
    public static string $path = '';
    public static bool $queryThrows = false;
    /** @var string|false what get_utility_path('exiftool') returns */
    public static string|false $exiftool = false;
    /** @var string|false what get_utility_path('im-identify') returns (SPEC-027) */
    public static string|false $identify = false;
    /** what get_temp_dir() returns (SPEC-027) */
    public static string $tempDir = '';
    /** @var list<array<string, string|null>> what a SELECT returns */
    public static array $selectRows = [];
    /** @var list<array<string, string|null>> what a SELECT from c2pa_check_privacy returns */
    public static array $privacyRows = [];
    /** @var list<array<string, string|null>> what a SELECT from resource returns */
    public static array $resourceRows = [];
    /** a query whose SQL contains this throws (null: none) */
    public static ?string $queryThrowsFor = null;
    /** SPEC-016: a query with this parameter throws (null: none) */
    public static ?string $queryThrowsForValue = null;
    /** @var list<string> permissions checkperm() grants */
    public static array $permissions = [];
    /** SPEC-005 AC9: what ps_value() returns for the count of writable mapped fields */
    public static string $writableFields = '0';
    /** @var list<array{sql: string, exceptionMode: mixed}> queries of resource_type_field, apart from $queries */
    public static array $valueQueries = [];
    /** @var list<array{sql: string, parameters: array<int, mixed>, exceptionMode: mixed, dbstruct: mixed}> */
    public static array $queries = [];
    /** @var list<array{int, bool, string|null, bool, string|null}> */
    public static array $paths = [];

    /** @var list<array{sql: string, exceptionMode: mixed, dbstruct: mixed}> queries of information_schema and of the
     *     file extension, apart from $queries */
    public static array $otherQueries = [];
    /** @var list<string> SPEC-018: the plugin's columns ("table.column") that are not in the database */
    public static array $missing = [];
    /** SPEC-018: whether CheckDBStruct() fails */
    public static bool $structThrows = false;
    /** SPEC-018: whether the missing columns are there after CheckDBStruct(), also when it fails */
    public static bool $structAdds = true;
    /** @var list<array{path: string, exceptionMode: mixed}> CheckDBStruct() calls */
    public static array $structCalls = [];
    /** @var list<string> db_rollback_transaction() calls */
    public static array $rollbacks = [];

    /** @var list<array<string, string|null>> SPEC-022: what a SELECT from c2pa_check_review returns */
    public static array $reviewRows = [];

    /** @var list<array<string, mixed>> rows of c2pa_check_trust (SPEC-035) */
    public static array $trustRows = [];
    /** SPEC-022: what get_resource_access() returns */
    public static mixed $access = 0;
    /** SPEC-022: whether get_resource_access() fails */
    public static bool $accessThrows = false;

    /** @var array<int, string> SPEC-033: the titles that get_data_by_field() returns */
    public static array $titles = [];

    /** @var array<int, array{name: string|null, readable: bool}> SPEC-020: the collections */
    public static array $collections = [];

    /** SPEC-018: whether ResourceSpace finds its debug log switched on for this user */
    public static bool $debugLog = false;
    /** SPEC-018: lines written to the debug log */
    public static int $debugLines = 0;

    public static function reset(string $path): void
    {
        self::$extension = 'jpg';
        self::$path = $path;
        self::$queryThrows = false;
        self::$exiftool = escapeshellarg('exiftool');
        self::$identify = escapeshellarg('identify');
        self::$tempDir = sys_get_temp_dir();
        self::$selectRows = [];
        self::$collections = [];
        self::$titles = [];
        self::$reviewRows = [];
        self::$trustRows = [];
        self::$access = 0;
        self::$accessThrows = false;
        self::$privacyRows = [];
        self::$resourceRows = [];
        self::$queryThrowsFor = null;
        self::$queryThrowsForValue = null;
        self::$permissions = [];
        self::$queries = [];
        self::$paths = [];
        self::$writableFields = '0';
        self::$valueQueries = [];
        self::$otherQueries = [];
        self::$missing = [];
        self::$structThrows = false;
        self::$structAdds = true;
        self::$structCalls = [];
        self::$rollbacks = [];
        self::$debugLog = false;
        self::$debugLines = 0;
    }
}
