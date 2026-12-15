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
 * is escaped. SPEC-026 AC9: while unchanged downloads (SPEC-025) are on,
 * the section first says so, and that the rest is about the other files.
 *
 * @param list<string>|null     $causes
 * @param array<string, string> $lang
 */
function c2pa_check_render_downloads(?array $causes, array $lang, bool $unchanged = false): string
{
    $t = static fn (string $key): string => htmlspecialchars($lang[$key] ?? $key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $known = array_values(array_intersect(['strip', 'write_forced', 'write_optional'], $causes ?? []));
    $state = $causes === null ? 'unknown' : ($known === [] ? 'unchanged' : 'can-break');

    $html = '<div class="c2pa-check-downloads" data-c2pa-downloads="' . $state . '">'
        . '<h2>' . $t('c2pa_check_downloads_title') . '</h2>'
        . ($unchanged
            ? '<p data-c2pa-downloads-unchanged-first>' . $t('c2pa_check_downloads_unchanged_first') . '</p>'
            : '');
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

/**
 * SPEC-006 AC9: how many resources are not yet checked, a link to the
 * report, and that the scan runs with ResourceSpace's cron job. Null: the
 * number could not be read. SPEC-009 AC6: $outdated resources checked with
 * another verifier version, checked again by cron; 0 shows no line, null a
 * line saying the number could not be read. SPEC-011 AC6: the same for
 * $exiftoolOutdated, resources read with another ExifTool version. SPEC-035
 * AC7: and for $trustOutdated, checked with other trust lists.
 *
 * @param array<array-key, mixed> $lang
 */
function c2pa_check_render_scan_status(
    ?int $notChecked,
    array $lang,
    string $reportUrl,
    ?int $outdated = 0,
    ?int $exiftoolOutdated = 0,
    ?int $trustOutdated = 0,
): string {
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e(is_string($lang[$key] ?? null) ? $lang[$key] : $key);

    if ($notChecked === null) {
        $state = 'unknown';
        $text = $t('c2pa_check_scan_unknown');
    } elseif ($notChecked === 0) {
        $state = '0';
        $text = $t('c2pa_check_scan_all_checked');
    } else {
        $state = (string) $notChecked;
        $key = $notChecked === 1 ? 'c2pa_check_scan_not_checked_one' : 'c2pa_check_scan_not_checked';
        $text = $e(str_replace('%n', (string) $notChecked, is_string($lang[$key] ?? null) ? $lang[$key] : '%n'));
    }

    $line = static function (?int $number, string $attribute, string $key) use ($e, $t, $lang): string {
        if ($number === null) {
            return '<p ' . $attribute . '="unknown">' . $t($key . '_unknown') . '</p>';
        }
        if ($number <= 0) {
            return '';
        }
        return '<p ' . $attribute . '="' . $number . '">' . $e(str_replace(
            '%n',
            (string) $number,
            is_string($lang[$key] ?? null) ? $lang[$key] : '%n'
        )) . '</p>';
    };
    $outdatedLine = $line($outdated, 'data-c2pa-outdated', 'c2pa_check_scan_outdated')
        . $line($exiftoolOutdated, 'data-c2pa-exiftool-outdated', 'c2pa_check_scan_exiftool_outdated')
        . $line($trustOutdated, 'data-c2pa-trust-outdated', 'c2pa_check_scan_trust_outdated');

    return '<div class="c2pa-check-scan" data-c2pa-not-checked="' . $state . '">'
        . '<h2>' . $t('c2pa_check_scan_title') . '</h2>'
        . '<p>' . $text . ' ' . $t('c2pa_check_scan_cron') . ' <code>batch/cron.php</code></p>'
        . $outdatedLine
        . '<p><a href="' . $e($reportUrl) . '">' . $t('c2pa_check_scan_report_link') . '</a></p>'
        . '</div>';
}

/**
 * SPEC-019 AC9: the choice of the profile, as a form, with the checkbox of
 * SPEC-025 AC1 ($unchanged: checked). A checkbox that is not checked is not
 * sent; the hidden field before it then says "off". $tokenHtml is the
 * hidden field with ResourceSpace's CSRF token, as ResourceSpace made it.
 * SPEC-025 AC8: while the setting is on, what it does; and whenever
 * ResourceSpace removes metadata on download ($removes), the note that these
 * files then keep their personal data. SPEC-026 AC1: the choice of $guard;
 * AC9: with warn or block, the ways to a file that are not stopped.
 * SPEC-027 AC7: with clean, what it does, and those ways as well.
 * SPEC-029 AC1: clean and sign can be chosen only while signing works
 * ($signing, as c2pa_check_signing_state() gives it; not working when null);
 * otherwise the page says why, and, when it was chosen earlier, that files
 * to review are blocked.
 * SPEC-030 AC1: the link to the original ($link, stored on or not), offered
 * with clean and sign while signing works, otherwise disabled and not sent;
 * always with what every recipient of a linked copy can read.
 *
 * @param array<string, string> $lang
 * @param array{ok: bool, reason: string}|null $signing
 */
function c2pa_check_render_profile(
    string $profile,
    array $lang,
    string $action,
    string $tokenHtml,
    bool $saved,
    bool $unchanged = false,
    bool $removes = false,
    string $guard = 'off',
    ?array $signing = null,
    bool $link = false,
): string {
    require_once __DIR__ . '/levels.php';

    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e($lang[$key] ?? $key);

    $options = '';
    foreach (array_keys(C2PA_CHECK_PROFILES) as $name) {
        $options .= '<option value="' . $name . '"' . ($name === $profile ? ' selected' : '') . '>'
            . $t('c2pa_check_profile_' . $name) . '</option>';
    }
    $guards = '';
    $signs = ($signing['ok'] ?? false) === true;
    $reason = $signing['reason'] ?? 'not_configured';
    // clean: SPEC-027 AC1; clean_sign: SPEC-029 AC1
    foreach (['off', 'warn', 'block', 'clean', 'clean_sign'] as $name) {
        $guards .= '<option value="' . $name . '"' . ($name === $guard ? ' selected' : '')
            . ($name === 'clean_sign' && !$signs && $guard !== 'clean_sign' ? ' disabled' : '') . '>'
            . $t('c2pa_check_guard_' . $name) . '</option>';
    }
    $sign = '';
    if (!$signs && $guard === 'clean_sign') {
        $sign = '<p data-c2pa-guard-sign-broken="' . $e($reason) . '"><strong>'
            . $t('c2pa_check_guard_clean_sign_broken') . '</strong> ' . $t('c2pa_check_signing_reason_' . $reason)
            . '</p>';
    } elseif (!$signs) {
        $sign = '<p data-c2pa-guard-sign-unavailable="' . $e($reason) . '">'
            . $t('c2pa_check_guard_clean_sign_unavailable') . ' ' . $t('c2pa_check_signing_reason_' . $reason)
            . '</p>';
    }
    $linkable = $guard === 'clean_sign' && $signs;
    $linkBox = '<div class="Question"><label for="c2pa_check_link">' . $t('c2pa_check_link') . '</label>'
        . ($linkable ? '<input type="hidden" name="c2pa_check_link" value="off">' : '')
        . '<input type="checkbox" id="c2pa_check_link" name="c2pa_check_link" value="on"'
        . ($link ? ' checked' : '') . ($linkable ? '' : ' disabled') . '>'
        . '<div class="clearerleft"></div>'
        . '<p data-c2pa-link-does>' . $t('c2pa_check_link_does') . '</p>'
        . '</div>';
    return '<form method="post" action="' . $e($action) . '" class="c2pa-check-profile">' . $tokenHtml
        . '<div class="Question"><label for="c2pa_check_profile">' . $t('c2pa_check_profile') . '</label>'
        . '<select class="stdwidth" id="c2pa_check_profile" name="c2pa_check_profile">' . $options . '</select>'
        . '<div class="clearerleft"></div></div>'
        . '<div class="Question"><label for="c2pa_check_unchanged">' . $t('c2pa_check_unchanged') . '</label>'
        . '<input type="hidden" name="c2pa_check_unchanged" value="off">'
        . '<input type="checkbox" id="c2pa_check_unchanged" name="c2pa_check_unchanged" value="on"'
        . ($unchanged ? ' checked' : '') . '>'
        . '<div class="clearerleft"></div>'
        . ($unchanged ? '<p data-c2pa-unchanged="on">' . $t('c2pa_check_unchanged_on') . '</p>' : '')
        . ($removes ? '<p data-c2pa-unchanged-note><strong>' . $t('c2pa_check_unchanged_note') . '</strong></p>' : '')
        . '</div>'
        . '<div class="Question"><label for="c2pa_check_guard">' . $t('c2pa_check_guard') . '</label>'
        . '<select class="stdwidth" id="c2pa_check_guard" name="c2pa_check_guard">' . $guards . '</select>'
        . '<div class="clearerleft"></div>'
        . $sign
        . ($guard === 'clean' ? '<p data-c2pa-guard-clean>' . $t('c2pa_check_guard_clean_does') . '</p>' : '')
        . ($guard === 'clean_sign' && $signs // SPEC-029 AC8
            ? '<p data-c2pa-guard-clean-sign>' // SPEC-030 AC8: with the link, the copy does refer to the original
                . $t($link ? 'c2pa_check_guard_clean_sign_linked_does' : 'c2pa_check_guard_clean_sign_does') . '</p>'
            : '')
        . ($guard === 'off' ? '' : '<p data-c2pa-guard-gaps>' . $t('c2pa_check_guard_gaps') . '</p>')
        . '</div>'
        . $linkBox
        . '<div class="Question"><input type="submit" value="' . $t('save') . '">'
        . ($saved ? ' <span role="status">' . $t('saved') . '</span>' : '')
        . '<div class="clearerleft"></div></div></form>';
}

/**
 * SPEC-029 AC2: the section on signing, read-only. Off when nothing is set
 * up; otherwise whether signing works or the first check that fails, and
 * what is known: c2patool's version, the certificate's organisation, name
 * and end date. Shows no path and nothing of the key: the state holds none.
 *
 * @param array{ok: bool, reason: string, version: ?string, organization: ?string, name: ?string,
 *     until: ?string, alg: ?string} $state as c2pa_check_signing_state() gives it
 * @param array<string, string> $lang
 */
function c2pa_check_render_signing(array $state, array $lang): string
{
    $t = static fn (string $key): string => htmlspecialchars($lang[$key] ?? $key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html = '<h2>' . $t('c2pa_check_signing_title') . '</h2>';
    if ($state['reason'] === 'not_configured') {
        return $html . '<p data-signing="off">' . $t('c2pa_check_signing_reason_not_configured') . '</p>';
    }
    $html .= $state['ok']
        ? '<p data-signing="ok"><strong>' . $t('c2pa_check_signing_ok') . '</strong></p>'
        : '<p data-signing="no" data-reason="' . $e($state['reason']) . '"><strong>'
            . $t('c2pa_check_signing_not_working') . '</strong> '
            . $t('c2pa_check_signing_reason_' . $state['reason']) . '</p>';

    $rows = '';
    foreach (['version', 'organization', 'name', 'until'] as $row) {
        $value = $state[$row];
        if ($value !== null && $value !== '') {
            $rows .= '<tr data-signing="' . $row . '"><td>' . $t('c2pa_check_signing_' . $row) . '</td>'
                . '<td>' . $e($value) . '</td></tr>';
        }
    }
    if ($rows !== '') {
        $html .= '<div class="Listview"><table class="ListviewStyle">' . $rows . '</table></div>';
    }
    if ($state['organization'] !== null || $state['name'] !== null) {
        $html .= '<p>' . $t('c2pa_check_signing_note') . '</p>';
    }
    return $html;
}
