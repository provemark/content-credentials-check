<?php

declare(strict_types=1);

/**
 * SPEC-004: the Content Credentials panel on the resource page, as HTML.
 *
 * Pure function of the stored row (SPEC-002), the language strings and
 * whether the user is an administrator, so it is tested without
 * ResourceSpace. Every value is escaped, as ResourceSpace's escape() does. A
 * row that cannot be read (unknown status, failure codes that are not a list
 * of codes) is shown as `error`, without a PHP warning. A missing language
 * string shows its key.
 *
 * @param array<array-key, mixed>|null $row     as ps_query() returns it; null: no row
 * @param array<string, string>        $lang
 * @param array<array-key, mixed>|null $privacy  the SPEC-003 row; shown only with $mayRead
 * @param array<array-key, mixed>|null $resource geo_lat, geo_long, file_extension (SPEC-005); only with $mayRead
 * @param string|null                  $downloads SPEC-005 AC9: 'can-break' or 'unknown' for the short line about
 *                                                downloads (administrators, verdict trusted, valid or expired
 *                                                (SPEC-013)); null: none
 * @param string                       $setupUrl  the plugin's setup page, linked from that line; '': no link
 * @param string                       $profile   SPEC-019: the profile that gives the levels
 * @param string                       $reviewHtml the buttons of SPEC-022 and SPEC-023; only with $mayRead
 */
function c2pa_check_render_panel(
    ?array $row,
    array $lang,
    bool $mayRead,
    ?array $privacy = null,
    ?array $resource = null,
    ?string $downloads = null,
    string $setupUrl = '',
    string $profile = 'general',
    string $reviewHtml = '',
): string {
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e($lang[$key] ?? $key);
    $text = static fn (mixed $value): string => is_string($value) ? $value : '';
    $codeHtml = static fn (mixed $value): string => '<code>' . $e($text($value)) . '</code>';

    $status = 'not-checked';
    $failures = [];
    if ($row !== null) {
        $status = $row['status'] ?? null;
        $failures = c2pa_check_failure_codes($row['failure_codes'] ?? null);
        $known = ['trusted', 'valid', 'expired', 'invalid', 'none', 'unsupported', 'error'];
        if (!in_array($status, $known, true) || $failures === null) {
            $status = 'error';
            $failures = [];
        }
    }

    $icon = match ($status) {
        'trusted', 'valid' => 'icon-shield-check',
        'expired' => 'icon-shield-half',
        'invalid' => 'icon-shield-x',
        'none' => 'icon-shield-off',
        'unsupported' => 'icon-shield-minus',
        'not-checked' => 'icon-shield-question-mark',
        default => 'icon-shield-alert',
    };
    // ResourceSpace's own field markup (include/render_functions.php, "item": h3 label, p value)
    $field = static fn (string $class, string $label, string $valueHtml): string => '<div class="' . $class . '">'
        . '<h3>' . $t($label) . '</h3><p>' . $valueHtml . '</p></div>';

    // SPEC-035 AC8: checked against a list for signers (c2pa_check_trust_settings()), and not on it
    $unlisted = $status === 'valid' && str_starts_with($text($row['trust_lists'] ?? null), 's');
    // SPEC-001 amendment 6: judged by its parts, so not to be called unchanged
    $parts = in_array($status, ['trusted', 'valid', 'expired'], true)
        && in_array($row['parts_only'] ?? 0, [1, '1'], true);
    $sentence = ($unlisted ? 'valid_unlisted' : str_replace('-', '_', $status)) . ($parts ? '_parts' : '');
    $html = '<div class="RecordBox"><div class="RecordPanel c2pa-check-panel" data-c2pa-status="' . $status . '">'
        . '<div class="Title">' . $t('c2pa_check_panel_title') . '</div>'
        . '<div class="c2pa-check-card">'
        . '<p class="c2pa-check-verdict"><i class="' . $icon . '" aria-hidden="true"></i>'
        . '<span>' . $t('c2pa_check_status_' . $sentence) . '</span></p>';

    // SPEC-013: whether a time-stamp shows when an expired file was signed
    if ($status === 'expired') {
        $html .= c2pa_check_render_timestamp($row, $lang);
    }

    if (in_array($status, ['invalid', 'expired'], true) && $failures !== []) {
        $html .= '<ul class="c2pa-check-failures" data-c2pa-failures>';
        foreach ($failures as $code) {
            $html .= '<li data-code="' . $e($code) . '">';
            if (isset($lang['c2pa_check_code_' . $code])) {
                $html .= $t('c2pa_check_code_' . $code) . ' ';
            }
            $html .= '<code>' . $e($code) . '</code></li>';
        }
        $html .= '</ul>';
    }

    if ($row !== null) {
        $html .= $field('clearerleft item', 'c2pa_check_panel_checked', $e($text($row['verified_at'] ?? null)))
            . $field('item', 'c2pa_check_panel_verifier', $e($text($row['verifier_version'] ?? null)));
        if ($mayRead) {
            $html .= '<div class="c2pa-check-admin" data-c2pa-admin>'
                . $field('item', 'c2pa_check_panel_format', $e($text($row['format'] ?? null)))
                . $field('item', 'c2pa_check_panel_sha256', $codeHtml($row['file_sha256'] ?? null));
            if ($status === 'error' && ($row['status'] ?? null) === 'error') {
                $html .= $field('item', 'c2pa_check_panel_reason', $codeHtml($row['error'] ?? null));
            }
            $html .= c2pa_check_render_signer($row, $lang) . '</div>';
        }
    }

    if (
        $mayRead && in_array($status, ['trusted', 'valid', 'expired'], true)
        && ($downloads === 'can-break' || $downloads === 'unknown')
    ) {
        $html .= '<p class="c2pa-check-download-line" data-c2pa-download-line="' . $downloads . '">'
            . $t($downloads === 'can-break' ? 'c2pa_check_download_line' : 'c2pa_check_download_line_unknown')
            . ($setupUrl === '' ? ''
                : ' <a href="' . $e($setupUrl) . '">' . $t('c2pa_check_download_line_link') . '</a>')
            . '</p>';
    }

    if ($mayRead && $privacy !== null) {
        $breaks = in_array($status, ['trusted', 'valid', 'expired'], true);
        $html .= c2pa_check_render_privacy($privacy, $lang, $resource, $breaks, $profile);
    }

    if ($mayRead) {
        $html .= $reviewHtml;
    }

    $html .= '<div class="clearerleft"></div></div>';

    return $html . '</div></div>';
}

/**
 * SPEC-016 AC2: the organisation and name in the signer's certificate, with
 * the sentence that they are not confirmed, or when the verdict is trusted
 * who vouches for them (amendment 2); nothing when there is neither.
 * Only for who may read what was found (SPEC-034): the caller sees to that.
 *
 * @param array<array-key, mixed> $row
 * @param array<string, string>   $lang
 */
function c2pa_check_render_signer(array $row, array $lang): string
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e($lang[$key] ?? $key);
    $parts = [];
    foreach (['organization', 'name'] as $part) {
        $value = $row['signer_' . $part] ?? null;
        if (is_string($value) && $value !== '') {
            // bdi: a name written from right to left does not turn the text around it
            $parts[] = '<bdi data-c2pa-signer-' . $part . '>' . $e($value) . '</bdi>';
        }
    }
    if ($parts === []) {
        return '';
    }
    $note = ($row['status'] ?? null) === 'trusted' ? 'c2pa_check_panel_signer_trusted' : 'c2pa_check_panel_signer_note';
    return '<div class="item c2pa-check-signer"><h3>' . $t('c2pa_check_panel_signer') . '</h3>'
        . '<p>' . implode('<br>', $parts) . '</p>'
        . '<p class="c2pa-check-signer-note" data-c2pa-signer-note>' . $t($note) . '</p>'
        . '</div>';
}

/**
 * SPEC-013 AC4: the sentence about the time-stamp of an expired file, from
 * timestamp_status and signed_at; nothing for any other value. A signing time
 * that is not 'Y-m-d H:i:s' is not shown.
 *
 * @param array<array-key, mixed> $row
 * @param array<string, string>   $lang
 */
function c2pa_check_render_timestamp(array $row, array $lang): string
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $signedAt = $row['signed_at'] ?? null;
    $dated = is_string($signedAt) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $signedAt) === 1;
    $kind = match ($row['timestamp_status'] ?? null) {
        'untrusted' => $dated ? 'untrusted' : 'untrusted-undated',
        'none' => 'none',
        default => null,
    };
    if ($kind === null) {
        return '';
    }
    $key = 'c2pa_check_timestamp_' . str_replace('-', '_', $kind);
    $text = $e($lang[$key] ?? $key);
    if ($kind === 'untrusted' && is_string($signedAt)) {
        $text = str_replace('%s', $e($signedAt), $text);
    }
    return '<p class="c2pa-check-timestamp" data-c2pa-timestamp="' . $kind . '">' . $text . '</p>';
}

/**
 * The failure codes stored by SPEC-002, in order; [] for none (NULL is how
 * error rows store them); null when the column cannot be read.
 *
 * @return list<string>|null
 */
function c2pa_check_failure_codes(mixed $json): ?array
{
    if ($json === null) {
        return [];
    }
    if (!is_string($json)) {
        return null;
    }
    $data = json_decode($json, true);
    if (!is_array($data) || !array_is_list($data)) {
        return null;
    }
    $codes = [];
    foreach ($data as $entry) {
        if (!is_array($entry) || !is_string($entry['code'] ?? null)) {
            return null;
        }
        $codes[] = $entry['code'];
    }
    return $codes;
}

/**
 * SPEC-003 AC9: which kinds of personal data the file carries and where, for
 * administrators. One line per category, in a fixed order; only categories
 * and places from the plugin's own lists are shown, never an item or value.
 * A row that cannot be read is shown as an error, without a PHP warning.
 *
 * SPEC-005 AC7: when the file had a location in its own metadata and the
 * resource has a map position, a warning that ResourceSpace copied it there.
 *
 * SPEC-019: from high to low, each with its level and advice; $breaks: the
 * file has Content Credentials that removing something from it would break.
 *
 * @param array<array-key, mixed>      $privacy  as ps_query() returns it
 * @param array<string, string>        $lang
 * @param array<array-key, mixed>|null $resource geo_lat and geo_long as ps_query() returns them
 */
function c2pa_check_render_privacy(
    array $privacy,
    array $lang,
    ?array $resource = null,
    bool $breaks = false,
    string $profile = 'general',
): string {
    require_once __DIR__ . '/levels.php';

    $t = static fn (string $key): string => htmlspecialchars($lang[$key] ?? $key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $categories = c2pa_check_categories_by_level($profile);
    $places = ['file', 'manifest', 'ingredient_manifest'];

    $findings = null;
    if (($privacy['status'] ?? null) === 'done' && is_string($privacy['findings'] ?? null)) {
        $decoded = json_decode($privacy['findings'], true);
        $findings = is_array($decoded) && array_is_list($decoded) ? $decoded : null;
    }

    $html = '<div class="clearerleft c2pa-check-privacy" data-c2pa-privacy="' . ($findings === null ? 'error' : 'done')
        . '"><h3>' . $t('c2pa_check_privacy_title') . '</h3>'
        . '<p class="c2pa-check-privacy-note">' . $t('c2pa_check_privacy_reader_note') . '</p>';
    if ($findings === null) {
        return $html . '<p>' . $t('c2pa_check_privacy_error') . '</p></div>';
    }

    $where = [];
    foreach ($findings as $finding) {
        $category = is_array($finding) ? ($finding['category'] ?? null) : null;
        $place = is_array($finding) ? ($finding['where'] ?? null) : null;
        if (in_array($category, $categories, true) && in_array($place, $places, true)) {
            $where[$category][$place] = true;
        }
    }
    if ($where === []) {
        return $html . '<p>' . $t('c2pa_check_privacy_none') . '</p></div>';
    }

    $level = static fn (string $category): string => c2pa_check_category_level($profile, $category) ?? 'low';

    $inCredentials = false;
    $inFile = false;
    $html .= '<p class="c2pa-check-privacy-note">' . $t('c2pa_check_level_note') . '</p>'
        . '<ul class="c2pa-check-privacy-list">';
    foreach ($categories as $category) {
        if (!isset($where[$category])) {
            continue;
        }
        $parts = [];
        foreach ($places as $place) {
            if (isset($where[$category][$place])) {
                $parts[] = $t(c2pa_check_where_key($category, $place));
                $inCredentials = $inCredentials || $place !== 'file';
                $inFile = $inFile || $place === 'file';
            }
        }
        $html .= '<li data-category="' . $category . '"><strong>' . $t('c2pa_check_category_' . $category)
            . '</strong>: ' . implode('; ', $parts)
            . ' <span class="c2pa-check-level" data-c2pa-level="' . $level($category) . '">'
            . $t('c2pa_check_level_' . $level($category)) . '</span>'
            . '<span class="c2pa-check-advice">' . $t('c2pa_check_advice_' . $category) . '</span></li>';
    }
    $html .= '</ul>';
    if ($breaks && $inFile) {
        $html .= '<p class="c2pa-check-privacy-warning">' . $t('c2pa_check_removing_breaks') . '</p>';
    }
    if ($inCredentials) {
        $html .= '<p class="c2pa-check-privacy-warning">' . $t('c2pa_check_privacy_warning') . '</p>';
    }
    $set = static fn (mixed $value): bool => is_numeric($value);
    $mapped = $set($resource['geo_lat'] ?? null) && $set($resource['geo_long'] ?? null);
    if (isset($where['location']['file']) && $mapped) {
        $html .= '<p class="c2pa-check-privacy-warning" data-c2pa-map-warning>' . $t('c2pa_check_map_warning') . '</p>';
    }
    return $html . '</div>';
}
