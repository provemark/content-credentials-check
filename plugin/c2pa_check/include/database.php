<?php

declare(strict_types=1);

// SPEC-018: every query of the plugin, and the plugin's own tables. With
// ps_query()'s default, any failing query starts ResourceSpace's structure
// check, which ends the request with exit() when another request is doing
// the same; that cannot be caught, so it would end an upload.

/**
 * ps_query() without ResourceSpace's structure check: a failing query goes
 * straight to errorhandler(), which throws when $use_error_exception is set.
 * Every caller sets it, and catches.
 *
 * @param list<int|string|null> $parameters type, value, type, value, ...
 * @return array<mixed>
 */
function c2pa_check_query(string $sql, array $parameters = []): array
{
    return ps_query($sql, $parameters, '', -1, false);
}

/**
 * Whether the plugin's tables and columns are all there, after adding what
 * is missing. Compared once per request. When adding fails another request
 * may have been first, so what is there afterwards decides.
 *
 * CheckDBStruct() is given the plugin's own folder only, and sets no lock:
 * that is done by check_db_structs(), which is not called here. Never throws.
 */
function c2pa_check_tables_ready(): bool
{
    static $ready = null;
    if (is_bool($ready)) {
        return $ready;
    }

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        $ready = c2pa_check_tables_complete();
        if (!$ready) {
            try {
                CheckDBStruct(dirname(__DIR__) . '/dbstruct');
            } catch (Throwable) {
                db_rollback_transaction('CheckDBStruct'); // it began one
            }
            $GLOBALS['use_error_exception'] = true;
            $ready = c2pa_check_tables_complete();
        }
    } catch (Throwable) {
        $ready = false;
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
    return $ready;
}

/**
 * Whether every column in the plugin's dbstruct/ is in the database.
 */
function c2pa_check_tables_complete(): bool
{
    $expected = [];
    $parameters = [];
    foreach (glob(dirname(__DIR__) . '/dbstruct/table_*.txt') ?: [] as $file) {
        $table = substr(basename($file, '.txt'), strlen('table_'));
        array_push($parameters, 's', $table);
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $expected[] = strtolower($table . '.' . explode(',', $line)[0]);
        }
    }
    if ($expected === []) {
        return false;
    }

    $placeholders = implode(', ', array_fill(0, intdiv(count($parameters), 2), '?'));
    $rows = c2pa_check_query(
        'SELECT table_name t, column_name c FROM information_schema.columns'
            . " WHERE table_schema = DATABASE() AND table_name IN ($placeholders)",
        $parameters
    );
    $found = [];
    foreach ($rows as $row) {
        if (is_array($row) && is_string($row['t'] ?? null) && is_string($row['c'] ?? null)) {
            $found[] = strtolower($row['t'] . '.' . $row['c']);
        }
    }
    return array_diff($expected, $found) === [];
}
