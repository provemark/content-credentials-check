<?php

declare(strict_types=1);

/**
 * SPEC-001: the environment section of the setup page, as HTML.
 *
 * Pure function of the environment result and the language strings, so it
 * can be tested without ResourceSpace. Every string and value is escaped. A
 * missing language string shows its key, so a gap is visible, not fatal.
 *
 * @param array{
 *     operational: bool,
 *     checks: list<array{id: string, ok: bool|null, reason: string, value: string}>
 * } $result
 * @param array<string, string> $lang
 */
function c2pa_check_render_environment(array $result, array $lang): string
{
    $t = static fn (string $key): string => htmlspecialchars($lang[$key] ?? $key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $operational = $result['operational'];
    $html = '<h2>' . $t('c2pa_check_environment') . '</h2>'
        . '<p>' . $t('c2pa_check_intro') . '</p>'
        . '<p data-operational="' . ($operational ? 'yes' : 'no') . '"><strong>'
        . $t($operational ? 'c2pa_check_operational' : 'c2pa_check_not_operational')
        . '</strong></p>'
        . '<div class="Listview"><table class="ListviewStyle">'
        . '<tr class="ListviewTitleStyle">'
        . '<th>' . $t('c2pa_check_column_requirement') . '</th>'
        . '<th>' . $t('c2pa_check_column_result') . '</th>'
        . '<th>' . $t('c2pa_check_column_found') . '</th>'
        . '</tr>';

    foreach ($result['checks'] as $check) {
        $state = match ($check['ok']) {
            true => 'yes',
            false => 'no',
            null => 'not-attempted',
        };
        $html .= '<tr data-check="' . $e($check['id']) . '" data-ok="' . $state . '">'
            . '<td>' . $t('c2pa_check_check_' . $check['id']) . '</td>'
            . '<td>' . $t('c2pa_check_reason_' . $check['reason']) . '</td>'
            . '<td>' . $e($check['value']) . '</td>'
            . '</tr>';
    }

    return $html . '</table></div>';
}

/**
 * The language strings ResourceSpace loaded, as a typed array.
 *
 * @return array<string, string>
 */
function c2pa_check_lang_strings(mixed $lang): array
{
    $strings = [];
    if (is_array($lang)) {
        foreach ($lang as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $strings[$key] = $value;
            }
        }
    }
    return $strings;
}

/**
 * SPEC-005: the setup page section on downloads, as HTML. $causes from
 * c2pa_check_download_causes(); null: the settings could not be read. Only
 * causes from the fixed list are shown, each with its advice; every string
 * is escaped.
 *
 * @param list<string>|null     $causes
 * @param array<string, string> $lang
 */
function c2pa_check_render_downloads(?array $causes, array $lang): string
{
    $t = static fn (string $key): string => htmlspecialchars($lang[$key] ?? $key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $known = array_values(array_intersect(['strip', 'write_forced', 'write_optional'], $causes ?? []));
    $state = $causes === null ? 'unknown' : ($known === [] ? 'unchanged' : 'can-break');

    $html = '<div class="c2pa-check-downloads" data-c2pa-downloads="' . $state . '">'
        . '<h2>' . $t('c2pa_check_downloads_title') . '</h2>';
    if ($state === 'unknown') {
        return $html . '<p><strong>' . $t('c2pa_check_downloads_unknown') . '</strong></p></div>';
    }
    if ($state === 'unchanged') {
        $html .= '<p>' . $t('c2pa_check_downloads_unchanged') . '</p>';
    } else {
        $html .= '<p><strong>' . $t('c2pa_check_downloads_can_break') . '</strong></p><ul>';
        foreach ($known as $cause) {
            $html .= '<li data-cause="' . $cause . '">' . $t('c2pa_check_downloads_cause_' . $cause) . '</li>';
        }
        $html .= '</ul>';
    }
    return $html . '<p>' . $t('c2pa_check_downloads_no_process') . '</p></div>';
}
