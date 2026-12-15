<?php

declare(strict_types=1);

// SPEC-033: the resources to review, grouped by what was found in them, for
// the page "Review together". Pure: pages/review_many.php reads the rows
// (include/review_many_data.php) and prints.

/**
 * The group of a resource that the report lists: the kinds of data found in
 * it, its verdict when that is a reason to review it ('' otherwise: the
 * others say nothing that the kinds do not), and whether the map position was
 * copied. Where a kind was found makes no other group. 'id' stands for these
 * in an address.
 *
 * @param array{places: array<string, list<string>>, verdict: string, map: bool} $item as the report gives it
 * @return array{id: string, kinds: list<string>, verdict: string, map: bool}
 */
function c2pa_check_review_group(array $item): array
{
    $kinds = array_keys($item['places']); // the report gives them in one fixed order
    $verdict = in_array($item['verdict'], ['invalid', 'expired', 'error'], true) ? $item['verdict'] : '';
    $id = substr(hash('sha256', implode('+', $kinds) . '|' . $verdict . '|' . ($item['map'] ? '1' : '0')), 0, 16);
    return ['id' => $id, 'kinds' => $kinds, 'verdict' => $verdict, 'map' => $item['map']];
}

/**
 * $groups with one more resource counted in its group.
 *
 * @param array<string, array{id: string, kinds: list<string>, verdict: string, map: bool, level: string|null,
 *     count: int}> $groups
 * @param array{places: array<string, list<string>>, verdict: string, map: bool, level?: string|null, ...} $item
 * @return array<string, array{id: string, kinds: list<string>, verdict: string, map: bool, level: string|null,
 *     count: int}>
 */
function c2pa_check_review_groups_add(array $groups, array $item): array
{
    $group = c2pa_check_review_group($item);
    $groups['g' . $group['id']] ??= $group + ['level' => $item['level'] ?? null, 'count' => 0];
    $groups['g' . $group['id']]['count']++;
    return $groups;
}

/**
 * AC1: High first, those without a level last; within a level the largest
 * group first; of the same size, in the order of their kinds.
 *
 * @param array<string, array{id: string, kinds: list<string>, verdict: string, map: bool, level: string|null,
 *     count: int}> $groups
 * @return list<array{id: string, kinds: list<string>, verdict: string, map: bool, level: string|null, count: int}>
 */
function c2pa_check_review_groups_sorted(array $groups): array
{
    require_once __DIR__ . '/levels.php';

    $rank = static function (?string $level): int {
        $place = array_search($level, C2PA_CHECK_LEVELS, true);
        return $place === false ? count(C2PA_CHECK_LEVELS) : $place;
    };
    $list = array_values($groups);
    usort($list, static fn (array $a, array $b): int
        => [$rank($a['level']), -$a['count'], $a['kinds'], $a['verdict'], $a['map']]
            <=> [$rank($b['level']), -$b['count'], $b['kinds'], $b['verdict'], $b['map']]);
    return $list;
}

/**
 * AC1: the list of groups, each a link to its resources. Null: the results
 * or the marks could not be read (AC6).
 *
 * @param list<array{id: string, kinds: list<string>, verdict: string, map: bool, level: string|null,
 *     count: int}>|null $groups
 * @param array<array-key, mixed> $lang
 * @param string $groupUrl the address of a group, up to its id
 */
function c2pa_check_render_review_groups(?array $groups, array $lang, string $groupUrl): string
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e(is_string($lang[$key] ?? null) ? $lang[$key] : $key);

    if ($groups === null) {
        return '<p role="alert" data-c2pa-many="unreadable">' . $t('c2pa_check_officer_unreadable') . '</p>';
    }
    return '<p data-c2pa-many="groups">' . $t('c2pa_check_many_note') . '</p>'
        . '<p>' . $t('c2pa_check_review_open') . ': <strong data-count="many-total">'
        . array_sum(array_column($groups, 'count')) . '</strong></p>'
        . ($groups === [] ? '<p>' . $t('c2pa_check_report_nothing') . '</p>'
            : c2pa_check_review_groups_table($groups, $lang, $groupUrl));
}

/**
 * The table of groups. With $groupUrl each is a link: its kinds, or its
 * verdict when there are none.
 *
 * @param non-empty-list<array{id: string, kinds: list<string>, verdict: string, map: bool, level: string|null,
 *     count: int}> $groups
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_review_groups_table(array $groups, array $lang, ?string $groupUrl = null): string
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e(is_string($lang[$key] ?? null) ? $lang[$key] : $key);

    $html = '<table class="InfoTable"><tr><th>' . $t('c2pa_check_report_col_level') . '</th><th>'
        . $t('c2pa_check_privacy_title') . '</th><th>' . $t('c2pa_check_report_col_verdict') . '</th><th>'
        . $t('c2pa_check_report_col_map') . '</th><th>' . $t('c2pa_check_report_in_scope') . '</th></tr>';
    foreach ($groups as $group) {
        $level = $group['level'] ?? '';
        $link = static fn (string $text): string => $groupUrl === null ? $text
            : '<a href="' . $e($groupUrl . $group['id']) . '">' . $text . '</a>';
        $kinds = implode('<br>', array_map(
            static fn (string $kind): string => $t('c2pa_check_category_' . $kind),
            $group['kinds']
        ));
        $verdict = $group['verdict'] === '' ? '' : $t('c2pa_check_report_verdict_' . $group['verdict']);
        $html .= '<tr data-c2pa-group="' . $e($group['id']) . '" data-kinds="' . $e(implode('+', $group['kinds']))
            . '" data-verdict="' . $e($group['verdict']) . '" data-map="' . ($group['map'] ? 'yes' : 'no') . '">'
            . '<td>' . ($level === '' ? '' : '<span class="c2pa-check-level" data-c2pa-level="' . $e($level) . '">'
                . $t('c2pa_check_level_' . $level) . '</span>') . '</td>'
            . '<td>' . ($kinds === '' ? '' : $link($kinds)) . '</td>'
            . '<td>' . ($kinds === '' ? $link($verdict) : $verdict) . '</td>'
            . '<td>' . $t($group['map'] ? 'c2pa_check_report_yes' : 'c2pa_check_report_no') . '</td>'
            . '<td>' . $group['count'] . '</td></tr>';
    }
    return $html . '</table>';
}

/**
 * AC2: the page of one group: what the group is, its resources with a box
 * for each that can be marked, and the form.
 *
 * @param array{
 *     group: array{id: string, kinds: list<string>, verdict: string, map: bool, level: string|null, count: int},
 *     items: list<array{ref: int, verdict: string, places: array<string, list<string>>, token: string|null,
 *         title: string, preview: string}>,
 *     next: int|null,
 *     left_out: int
 * } $view as c2pa_check_review_many_group() gives it
 * @param array{collection: int|null, after: int, mode: string} $place mode: the download setting (SPEC-026)
 * @param array{page: string, view: string} $urls this page, and a resource's page up to its number
 * @param string $tokenHtml ResourceSpace's CSRF token, as HTML
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_review_many(
    array $view,
    array $place,
    array $urls,
    string $tokenHtml,
    array $lang,
): string {
    require_once __DIR__ . '/levels.php';

    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e(is_string($lang[$key] ?? null) ? $lang[$key] : $key);
    $group = $view['group'];
    $fields = ($place['collection'] === null ? [] : ['collection' => (string) $place['collection']])
        + ['group' => $group['id'], 'after' => (string) $place['after']];

    $cards = '';
    $boxes = 0;
    foreach ($view['items'] as $item) {
        $ref = (string) $item['ref'];
        $lines = '';
        foreach ($item['places'] as $kind => $where) {
            $lines .= '<span>' . $t('c2pa_check_category_' . $kind) . ': ' . implode(', ', array_map(
                static fn (string $p): string => $t(c2pa_check_where_key($kind, $p)),
                $where
            )) . '</span>';
        }
        $picture = $item['preview'] === ''
            ? '<span class="c2pa-check-many-none">' . $t('c2pa_check_many_no_preview') . '</span>'
            : '<img src="' . $e($item['preview']) . '" alt="" loading="lazy">';
        if ($item['token'] !== null) {
            $boxes++;
            // the picture ticks the box too
            $picture = '<label>' . $picture . '<input type="checkbox" name="ticked[]" value="' . $ref . '-'
                . $item['token'] . '"></label>';
        }
        $cards .= '<li data-resource="' . $ref . '">' . $picture
            . '<a href="' . $e($urls['view'] . $ref) . '" target="_blank">' . $ref . '</a>'
            . '<bdi>' . $e($item['title']) . '</bdi>' . $lines . '</li>';
    }

    $html = c2pa_check_review_groups_table([$group], $lang)
        . '<p>' . $e(strtr(
            is_string($lang['c2pa_check_report_shown'] ?? null) ? $lang['c2pa_check_report_shown'] : '',
            ['%shown' => (string) count($view['items']), '%total' => (string) $group['count']]
        )) . '</p>';
    if ($view['left_out'] > 0) {
        $html .= '<p data-c2pa-left-out="' . $view['left_out'] . '">'
            . str_replace('%n', (string) $view['left_out'], $t('c2pa_check_many_left_out')) . '</p>';
    }
    $list = '<ul class="c2pa-check-many-list">' . $cards . '</ul>';
    if ($boxes === 0) {
        $html .= $cards === '' ? '' : $list;
    } else {
        $html .= '<form method="post" action="' . $e($urls['page']) . '">' . $tokenHtml
            . c2pa_check_review_many_hidden(['action' => 'mark'] + $fields)
            . '<p><button type="button" onclick="this.form.querySelectorAll(\'[name=&quot;ticked[]&quot;]\')'
            . '.forEach(function (box) { box.checked = true; });">' . $t('c2pa_check_many_tick_all') . '</button></p>'
            . $list
            . ($group['level'] === 'high' && in_array($place['mode'], ['block', 'clean', 'clean_sign'], true)
                ? '<p data-c2pa-many="download"><strong>' . $t('c2pa_check_many_download') . '</strong></p>' : '')
            . '<p><input type="submit" value="' . $t('c2pa_check_many_mark') . '"></p></form>';
    }
    if ($view['next'] !== null) {
        $html .= '<p><a href="' . $e($urls['page'] . '?' . http_build_query(
            array_merge($fields, ['after' => (string) $view['next']])
        )) . '">' . $t('c2pa_check_many_next') . '</a></p>';
    }
    return $html;
}

/**
 * AC3 to AC7: what became of the last go; nothing when there was none.
 *
 * @param array{at: string, together: int, marked: int, refused: list<int>, undone: int|null, result: string} $message
 * @param array<string, string>   $fields where one is, for the form that undoes
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_review_many_message(
    array $message,
    array $fields,
    string $pageUrl,
    string $tokenHtml,
    array $lang,
): string {
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e(is_string($lang[$key] ?? null) ? $lang[$key] : $key);

    $html = '';
    if ($message['result'] !== '') {
        $key = $message['result'] === 'failed' ? 'error_generic' : 'c2pa_check_many_nothing';
        $html .= '<p role="alert"><strong>' . $t($key) . '</strong></p>';
    }
    if ($message['undone'] !== null) {
        $html .= '<p role="status">'
            . str_replace('%n', (string) $message['undone'], $t('c2pa_check_many_undone')) . '</p>';
    }
    if ($message['refused'] !== []) {
        $html .= '<p role="alert"><strong>'
            . str_replace('%n', (string) count($message['refused']), $t('c2pa_check_many_refused'))
            . ' ' . implode(', ', $message['refused']) . '</strong></p>';
    }
    if ($message['marked'] > 0) {
        $html .= '<form method="post" action="' . $e($pageUrl) . '" data-c2pa-many="marked">' . $tokenHtml
            . c2pa_check_review_many_hidden(
                ['action' => 'undo', 'at' => $message['at'], 'marked' => (string) $message['together']] + $fields
            )
            . '<p role="status">' . str_replace('%n', (string) $message['marked'], $t('c2pa_check_many_marked'))
            . ' <input type="submit" value="' . $t('c2pa_check_many_undo') . '"></p></form>';
    }
    return $html;
}

/** @param array<string, string> $fields */
function c2pa_check_review_many_hidden(array $fields): string
{
    $html = '';
    foreach ($fields as $name => $value) {
        $html .= '<input type="hidden" name="' . $name . '" value="'
            . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
    }
    return $html;
}

/**
 * The link to this page, for the report.
 *
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_many_link(string $url, ?int $collection, array $lang): string
{
    $text = $lang['c2pa_check_many_title'] ?? null;
    return '<p data-c2pa-many-link><a href="'
        . htmlspecialchars($url . ($collection === null ? '' : '?collection=' . $collection), ENT_QUOTES, 'UTF-8')
        . '">' . htmlspecialchars(is_string($text) ? $text : 'c2pa_check_many_title', ENT_QUOTES, 'UTF-8')
        . '</a></p>';
}
