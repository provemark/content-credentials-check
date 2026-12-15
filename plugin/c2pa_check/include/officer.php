<?php

declare(strict_types=1);

// SPEC-032: the privacy officer's page, from numbers the caller read. Pure.

/** AC1: the plugin's version in its c2pa_check.yaml; null when it is not there or not a version. */
function c2pa_check_officer_plugin_version(string|false $yaml): ?string
{
    $pattern = '/^version:[ \t]*[\'"]?([0-9]+(?:\.[0-9]+)*)[\'"]?[ \t]*\r?$/m';
    if ($yaml === false || preg_match($pattern, $yaml, $m) !== 1) {
        return null;
    }
    return $m[1];
}

/**
 * AC1: $kinds with one more resource for each kind in $places, wherever it
 * was found.
 *
 * @param array<string, int> $kinds
 * @param array<string, list<string>> $places
 * @return array<string, int>
 */
function c2pa_check_officer_add_kinds(array $kinds, array $places): array
{
    foreach (array_keys($places) as $kind) {
        $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
    }
    return $kinds;
}

/**
 * The text of $key, escaped; the key itself when there is none.
 *
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_officer_text(array $lang, string $key): string
{
    $text = $lang[$key] ?? null;
    return htmlspecialchars(is_string($text) ? $text : $key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** One part of the page. */
function c2pa_check_officer_part(string $name, string $html): string
{
    return '<div class="c2pa-check-officer-part" data-c2pa-officer="' . $name . '">' . $html . '</div>';
}

/**
 * AC1, AC2: when, of what, with which versions and profile.
 *
 * @param array{made_at: string, collection: array{ref: int, name: string}|null, plugin: string|null,
 *     verifier: string|null, profile: string} $heading
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_officer_heading(array $heading, array $lang): string
{
    $t = static fn (string $key): string => c2pa_check_officer_text($lang, $key);
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $row = static fn (string $label, string $attribute, string $value): string
        => '<tr><th>' . $t($label) . '</th><td ' . $attribute . '>' . $value . '</td></tr>';
    $collection = $heading['collection'];
    $scope = $collection === null
        ? $row('c2pa_check_officer_scope', 'data-c2pa-officer-scope="library"', $t('c2pa_check_officer_library'))
        : $row(
            'c2pa_check_officer_scope',
            'data-c2pa-officer-scope="' . $collection['ref'] . '"',
            str_replace('%s', $e($collection['name']), $t('c2pa_check_officer_collection'))
        );
    $version = static fn (?string $value): string => $value === null ? $t('c2pa_check_officer_unknown') : $e($value);

    return c2pa_check_officer_part(
        'heading',
        '<p>' . $t('c2pa_check_officer_intro') . '</p><table class="InfoTable">'
            . $row('c2pa_check_officer_made_at', 'data-c2pa-officer-made', $e($heading['made_at']))
            . $scope
            . $row('c2pa_check_officer_plugin', 'data-c2pa-officer-plugin', $version($heading['plugin']))
            . $row('c2pa_check_officer_verifier', 'data-c2pa-officer-verifier', $version($heading['verifier']))
            . $row(
                'c2pa_check_officer_profile',
                'data-c2pa-officer-profile="' . $e($heading['profile']) . '"',
                $t('c2pa_check_profile_' . $heading['profile'])
            )
            . '</table>'
    );
}

/**
 * AC1: what is checked; null: it could not be read (AC7).
 *
 * @param array{in_scope: int, checked: int, not_checked: int, without_file: int}|null $scope
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_officer_checked(?array $scope, array $lang): string
{
    $t = static fn (string $key): string => c2pa_check_officer_text($lang, $key);
    $html = '<h2>' . $t('c2pa_check_officer_checked') . '</h2>';
    if ($scope === null) {
        return c2pa_check_officer_part(
            'checked',
            $html . '<p data-c2pa-officer-unreadable>' . $t('c2pa_check_report_scope_unreadable') . '</p>'
        );
    }
    $html .= '<p>' . $t('c2pa_check_officer_checked_note') . '</p><table class="InfoTable">';
    foreach (['in_scope', 'checked', 'not_checked', 'without_file'] as $key) {
        $html .= '<tr><th>' . $t('c2pa_check_report_' . $key) . '</th>'
            . '<td data-count="' . $key . '">' . $scope[$key] . '</td></tr>';
    }
    return c2pa_check_officer_part('checked', $html . '</table>');
}

/**
 * AC1: per kind, how many resources hold it, with its level in $profile; per
 * level, how many resources have it as their highest; how many map
 * positions were copied. Null: it could not be read (AC7).
 *
 * @param array{kinds: array<string, int>, levels: array<string, int>, map: int}|null $personal
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_officer_personal(?array $personal, string $profile, array $lang): string
{
    require_once __DIR__ . '/levels.php';
    require_once __DIR__ . '/report.php';

    $t = static fn (string $key): string => c2pa_check_officer_text($lang, $key);
    $html = '<h2>' . $t('c2pa_check_officer_personal') . '</h2>';
    if ($personal === null) {
        return c2pa_check_officer_part(
            'personal',
            $html . '<p data-c2pa-officer-unreadable>' . $t('c2pa_check_officer_unreadable') . '</p>'
        );
    }
    $html .= '<p>' . $t('c2pa_check_officer_personal_note') . '</p><table class="InfoTable"><tr><th></th>'
        . '<th>' . $t('c2pa_check_officer_level') . '</th><th>' . $t('c2pa_check_report_in_scope') . '</th></tr>';
    foreach (C2PA_CHECK_REPORT_CATEGORIES as $kind) {
        $level = C2PA_CHECK_PROFILES[$profile][$kind] ?? null;
        $html .= '<tr><th>' . $t('c2pa_check_category_' . $kind) . '</th>'
            . '<td>' . ($level === null ? '' : $t('c2pa_check_level_' . $level)) . '</td>'
            . '<td data-count="kind-' . $kind . '">' . ($personal['kinds'][$kind] ?? 0) . '</td></tr>';
    }
    $html .= '</table><h3>' . $t('c2pa_check_officer_levels') . '</h3><table class="InfoTable">';
    foreach (C2PA_CHECK_LEVELS as $level) {
        $html .= '<tr><th>' . $t('c2pa_check_level_' . $level) . '</th>'
            . '<td data-count="level-' . $level . '">' . ($personal['levels'][$level] ?? 0) . '</td></tr>';
    }
    return c2pa_check_officer_part(
        'personal',
        $html . '</table><p>' . $t('c2pa_check_officer_map') . ' <span data-count="map">' . $personal['map']
            . '</span></p>'
    );
}

/**
 * AC3: $reviewers with the mark of $row, a report row as
 * c2pa_check_report_rows_marked() gives it with who: per user, how many
 * resources and the first and last day. A row without a mark that counts, or
 * without a user, adds nothing.
 *
 * @param array<int, array{count: int, first: string, last: string}> $reviewers
 * @return array<int, array{count: int, first: string, last: string}>
 */
function c2pa_check_officer_add_review(array $reviewers, mixed $row): array
{
    $at = is_array($row) ? ($row['reviewed_at'] ?? null) : null;
    $by = is_array($row) ? ($row['reviewed_by'] ?? null) : null;
    if (!is_string($at) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}/', $at) !== 1 || !is_numeric($by)) {
        return $reviewers;
    }
    $day = substr($at, 0, 10);
    $user = (int) $by;
    $known = $reviewers[$user] ?? ['count' => 0, 'first' => $day, 'last' => $day];
    $reviewers[$user] = [
        'count' => $known['count'] + 1,
        'first' => min($known['first'], $day),
        'last' => max($known['last'], $day),
    ];
    return $reviewers;
}

/**
 * AC3: the reviewers as the page lists them: by full name ('' for a user
 * without one), every account that is gone together as one line with name
 * null; most resources first, then by name, those without a name last.
 * Null when the names could not be read (AC7).
 *
 * @param array<int, array{count: int, first: string, last: string}> $reviewers
 * @param array<int, string>|null $names
 * @return list<array{name: string|null, count: int, first: string, last: string}>|null
 */
function c2pa_check_officer_reviewers(array $reviewers, ?array $names): ?array
{
    if ($names === null) {
        return null;
    }
    $list = [];
    $removed = null;
    foreach ($reviewers as $user => $review) {
        if (array_key_exists($user, $names)) {
            $list[] = ['name' => $names[$user]] + $review;
            continue;
        }
        $removed = $removed === null ? ['name' => null] + $review : [
            'name' => null,
            'count' => $removed['count'] + $review['count'],
            'first' => min($removed['first'], $review['first']),
            'last' => max($removed['last'], $review['last']),
        ];
    }
    if ($removed !== null) {
        $list[] = $removed;
    }
    $rank = static fn (?string $name): int => $name === null ? 2 : ($name === '' ? 1 : 0);
    usort(
        $list,
        static fn (array $a, array $b): int => [$b['count'], $rank($a['name']), (string) $a['name'], $a['first']]
            <=> [$a['count'], $rank($b['name']), (string) $b['name'], $b['first']]
    );
    return $list;
}

/**
 * AC3: how many resources are still to review and how many are reviewed,
 * the numbers of the report (SPEC-022), and who reviewed them. $totals null:
 * the marks could not be read; $reviewers null: who could not be (AC7).
 *
 * @param array{to_review: int, reviewed: int}|null $totals
 * @param list<array{name: string|null, count: int, first: string, last: string}>|null $reviewers
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_officer_reviewed(?array $totals, ?array $reviewers, array $lang): string
{
    $t = static fn (string $key): string => c2pa_check_officer_text($lang, $key);
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<h2>' . $t('c2pa_check_review_reviewed') . '</h2>';
    if ($totals === null) {
        return c2pa_check_officer_part(
            'reviewed',
            $html . '<p data-c2pa-officer-unreadable>' . $t('c2pa_check_officer_marks_unreadable') . '</p>'
        );
    }
    $html .= '<p>' . $t('c2pa_check_officer_reviewed_note') . '</p><table class="InfoTable">'
        . '<tr><th>' . $t('c2pa_check_review_open') . '</th><td data-count="to_review">' . $totals['to_review']
        . '</td></tr><tr><th>' . $t('c2pa_check_review_reviewed') . '</th><td data-count="reviewed">'
        . $totals['reviewed'] . '</td></tr></table><h3>' . $t('c2pa_check_officer_who') . '</h3>';
    if ($reviewers === null) {
        return c2pa_check_officer_part(
            'reviewed',
            $html . '<p data-c2pa-officer-unreadable>' . $t('c2pa_check_officer_who_unreadable') . '</p>'
        );
    }
    if ($reviewers === []) {
        return c2pa_check_officer_part('reviewed', $html . '<p>' . $t('c2pa_check_officer_nobody') . '</p>');
    }
    $html .= '<table class="InfoTable"><tr><th>' . $t('c2pa_check_officer_reviewer') . '</th><th>'
        . $t('c2pa_check_report_in_scope') . '</th><th>' . $t('c2pa_check_officer_first') . '</th><th>'
        . $t('c2pa_check_officer_last') . '</th></tr>';
    foreach ($reviewers as $reviewer) {
        $name = match ($reviewer['name']) {
            null => $t('c2pa_check_officer_removed_user'),
            '' => $t('c2pa_check_officer_nameless_user'),
            default => $e($reviewer['name']),
        };
        $html .= '<tr data-c2pa-officer-reviewer><td>' . $name . '</td><td data-reviewed="' . $reviewer['count']
            . '">' . $reviewer['count'] . '</td><td>' . $e($reviewer['first']) . '</td><td>'
            . $e($reviewer['last']) . '</td></tr>';
    }
    return c2pa_check_officer_part('reviewed', $html . '</table>');
}

/**
 * AC9: the link to the page, from the report and the setup page.
 *
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_officer_link(string $url, ?int $collection, array $lang): string
{
    $href = $url . ($collection === null ? '' : '?collection=' . $collection);
    return '<p data-c2pa-officer-link><a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '">' . c2pa_check_officer_text($lang, 'c2pa_check_officer_title') . '</a></p>';
}
