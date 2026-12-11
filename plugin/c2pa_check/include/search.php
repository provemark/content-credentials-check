<?php

declare(strict_types=1);

// SPEC-024: the plugin's searches in ResourceSpace. Read-only.

/**
 * The query for a search that starts with "!c2pa", as ResourceSpace's
 * search_special() wants it. ResourceSpace's filter and joins are part of it:
 * they hold the rights of the user. A search that is not one of the plugin's,
 * or not an administrator's, finds nothing: ResourceSpace would find the
 * whole library (amendment 1).
 */
function c2pa_check_search_query(
    string $search,
    PreparedStatementQuery $select,
    PreparedStatementQuery $join,
    PreparedStatementQuery $filter,
): PreparedStatementQuery {
    $own = c2pa_check_search_allowed() ? c2pa_check_search_resources($search) : null;
    if ($own !== null && !c2pa_check_search_readable($own)) {
        $own = null; // AC7
    }
    // a subquery: ResourceSpace's filter names columns without their table
    $where = $own === null
        ? '1 = 0'
        : "TRIM(IFNULL(r.file_extension, '')) <> '' AND r.ref IN (" . $own['sql'] . ')';

    return new PreparedStatementQuery(
        'SELECT DISTINCT r.hit_count score, ' . $select->sql . ' FROM resource r ' . $join->sql
            . ' WHERE r.ref > 0 AND ' . $where
            . ($filter->sql === '' ? '' : ' AND (' . $filter->sql . ')')
            . ' [GROUP_BY_SQL] [ORDER_BY_SQL]', // filled in by search_special()
        array_merge($select->parameters, $join->parameters, $own['parameters'] ?? [], $filter->parameters)
    );
}

/**
 * Whether the plugin's searches are answered: for an administrator, in
 * ResourceSpace itself.
 */
function c2pa_check_search_allowed(): bool
{
    $shareKey = $GLOBALS['k'] ?? '';
    return $shareKey === '' && !defined('API_CALL') && checkperm('a');
}

/**
 * The numbers of the resources that a search asks for, as a query; null when
 * it is not one of the plugin's searches, or nothing can be found. No text
 * from the search is in it.
 *
 * @return array{sql: string, parameters: list<string>}|null
 */
function c2pa_check_search_resources(string $search): ?array
{
    require_once __DIR__ . '/levels.php';

    $word = preg_split('/\s/', trim($search), 2)[0] ?? '';
    $tables = 'SELECT v.resource FROM c2pa_check_verification v'
        . ' JOIN c2pa_check_privacy p ON p.resource = v.resource WHERE ';

    $verdict = ['!c2painvalid' => 'invalid', '!c2paexpired' => 'expired'][$word] ?? null;
    if ($verdict !== null) {
        return ['sql' => $tables . 'v.status = ?', 'parameters' => ['s', $verdict]];
    }

    $profile = c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null);
    $wanted = [];
    $higher = [];
    $level = ['!c2pahigh' => 'high', '!c2pamedium' => 'medium', '!c2palow' => 'low'][$word] ?? null;
    if ($level !== null) {
        foreach (C2PA_CHECK_LEVELS as $of) {
            if ($of === $level) {
                $wanted = c2pa_check_search_kinds($profile, $of);
                break;
            }
            array_push($higher, ...c2pa_check_search_kinds($profile, $of));
        }
    } else {
        foreach (array_keys(C2PA_CHECK_PROFILES['general']) as $kind) {
            if ($word === '!c2pakind:' . $kind) {
                $wanted = [$kind];
            }
        }
    }
    if ($wanted === []) {
        return null;
    }

    // findings as include/privacy.php writes them: {"category":"location",...}; compared as bytes, which is faster
    $any = static fn (array $kinds): string =>
        '(' . implode(' OR ', array_fill(0, count($kinds), 'LOCATE(?, CAST(p.findings AS BINARY)) > 0')) . ')';
    $parameters = [];
    foreach ([...$wanted, ...$higher] as $kind) {
        array_push($parameters, 's', '"category":"' . $kind . '"');
    }
    return [
        'sql' => $tables . "p.status = 'done' AND JSON_VALID(p.findings) AND " . $any($wanted)
            . ($higher === [] ? '' : ' AND NOT ' . $any($higher)),
        'parameters' => $parameters,
    ];
}

/**
 * @return list<string> the kinds of personal data of one level
 */
function c2pa_check_search_kinds(string $profile, string $level): array
{
    return array_keys(C2PA_CHECK_PROFILES[$profile] ?? [], $level, true);
}

/**
 * AC7: whether the plugin's tables can be read. ResourceSpace runs the search
 * itself, and would show an error instead of the page.
 *
 * @param array{sql: string, parameters: list<string>} $own
 */
function c2pa_check_search_readable(array $own): bool
{
    require_once __DIR__ . '/report_data.php';

    return c2pa_check_report_query(
        static fn (): array => c2pa_check_query($own['sql'] . ' LIMIT 0', $own['parameters'])
    ) !== null;
}
