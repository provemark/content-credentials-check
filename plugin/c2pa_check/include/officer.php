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
