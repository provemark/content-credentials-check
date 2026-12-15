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
 * Whether the plugin's searches are answered: for who may read what was
 * found (SPEC-034), in ResourceSpace itself.
 */
function c2pa_check_search_allowed(): bool
{
    require_once __DIR__ . '/permissions.php';

    return !defined('API_CALL') && c2pa_check_may_read();
}

/**
 * What a search asks for: a verdict, a level or a kind of personal data, by
 * this plugin's own name for it, or the resources that share a fingerprint
 * with a resource (SPEC-031 AC5); null when it is not one of its searches.
 *
 * @return array{'verdict'|'level'|'kind'|'same', string}|null
 */
function c2pa_check_search_asked(string $search): ?array
{
    require_once __DIR__ . '/levels.php';

    // ResourceSpace's search page puts a comma between words (refine_searchstring())
    $word = preg_split('/,?\s/', trim($search), 2)[0] ?? '';
    foreach (['invalid', 'expired'] as $verdict) {
        if ($word === '!c2pa' . $verdict) {
            return ['verdict', $verdict];
        }
    }
    foreach (C2PA_CHECK_LEVELS as $level) {
        if ($word === '!c2pa' . $level) {
            return ['level', $level];
        }
    }
    foreach (array_keys(C2PA_CHECK_PROFILES['general']) as $kind) {
        if ($word === '!c2pakind:' . $kind) {
            return ['kind', $kind];
        }
    }
    // a resource's number as ResourceSpace writes it; anything else finds nothing
    if (preg_match('/^!c2pasame:([1-9][0-9]{0,9})$/', $word, $match) === 1) {
        return ['same', $match[1]];
    }
    return null;
}

/**
 * AC6: what is searched for, in words; null when it is not one of the
 * plugin's searches.
 *
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_search_title(string $search, array $lang): ?string
{
    $asked = c2pa_check_search_asked($search);
    if ($asked === null) {
        return null;
    }
    [$by, $value] = $asked;
    $t = static fn (string $key): string => is_string($lang[$key] ?? null) ? $lang[$key] : $key;
    if ($by === 'same') {
        return str_replace('%s', $value, $t('c2pa_check_search_same'));
    }
    $prefix = ['verdict' => 'c2pa_check_report_verdict_', 'level' => 'c2pa_check_level_',
        'kind' => 'c2pa_check_category_'][$by];
    return str_replace(
        '%s',
        $t($prefix . $value),
        $t($by === 'verdict' ? 'c2pa_check_search_credentials' : 'c2pa_check_search_personal')
    );
}

/**
 * The numbers of the resources that a search asks for, as a query; null when
 * it is not one of the plugin's searches, or nothing can be found. No text
 * from the search is in it.
 *
 * @return array{sql: string, parameters: list<int|string>}|null
 */
function c2pa_check_search_resources(string $search): ?array
{
    require_once __DIR__ . '/levels.php';

    [$by, $value] = c2pa_check_search_asked($search) ?? ['', ''];
    if ($by === 'same') {
        return c2pa_check_search_same((int) $value);
    }
    $tables = 'SELECT v.resource FROM c2pa_check_verification v'
        . ' JOIN c2pa_check_privacy p ON p.resource = v.resource WHERE ';

    if ($by === 'verdict') {
        return ['sql' => $tables . 'v.status = ?', 'parameters' => ['s', $value]];
    }

    $profile = c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null);
    $wanted = [];
    $higher = [];
    if ($by === 'level') {
        foreach (C2PA_CHECK_LEVELS as $of) {
            if ($of === $value) {
                $wanted = c2pa_check_search_kinds($profile, $of);
                break;
            }
            array_push($higher, ...c2pa_check_search_kinds($profile, $of));
        }
    } elseif ($by === 'kind') {
        $wanted = [$value];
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
 * @param array{sql: string, parameters: list<int|string>} $own
 */
function c2pa_check_search_readable(array $own): bool
{
    require_once __DIR__ . '/report_data.php';

    return c2pa_check_report_query(
        static fn (): array => c2pa_check_query($own['sql'] . ' LIMIT 0', $own['parameters'])
    ) !== null;
}

/**
 * SPEC-031 AC5: the resources that share a fingerprint with $ref, under this
 * installation's key; null without a usable key (AC7). The fingerprints
 * themselves stay in the database.
 *
 * @return array{sql: string, parameters: list<int|string>}|null
 */
function c2pa_check_search_same(int $ref): ?array
{
    require_once __DIR__ . '/linkability.php';
    require_once __DIR__ . '/link_data.php';

    $key = c2pa_check_link_key($GLOBALS['scramble_key'] ?? null);
    if ($key === null) {
        return null;
    }
    return [
        'sql' => 'SELECT o.resource ' . C2PA_CHECK_LINK_SAME . ' AND o.resource <> m.resource',
        'parameters' => ['i', $ref, 's', $key['id']],
    ];
}
