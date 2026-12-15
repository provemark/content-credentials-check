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
 * AC1: the list of groups. Null: the results or the marks could not be read
 * (AC6).
 *
 * @param list<array{id: string, kinds: list<string>, verdict: string, map: bool, level: string|null,
 *     count: int}>|null $groups
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_review_groups(?array $groups, array $lang): string
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e(is_string($lang[$key] ?? null) ? $lang[$key] : $key);

    if ($groups === null) {
        return '<p role="alert" data-c2pa-many="unreadable">' . $t('c2pa_check_officer_unreadable') . '</p>';
    }
    $total = array_sum(array_column($groups, 'count'));
    $html = '<p data-c2pa-many="groups">' . $t('c2pa_check_many_note') . '</p>'
        . '<p>' . $t('c2pa_check_review_open') . ': <strong data-count="many-total">' . $total . '</strong></p>';
    if ($groups === []) {
        return $html . '<p>' . $t('c2pa_check_report_nothing') . '</p>';
    }
    $html .= '<table class="InfoTable"><tr><th>' . $t('c2pa_check_report_col_level') . '</th><th>'
        . $t('c2pa_check_privacy_title') . '</th><th>' . $t('c2pa_check_report_col_verdict') . '</th><th>'
        . $t('c2pa_check_report_col_map') . '</th><th>' . $t('c2pa_check_report_in_scope') . '</th></tr>';
    foreach ($groups as $group) {
        $level = $group['level'] ?? '';
        $html .= '<tr data-c2pa-group="' . $e($group['id']) . '" data-kinds="' . $e(implode('+', $group['kinds']))
            . '" data-verdict="' . $e($group['verdict']) . '" data-map="' . ($group['map'] ? 'yes' : 'no') . '">'
            . '<td>' . ($level === '' ? '' : '<span class="c2pa-check-level" data-c2pa-level="' . $e($level) . '">'
                . $t('c2pa_check_level_' . $level) . '</span>') . '</td>'
            . '<td>' . implode('<br>', array_map(
                static fn (string $kind): string => $t('c2pa_check_category_' . $kind),
                $group['kinds']
            )) . '</td>'
            . '<td>' . ($group['verdict'] === '' ? '' : $t('c2pa_check_report_verdict_' . $group['verdict'])) . '</td>'
            . '<td>' . $t($group['map'] ? 'c2pa_check_report_yes' : 'c2pa_check_report_no') . '</td>'
            . '<td>' . $group['count'] . '</td></tr>';
    }
    return $html . '</table>';
}
