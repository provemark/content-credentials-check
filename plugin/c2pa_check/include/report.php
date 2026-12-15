<?php

declare(strict_types=1);

// SPEC-006: the report for administrators, built from the stored rows and
// rendered as HTML and CSV. Pure: no ResourceSpace function is called here;
// pages/report.php reads the rows (include/report_data.php) and prints.

const C2PA_CHECK_REPORT_VERDICTS = ['trusted', 'valid', 'expired', 'invalid', 'none', 'unsupported', 'error'];
// rights: SPEC-003 amendment 1; maker_note, embedded_image: SPEC-014; file_name: SPEC-015;
// place, depicted_person: SPEC-017; after_image: SPEC-021; earlier_signer, action_text: SPEC-028
const C2PA_CHECK_REPORT_CATEGORIES = [
    'location', 'place', 'device_serial', 'person_name', 'depicted_person', 'contact', 'rights', 'maker_note',
    'embedded_image', 'after_image', 'file_name', 'identity', 'earlier_signer', 'action_text',
];
const C2PA_CHECK_REPORT_PLACES = ['file', 'manifest', 'ingredient_manifest'];

/**
 * Counts and the list from the checked resources' rows (ps_query() shape:
 * ref, status, pstatus, findings, geo_lat, geo_long, verified_at). A row
 * without a positive numeric ref is skipped. An unknown verdict counts as
 * "error"; a privacy row that cannot be read lists the resource as "error"
 * (SPEC-006 AC7). Unknown findings entries are ignored.
 *
 * SPEC-010: 'list' keeps the first $keep listed resources only; 'listed'
 * counts them all; $onListed, if given, receives every listed resource as
 * it is found (for the CSV).
 *
 * SPEC-019: each listed resource has a level, the highest of its findings in
 * $profile; null: listed for its verdict only. With $only, 'list', 'listed'
 * and $onListed have the resources of that level only; the counts do not
 * change.
 *
 * SPEC-022: a row with a 'reviewed_at' has a mark that counts (see
 * c2pa_check_report_rows_marked()). 'to_review' and 'reviewed' count the
 * listed resources, of the level asked for; $review "open" or "reviewed"
 * limits 'list', 'listed' and $onListed to those.
 *
 * @param iterable<mixed> $rows
 * @param (callable(array{ref: int, verdict: string, places: array<string, list<string>>, map: bool,
 *     checked_at: string, level?: string|null, reviewed_at?: string}): void)|null $onListed
 * @return array{
 *     verdicts: array<string, int>,
 *     categories: array<string, array{file: int, credentials: int}>,
 *     map: int,
 *     levels: array<string, int>,
 *     list: list<array{ref: int, verdict: string, places: array<string, list<string>>, map: bool,
 *         checked_at: string, level?: string|null, reviewed_at?: string}>,
 *     listed: int,
 *     to_review: int,
 *     reviewed: int
 * }
 */
function c2pa_check_report_build(
    iterable $rows,
    int $keep = PHP_INT_MAX,
    ?callable $onListed = null,
    string $profile = 'general',
    ?string $only = null,
    string $review = 'all',
): array {
    require_once __DIR__ . '/levels.php';

    /** @var array<string, int> $levels */
    $levels = array_fill_keys(C2PA_CHECK_LEVELS, 0);
    /** @var array<string, int> $verdicts */
    $verdicts = array_fill_keys(C2PA_CHECK_REPORT_VERDICTS, 0);
    /** @var array<string, int> $inFile */
    $inFile = array_fill_keys(C2PA_CHECK_REPORT_CATEGORIES, 0);
    $inCredentials = $inFile;
    $map = 0;
    $list = [];
    $listed = 0;
    $toReview = 0;
    $reviewed = 0;

    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $ref = $row['ref'] ?? null;
        if (!is_numeric($ref) || (int) $ref <= 0) {
            continue;
        }
        ['verdict' => $verdict, 'shown' => $shown, 'places' => $places, 'map' => $mapped, 'listed' => $isListed]
            = c2pa_check_report_row($row);
        $verdicts[$verdict]++;
        foreach ($places as $category => $where) {
            if (in_array('file', $where, true)) {
                $inFile[$category]++;
            }
            if (array_diff($where, ['file']) !== []) {
                $inCredentials[$category]++;
            }
        }
        if ($mapped) {
            $map++;
        }

        $level = c2pa_check_level($profile, array_keys($places));
        if ($level !== null) {
            $levels[$level]++;
        }

        if ($isListed && ($only === null || $level === $only)) {
            $reviewedAt = is_string($row['reviewed_at'] ?? null) ? $row['reviewed_at'] : '';
            if ($reviewedAt === '') {
                $toReview++;
            } else {
                $reviewed++;
            }
            if ($review !== 'all' && ($review === 'reviewed') !== ($reviewedAt !== '')) {
                continue;
            }
            $checkedAt = $row['verified_at'] ?? null;
            $item = [
                'ref' => (int) $ref,
                'verdict' => $shown,
                'places' => $places,
                'map' => $mapped,
                'checked_at' => is_string($checkedAt)
                    && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $checkedAt) === 1 ? $checkedAt : '',
                'level' => $level,
                'reviewed_at' => $reviewedAt,
            ];
            $listed++;
            if (count($list) < $keep) {
                $list[] = $item;
            }
            if ($onListed !== null) {
                $onListed($item);
            }
        }
    }

    $categories = [];
    foreach (C2PA_CHECK_REPORT_CATEGORIES as $category) {
        $categories[$category] = ['file' => $inFile[$category] ?? 0, 'credentials' => $inCredentials[$category] ?? 0];
    }
    return ['verdicts' => $verdicts, 'categories' => $categories, 'map' => $map, 'levels' => $levels,
        'list' => $list, 'listed' => $listed, 'to_review' => $toReview, 'reviewed' => $reviewed];
}

/**
 * What one row says: its verdict, the verdict as it is listed ("error" when
 * the privacy row cannot be read), the findings, whether the map position has
 * been copied, and whether the report lists it.
 *
 * @param array<array-key, mixed> $row
 * @return array{verdict: string, shown: string, places: array<string, list<string>>, map: bool, listed: bool}
 */
function c2pa_check_report_row(array $row): array
{
    $status = $row['status'] ?? null;
    $verdict = is_string($status) && in_array($status, C2PA_CHECK_REPORT_VERDICTS, true) ? $status : 'error';
    [$places, $broken] = c2pa_check_report_places($row['pstatus'] ?? null, $row['findings'] ?? null);
    $shown = $broken ? 'error' : $verdict;
    $mapped = in_array('file', $places['location'] ?? [], true)
        && is_numeric($row['geo_lat'] ?? null) && is_numeric($row['geo_long'] ?? null);
    return [
        'verdict' => $verdict,
        'shown' => $shown,
        'places' => $places,
        'map' => $mapped,
        'listed' => in_array($shown, ['invalid', 'expired', 'error'], true) || $places !== [],
    ];
}

/**
 * SPEC-010: the report built from pages of rows, read by
 * $page(afterRef, limit) in ascending ref order, each page after the highest
 * ref of the previous one, until a page is shorter than $pageSize. Null when
 * a page cannot be read (null), or a full page holds no usable ref: then
 * nothing of it counts (AC4).
 *
 * @param callable(int, int): (array<mixed>|null) $page
 * @param (callable(array{ref: int, verdict: string, places: array<string, list<string>>, map: bool,
 *     checked_at: string, level?: string|null, reviewed_at?: string}): void)|null $onListed
 * @return array{
 *     verdicts: array<string, int>,
 *     categories: array<string, array{file: int, credentials: int}>,
 *     map: int,
 *     levels: array<string, int>,
 *     list: list<array{ref: int, verdict: string, places: array<string, list<string>>, map: bool,
 *         checked_at: string, level?: string|null, reviewed_at?: string}>,
 *     listed: int,
 *     to_review: int,
 *     reviewed: int
 * }|null
 */
function c2pa_check_report_stream(
    callable $page,
    int $pageSize,
    int $keep,
    ?callable $onListed = null,
    string $profile = 'general',
    ?string $only = null,
    string $review = 'all',
): ?array {
    $pageSize = max($pageSize, 1);
    $failed = false;
    $rows = (static function () use ($page, $pageSize, &$failed): \Generator {
        $after = 0;
        while (true) {
            $rows = $page($after, $pageSize);
            if (!is_array($rows)) {
                $failed = true;
                return;
            }
            $highest = $after;
            foreach ($rows as $row) {
                yield $row;
                $ref = is_array($row) ? ($row['ref'] ?? null) : null;
                if (is_numeric($ref) && (int) $ref > $highest) {
                    $highest = (int) $ref;
                }
            }
            if (count($rows) < $pageSize) {
                return;
            }
            if ($highest <= $after) {
                $failed = true;
                return;
            }
            $after = $highest;
        }
    })();

    $report = c2pa_check_report_build($rows, $keep, $onListed, $profile, $only, $review);
    return $failed ? null : $report;
}

/**
 * Category => places, in the fixed orders, and whether the row is broken.
 * Status "error" (the scan failed and said so) is not broken: no findings.
 *
 * @return array{array<string, list<string>>, bool}
 */
function c2pa_check_report_places(mixed $status, mixed $findings): array
{
    if ($status === 'error') {
        return [[], false];
    }
    if ($status !== 'done' || !is_string($findings)) {
        return [[], true];
    }
    $data = json_decode($findings, true);
    if (!is_array($data) || !array_is_list($data)) {
        return [[], true];
    }
    $found = [];
    foreach ($data as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $category = $entry['category'] ?? null;
        $where = $entry['where'] ?? null;
        if (
            is_string($category) && in_array($category, C2PA_CHECK_REPORT_CATEGORIES, true)
            && is_string($where) && in_array($where, C2PA_CHECK_REPORT_PLACES, true)
        ) {
            $found[$category][$where] = true;
        }
    }
    $places = [];
    foreach (C2PA_CHECK_REPORT_CATEGORIES as $category) {
        if (isset($found[$category])) {
            $places[$category] = array_values(array_filter(
                C2PA_CHECK_REPORT_PLACES,
                static fn (string $p): bool => isset($found[$category][$p])
            ));
        }
    }
    return [$places, false];
}

/**
 * "location:file+manifest;person_name:file".
 *
 * @param array<string, list<string>> $places
 */
function c2pa_check_report_places_text(array $places): string
{
    $parts = [];
    foreach ($places as $category => $where) {
        $parts[] = $category . ':' . implode('+', $where);
    }
    return implode(';', $parts);
}

/**
 * The summary. $scope null: the scope query failed, so those numbers are
 * not shown.
 *
 * @param array{in_scope: int, checked: int, not_checked: int, without_file: int}|null $scope
 * @param array{verdicts: array<string, int>, categories: array<string, array{file: int, credentials: int}>,
 *     map: int, levels: array<string, int>, list: list<mixed>} $report
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_report_summary(?array $scope, array $report, array $lang): string
{
    require_once __DIR__ . '/levels.php';

    $t = static fn (string $key): string => htmlspecialchars(
        is_string($lang[$key] ?? null) ? $lang[$key] : $key,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $cell = static fn (string $key, int $value): string => '<td data-count="' . $key . '">' . $value . '</td>';

    $html = '<div class="c2pa-check-report-summary" data-c2pa-report="'
        . ($scope === null ? 'unreadable' : 'ok') . '">';
    if ($scope === null) {
        $html .= '<p>' . $t('c2pa_check_report_scope_unreadable') . '</p>';
    } else {
        $html .= '<table class="InfoTable">';
        foreach (['in_scope', 'checked', 'not_checked', 'without_file'] as $key) {
            $html .= '<tr><th>' . $t('c2pa_check_report_' . $key) . '</th>' . $cell($key, $scope[$key]) . '</tr>';
        }
        $html .= '</table>';
    }

    $html .= '<h2>' . $t('c2pa_check_report_verdicts') . '</h2><table class="InfoTable">';
    foreach (C2PA_CHECK_REPORT_VERDICTS as $verdict) {
        $html .= '<tr><th>' . $t('c2pa_check_report_verdict_' . $verdict) . '</th>'
            . $cell('verdict-' . $verdict, $report['verdicts'][$verdict] ?? 0) . '</tr>';
    }
    $html .= '</table>';

    $html .= '<h2>' . $t('c2pa_check_report_personal_data') . '</h2><table class="InfoTable"><tr><th></th>'
        . '<th>' . $t('c2pa_check_report_in_file') . '</th>'
        . '<th>' . $t('c2pa_check_report_in_credentials') . '</th></tr>';
    foreach (C2PA_CHECK_REPORT_CATEGORIES as $category) {
        $counts = $report['categories'][$category] ?? ['file' => 0, 'credentials' => 0];
        $html .= '<tr><th>' . $t('c2pa_check_category_' . $category) . '</th>'
            . $cell($category . '-file', $counts['file'])
            . $cell($category . '-credentials', $counts['credentials']) . '</tr>';
    }
    $html .= '<tr><th>' . $t('c2pa_check_report_map') . '</th>' . $cell('map', $report['map'])
        . '<td></td></tr></table>';

    $html .= '<h2>' . $t('c2pa_check_report_levels') . '</h2><p>' . $t('c2pa_check_level_note') . '</p>'
        . '<table class="InfoTable">';
    foreach (C2PA_CHECK_LEVELS as $level) {
        $html .= '<tr><th>' . $t('c2pa_check_level_' . $level) . '</th>'
            . $cell('level-' . $level, $report['levels'][$level] ?? 0) . '</tr>';
    }
    $html .= '</table></div>';

    return $html;
}

/**
 * The list: at most $max rows, with the total and a link to the CSV.
 *
 * @param list<array{ref: int, verdict: string, places: array<string, list<string>>, map: bool,
 *     checked_at: string, level?: string|null, reviewed_at?: string}> $list
 * @param array<array-key, mixed> $lang
 * @param int|null $total all listed resources (SPEC-010: $list may hold the first ones only); null: count($list)
 * @param string|null $only SPEC-019: the level that $list is limited to; null: none
 * @param string $reportUrl the report page, for the choice of a level; '': no choice is shown
 * @param array{chosen: string, to_review: int, reviewed: int}|null $review SPEC-022: the choice of what has been
 *     reviewed; null: it is not known, and no choice is shown
 * @param string $searchUrl SPEC-024: ResourceSpace's search, up to what is searched for; '': no link to it
 */
function c2pa_check_report_rows(
    array $list,
    array $lang,
    int $max,
    string $viewUrl,
    string $csvUrl,
    ?int $total = null,
    ?string $only = null,
    string $reportUrl = '',
    ?array $review = null,
    string $searchUrl = '',
): string {
    require_once __DIR__ . '/levels.php';

    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e(is_string($lang[$key] ?? null) ? $lang[$key] : $key);
    $total ??= count($list);
    $shown = array_slice($list, 0, max($max, 0));
    $chosen = $review['chosen'] ?? 'open';
    // an address with a level and a choice of what has been reviewed; nothing for what the page begins with
    $address = static function (string $url, string $level, string $choice): string {
        foreach (['level' => $level, 'review' => $choice === 'open' ? '' : $choice] as $name => $value) {
            if ($value !== '') {
                $url .= (str_contains($url, '?') ? '&' : '?') . $name . '=' . $value;
            }
        }
        return $url;
    };
    $csvUrl = $address($csvUrl, $only ?? '', $chosen);

    $html = '<div class="c2pa-check-report-list" data-total="' . $total . '" data-shown="' . count($shown) . '">'
        . '<h2>' . $t('c2pa_check_report_list_title') . '</h2>'
        . '<p>' . $e(str_replace(
            ['%shown', '%total'],
            [(string) count($shown), (string) $total],
            is_string($lang['c2pa_check_report_shown'] ?? null) ? $lang['c2pa_check_report_shown'] : '%shown / %total'
        ))
        . ' <a href="' . $e($csvUrl) . '">' . $t('c2pa_check_report_csv') . '</a></p>';

    if ($reportUrl !== '') {
        $choices = ['' => $t('c2pa_check_report_all')];
        foreach (C2PA_CHECK_LEVELS as $level) {
            $choices[$level] = $t('c2pa_check_level_' . $level);
        }
        $links = [];
        foreach ($choices as $level => $name) {
            $links[] = $level === ($only ?? '')
                ? '<strong data-c2pa-chosen="' . ($level === '' ? 'all' : $level) . '">' . $name . '</strong>'
                : '<a href="' . $e($address($reportUrl, $level, $chosen)) . '">' . $name . '</a>';
        }
        $html .= '<p>' . $t('c2pa_check_report_col_level') . ': ' . implode(' | ', $links) . '</p>';

        if ($only !== null && $searchUrl !== '') {
            $html .= '<p><a href="' . $e($searchUrl . '%21c2pa' . $only) . '">' . $t('c2pa_check_search_link')
                . '</a> ' . $t('c2pa_check_search_note') . '</p>';
        }

        if ($review !== null) {
            $numbers = ['open' => $review['to_review'], 'reviewed' => $review['reviewed'],
                'all' => $review['to_review'] + $review['reviewed']];
            $links = [];
            foreach ($numbers as $choice => $number) {
                $name = $t('c2pa_check_review_' . $choice) . ' (' . $number . ')';
                $links[] = $choice === $chosen
                    ? '<strong data-c2pa-review-chosen="' . $choice . '">' . $name . '</strong>'
                    : '<a href="' . $e($address($reportUrl, $only ?? '', $choice)) . '">' . $name . '</a>';
            }
            $html .= '<p>' . implode(' | ', $links) . '</p>';
        }
    }

    if ($shown === []) {
        if ($review !== null && $review['to_review'] + $review['reviewed'] > 0) {
            return $html . '</div>'; // the choice above says where they are
        }
        return $html . '<p>' . $t($only === null ? 'c2pa_check_report_nothing' : 'c2pa_check_report_nothing_level')
            . '</p></div>';
    }

    $html .= '<table class="InfoTable"><tr><th>' . $t('c2pa_check_report_col_resource') . '</th><th>'
        . $t('c2pa_check_report_col_verdict') . '</th><th>' . $t('c2pa_check_report_col_level') . '</th><th>'
        . $t('c2pa_check_privacy_title') . '</th><th>'
        . $t('c2pa_check_report_col_map') . '</th><th>' . $t('c2pa_check_report_col_checked_at') . '</th></tr>';
    foreach ($shown as $item) {
        $ref = (string) $item['ref'];
        $level = $item['level'] ?? '';
        $badge = $level === '' ? '' : '<span class="c2pa-check-level" data-c2pa-level="' . $level . '">'
            . $t('c2pa_check_level_' . $level) . '</span>';
        $lines = [];
        foreach ($item['places'] as $category => $where) {
            $lines[] = $t('c2pa_check_category_' . $category) . ': '
                . implode(', ', array_map(
                    static fn (string $p): string => $t(c2pa_check_where_key($category, $p)),
                    $where
                ));
        }
        $html .= '<tr data-resource="' . $ref . '" data-verdict="' . $e($item['verdict'])
            . '" data-map="' . ($item['map'] ? 'yes' : 'no')
            . '" data-places="' . $e(c2pa_check_report_places_text($item['places'])) . '">'
            . '<td><a href="' . $e($viewUrl . $ref) . '">' . $ref . '</a></td>'
            . '<td>' . $t('c2pa_check_report_verdict_' . $item['verdict']) . '</td>'
            . '<td data-level="' . $level . '">' . $badge . '</td>'
            . '<td>' . implode('<br>', $lines) . '</td>'
            . '<td>' . $t($item['map'] ? 'c2pa_check_report_yes' : 'c2pa_check_report_no') . '</td>'
            . '<td>' . $e($item['checked_at']) . '</td></tr>';
    }
    return $html . '</table></div>';
}

/**
 * The list as CSV (RFC 4180, CRLF), with a header line. A cell that would
 * start like a spreadsheet formula gets a leading apostrophe.
 *
 * @param list<array{ref: int, verdict: string, places: array<string, list<string>>, map: bool,
 *     checked_at: string, level?: string|null, reviewed_at?: string}> $list
 */
function c2pa_check_report_csv(array $list): string
{
    $csv = c2pa_check_report_csv_header();
    foreach ($list as $item) {
        $csv .= c2pa_check_report_csv_line($item);
    }
    return $csv;
}

/**
 * The CSV's header line, with CRLF. SPEC-031 AC6: with $shares, a column with
 * the kinds that each resource shares; null: no usable key, no column (AC7).
 *
 * @param array<int, list<string>>|null $shares
 */
function c2pa_check_report_csv_header(?array $shares = null): string
{
    return 'resource,verdict,personal_data,map_position_copied,checked_at,level,reviewed_at'
        . ($shares === null ? '' : ',shares') . "\r\n";
}

/**
 * One CSV line, with CRLF. A cell that would start like a spreadsheet
 * formula gets a leading apostrophe.
 *
 * @param array{ref: int, verdict: string, places: array<string, list<string>>, map: bool,
 *     checked_at: string, level?: string|null, reviewed_at?: string} $item
 * @param array<int, list<string>>|null $shares SPEC-031 AC6, as c2pa_check_report_csv_header()
 */
function c2pa_check_report_csv_line(array $item, ?array $shares = null): string
{
    $cell = static function (string $value): string {
        if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
            $value = "'" . $value;
        }
        if (strpbrk($value, ",\"\r\n") !== false) {
            $value = '"' . str_replace('"', '""', $value) . '"';
        }
        return $value;
    };
    return implode(',', array_map($cell, [
        (string) $item['ref'],
        $item['verdict'],
        c2pa_check_report_places_text($item['places']),
        $item['map'] ? 'yes' : 'no',
        $item['checked_at'],
        $item['level'] ?? '',
        $item['reviewed_at'] ?? '',
        ...($shares === null ? [] : [implode(' ', $shares[$item['ref']] ?? [])]),
    ])) . "\r\n";
}

/**
 * SPEC-010: the whole CSV written to $out, page by page, keeping no list.
 * False when a page cannot be read; $out then holds a partial CSV that the
 * caller must not send.
 *
 * @param callable(int, int): (array<mixed>|null) $page
 * @param resource                               $out
 * @param array<int, list<string>>|null          $shares SPEC-031 AC6, as c2pa_check_report_csv_header()
 */
function c2pa_check_report_csv_write(
    callable $page,
    int $pageSize,
    $out,
    string $profile = 'general',
    ?string $only = null,
    string $review = 'all',
    ?array $shares = null,
): bool {
    fwrite($out, c2pa_check_report_csv_header($shares));
    $report = c2pa_check_report_stream($page, $pageSize, 0, static function (array $item) use ($out, $shares): void {
        fwrite($out, c2pa_check_report_csv_line($item, $shares));
    }, $profile, $only, $review);
    return $report !== null;
}

/**
 * SPEC-019 AC7: the level asked for, from the address; null for anything
 * that is not a level.
 */
function c2pa_check_report_chosen_level(mixed $value): ?string
{
    require_once __DIR__ . '/levels.php';

    return is_string($value) && in_array($value, C2PA_CHECK_LEVELS, true) ? $value : null;
}

/**
 * SPEC-022 AC6: "reviewed" or "all" from the address; "open", what there is
 * to review, for anything else.
 */
function c2pa_check_report_chosen_review(mixed $value): string
{
    return $value === 'reviewed' || $value === 'all' ? $value : 'open';
}

/**
 * SPEC-022 AC7: $run with pages of which the rows say what has been reviewed
 * (by $marks), and true. When $marks gives null once, the marks cannot be
 * read: then $run again, with pages without them, and false.
 *
 * @template T
 * @param callable(int, int): (array<mixed>|null)                          $page
 * @param callable(array<mixed>): (array<mixed>|null)                      $marks
 * @param callable(callable(int, int): (array<mixed>|null), bool): T       $run
 * @return array{T, bool}
 */
function c2pa_check_report_with_marks(callable $page, callable $marks, callable $run): array
{
    $known = true;
    $result = $run(static function (int $after, int $limit) use ($page, $marks, &$known): ?array {
        $rows = $page($after, $limit);
        if (!$known || !is_array($rows)) {
            return $rows;
        }
        $marked = $marks($rows);
        $known = is_array($marked);
        return $marked ?? $rows;
    }, true);
    return $known ? [$result, true] : [$run($page, false), false];
}

/** SPEC-020 AC3: the file name of the CSV, of the library or of one collection. */
function c2pa_check_report_csv_name(?int $collection): string
{
    return 'c2pa-check-report' . ($collection === null ? '' : '-collection-' . $collection) . '.csv';
}

/**
 * SPEC-020: what stands above the report of one collection: its name and
 * number, a link to the report of the library, and that it is empty or that
 * some of its resources have not been checked. $scope null: the numbers
 * could not be read.
 *
 * @param array{ref: int, name: string} $collection
 * @param array{in_scope: int, checked: int, not_checked: int, without_file: int}|null $scope
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_report_collection_heading(
    array $collection,
    ?array $scope,
    array $lang,
    string $libraryUrl,
): string {
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e(is_string($lang[$key] ?? null) ? $lang[$key] : $key);

    // bdi: a name written from right to left does not turn the text around it
    $html = '<div data-c2pa-collection="' . $collection['ref'] . '"><p>' . $t('c2pa_check_collection') . ': <bdi>'
        . $e($collection['name']) . '</bdi> (' . $collection['ref'] . ')</p>'
        . '<p><a href="' . $e($libraryUrl) . '">' . $t('c2pa_check_collection_library') . '</a></p>';
    if ($scope !== null && $scope['in_scope'] === 0) {
        $html .= '<p>' . $t('c2pa_check_collection_empty') . '</p>';
    }
    $number = $scope['not_checked'] ?? 0;
    if ($number > 0) {
        $text = $t($number === 1 ? 'c2pa_check_collection_not_checked_one' : 'c2pa_check_collection_not_checked');
        $html .= '<p><strong data-c2pa-collection-not-checked="' . $number . '">'
            . str_replace('%n', (string) $number, $text) . '</strong></p>';
    }
    return $html . '</div>';
}
