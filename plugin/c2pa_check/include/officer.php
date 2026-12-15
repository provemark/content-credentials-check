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
 * resources, how many of those together with others (SPEC-033 AC8), and the
 * first and last day. A row without a mark that counts, or
 * without a user, adds nothing.
 *
 * @param array<int, array{count: int, together: int, first: string, last: string}> $reviewers
 * @return array<int, array{count: int, together: int, first: string, last: string}>
 */
function c2pa_check_officer_add_review(array $reviewers, mixed $row): array
{
    require_once __DIR__ . '/review.php';

    $at = is_array($row) ? ($row['reviewed_at'] ?? null) : null;
    $by = is_array($row) ? ($row['reviewed_by'] ?? null) : null;
    if (!is_string($at) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}/', $at) !== 1 || !is_numeric($by)) {
        return $reviewers;
    }
    $day = substr($at, 0, 10);
    $user = (int) $by;
    $known = $reviewers[$user] ?? ['count' => 0, 'together' => 0, 'first' => $day, 'last' => $day];
    $reviewers[$user] = [
        'count' => $known['count'] + 1,
        'together' => $known['together'] + (c2pa_check_review_together($row) > 1 ? 1 : 0),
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
 * @param array<int, array{count: int, together: int, first: string, last: string}> $reviewers
 * @param array<int, string>|null $names
 * @return list<array{name: string|null, count: int, together: int, first: string, last: string}>|null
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
            'together' => $removed['together'] + $review['together'],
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
 * @param list<array{name: string|null, count: int, together: int, first: string, last: string}>|null $reviewers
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
        . $t('c2pa_check_report_in_scope') . '</th><th>' . $t('c2pa_check_officer_together') . '</th><th>'
        . $t('c2pa_check_officer_first') . '</th><th>' . $t('c2pa_check_officer_last') . '</th></tr>';
    foreach ($reviewers as $reviewer) {
        $name = match ($reviewer['name']) {
            null => $t('c2pa_check_officer_removed_user'),
            '' => $t('c2pa_check_officer_nameless_user'),
            default => $e($reviewer['name']),
        };
        $html .= '<tr data-c2pa-officer-reviewer><td>' . $name . '</td><td data-reviewed="' . $reviewer['count']
            . '">' . $reviewer['count'] . '</td><td>' . $reviewer['together'] . '</td><td>'
            . $e($reviewer['first']) . '</td><td>' . $e($reviewer['last']) . '</td></tr>';
    }
    return c2pa_check_officer_part('reviewed', $html . '</table>');
}

/**
 * AC4: whether the download setting acts on the resource of $row, a report
 * row as c2pa_check_report_rows_marked() gives it, as the download itself
 * decides it (SPEC-026, c2pa_check_guard_state()): 'to_review' for level
 * High without a mark that counts, 'not_checked' when its findings are not
 * known, 'clear' otherwise.
 *
 * @param array<array-key, mixed> $row
 * @return 'clear'|'to_review'|'not_checked'
 */
function c2pa_check_officer_download_state(array $row, string $profile): string
{
    require_once __DIR__ . '/guard.php';

    $pstatus = $row['pstatus'] ?? null;
    $state = c2pa_check_guard_state(
        $pstatus === null ? null : ['status' => $pstatus, 'findings' => $row['findings'] ?? null],
        ['status' => $row['status'] ?? null, 'file_sha256' => $row['file_sha256'] ?? null],
        ['geo_lat' => $row['geo_lat'] ?? null, 'geo_long' => $row['geo_long'] ?? null],
        null,
        $profile
    );
    return $state === 'to_review' && is_string($row['reviewed_at'] ?? null) ? 'clear' : $state;
}

/**
 * AC4: what a user's download of the original gives in $mode (SPEC-026 to
 * SPEC-030), for a resource the setting acts on: 'original', 'warned',
 * 'blocked', 'cleaned', 'signed', 'linked', or 'blocked_format' when its
 * format cannot be cleaned. $signs: whether signing works (SPEC-029 AC5:
 * when not, every one is blocked, whatever its format); $prediction:
 * c2pa_check_link_prediction(). Pure.
 */
function c2pa_check_officer_download_form(
    string $mode,
    ?bool $signs,
    bool $link,
    string $extension,
    string $prediction,
): string {
    require_once __DIR__ . '/clean.php';

    return match (true) {
        $mode === 'warn' => 'warned',
        $mode === 'block' => 'blocked',
        $mode !== 'clean' && $mode !== 'clean_sign' => 'original',
        $mode === 'clean_sign' && $signs !== true => 'blocked',
        c2pa_check_clean_format(trim($extension)) === null => 'blocked_format',
        $mode === 'clean' => 'cleaned',
        $link && $prediction === 'linked' => 'linked',
        default => 'signed',
    };
}

/**
 * AC4: $downloads with one more resource in $state and $form; a clear one
 * adds nothing.
 *
 * @param array{to_review: int, not_checked: int, forms: array<string, int>} $downloads
 * @return array{to_review: int, not_checked: int, forms: array<string, int>}
 */
function c2pa_check_officer_add_download(array $downloads, string $state, string $form): array
{
    if ($state !== 'to_review' && $state !== 'not_checked') {
        return $downloads;
    }
    $downloads[$state]++;
    $downloads['forms'][$form] = ($downloads['forms'][$form] ?? 0) + 1;
    return $downloads;
}

/**
 * AC4: $downloads with the resource of $row, a report row with its
 * extension, counted as a user's download in $setting would treat it.
 *
 * @param array{to_review: int, not_checked: int, forms: array<string, int>} $downloads
 * @param array<array-key, mixed> $row
 * @param array{mode: string, signs: bool|null, link: bool, unchanged: bool} $setting
 * @return array{to_review: int, not_checked: int, forms: array<string, int>}
 */
function c2pa_check_officer_add_download_row(array $downloads, array $row, array $setting, string $profile): array
{
    require_once __DIR__ . '/guard.php';

    $extension = $row['file_extension'] ?? null;
    return c2pa_check_officer_add_download(
        $downloads,
        c2pa_check_officer_download_state($row, $profile),
        c2pa_check_officer_download_form(
            $setting['mode'],
            $setting['signs'],
            $setting['link'],
            is_string($extension) ? $extension : '',
            c2pa_check_link_prediction(
                ['status' => $row['status'] ?? null, 'without_lists' => $row['without_lists'] ?? null],
                ['status' => $row['pstatus'] ?? null, 'findings' => $row['findings'] ?? null]
            )
        )
    );
}

/**
 * AC4: the download setting, and for the resources it acts on, what a
 * user's download would give today, in the forms that the setting can give.
 * $downloads null: the numbers could not be read (AC7).
 *
 * @param array{mode: string, signs: bool|null, link: bool, unchanged: bool} $setting
 * @param array{to_review: int, not_checked: int, forms: array<string, int>}|null $downloads
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_officer_downloads(array $setting, ?array $downloads, array $lang): string
{
    $t = static fn (string $key): string => c2pa_check_officer_text($lang, $key);
    $mode = $setting['mode'];
    $onOff = static fn (string $attribute, bool $on): string => '<td ' . $attribute . '="' . ($on ? 'on' : 'off') . '">'
        . $t($on ? 'c2pa_check_officer_on' : 'c2pa_check_officer_off') . '</td>';
    $html = '<h2>' . $t('c2pa_check_officer_downloads') . '</h2><p>' . $t('c2pa_check_officer_downloads_note')
        . '</p><table class="InfoTable"><tr><th>' . $t('c2pa_check_guard') . '</th><td data-c2pa-officer-setting="'
        . $mode . '">' . $t('c2pa_check_guard_' . $mode) . '</td></tr>'
        . ($mode === 'clean_sign'
            ? '<tr><th>' . $t('c2pa_check_link') . '</th>' . $onOff('data-c2pa-officer-link-on', $setting['link'])
                . '</tr>'
            : '')
        . '<tr><th>' . $t('c2pa_check_unchanged') . '</th>'
        . $onOff('data-c2pa-officer-unchanged', $setting['unchanged']) . '</tr></table>';
    if ($mode === 'clean_sign' && $setting['signs'] !== true) {
        $html .= '<p data-c2pa-officer-signing-broken>' . $t('c2pa_check_officer_signing_broken') . '</p>';
    }
    if ($downloads === null) {
        return c2pa_check_officer_part(
            'downloads',
            $html . '<p data-c2pa-officer-unreadable>' . $t('c2pa_check_officer_unreadable') . '</p>'
        );
    }
    $html .= '<table class="InfoTable">';
    foreach (['to_review', 'not_checked'] as $state) {
        $html .= '<tr><th>' . $t('c2pa_check_officer_guard_' . $state) . '</th><td data-count="guard-' . $state
            . '">' . $downloads[$state] . '</td></tr>';
    }
    $forms = match ($mode) {
        'warn' => ['warned'],
        'block' => ['blocked'],
        'clean' => ['cleaned', 'blocked_format'],
        'clean_sign' => $setting['signs'] !== true ? ['blocked']
            : array_merge($setting['link'] ? ['linked'] : [], ['signed', 'blocked_format']),
        default => ['original'],
    };
    $html .= '</table><h3>' . $t('c2pa_check_officer_forms') . '</h3><table class="InfoTable">';
    foreach ($forms as $form) {
        $html .= '<tr><th>' . $t('c2pa_check_officer_form_' . $form) . '</th><td data-count="form-' . $form . '">'
            . ($downloads['forms'][$form] ?? 0) . '</td></tr>';
    }
    $html .= '</table>';
    if (in_array('cleaned', $forms, true) || in_array('signed', $forms, true)) {
        $html .= '<p>' . $t('c2pa_check_officer_copy_note') . '</p>';
    }
    return c2pa_check_officer_part('downloads', $html . '<p>' . $t('c2pa_check_guard_gaps') . '</p>');
}

/**
 * AC1: the shared serial numbers and certificates, as the report shows them
 * (SPEC-031 AC6); $usable false: that comparing is off, and why (SPEC-031
 * AC7). $summary null: it could not be read (AC7).
 *
 * @param array{serial: array{resources: int, largest: int},
 *     certificate: array{resources: int, largest: int}}|null $summary
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_officer_same(bool $usable, ?array $summary, bool $collection, array $lang): string
{
    require_once __DIR__ . '/linkability.php';

    return c2pa_check_officer_part('same', $usable
        ? c2pa_check_render_link_report($summary, $collection, $lang)
        : '<h2>' . c2pa_check_officer_text($lang, 'c2pa_check_report_same') . '</h2>'
            . c2pa_check_render_link_setup(false, $lang));
}

/**
 * AC1: what the page does not say.
 *
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_officer_limits(array $lang): string
{
    $html = '<h2>' . c2pa_check_officer_text($lang, 'c2pa_check_officer_limits') . '</h2><ul>';
    foreach (['date', 'values', 'levels'] as $limit) {
        $html .= '<li>' . c2pa_check_officer_text($lang, 'c2pa_check_officer_limit_' . $limit) . '</li>';
    }
    return c2pa_check_officer_part('limits', $html . '</ul>');
}

/** AC5: the link to the print style sheet, which only this page has; $key: ResourceSpace's css_reload_key. */
function c2pa_check_render_officer_print(string $base, string $key): string
{
    $href = $base . 'plugins/c2pa_check/css/print.css?css_reload_key=' . $key;
    return '<link rel="stylesheet" type="text/css" media="print" data-c2pa-officer-print href="'
        . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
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
