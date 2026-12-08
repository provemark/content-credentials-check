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
 * @param array<array-key, mixed>|null $row   as ps_query() returns it; null: no row
 * @param array<string, string>        $lang
 */
function c2pa_check_render_panel(?array $row, array $lang, bool $isAdmin): string
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e($lang[$key] ?? $key);
    $text = static fn (mixed $value): string => is_string($value) ? $value : '';
    $codeHtml = static fn (mixed $value): string => '<code>' . $e($text($value)) . '</code>';

    $status = 'not-checked';
    $failures = [];
    if ($row !== null) {
        $status = $row['status'] ?? null;
        $failures = c2pa_check_failure_codes($row['failure_codes'] ?? null);
        $known = ['trusted', 'valid', 'invalid', 'none', 'unsupported', 'error'];
        if (!in_array($status, $known, true) || $failures === null) {
            $status = 'error';
            $failures = [];
        }
    }

    $icon = match ($status) {
        'trusted', 'valid' => 'icon-shield-check',
        'invalid' => 'icon-shield-x',
        'none' => 'icon-shield-off',
        'unsupported' => 'icon-shield-minus',
        'not-checked' => 'icon-shield-question-mark',
        default => 'icon-shield-alert',
    };
    // ResourceSpace's own field markup (include/render_functions.php, "item": h3 label, p value)
    $field = static fn (string $class, string $label, string $valueHtml): string => '<div class="' . $class . '">'
        . '<h3>' . $t($label) . '</h3><p>' . $valueHtml . '</p></div>';

    $html = '<div class="RecordBox"><div class="RecordPanel c2pa-check-panel" data-c2pa-status="' . $status . '">'
        . '<div class="Title">' . $t('c2pa_check_panel_title') . '</div>'
        . '<div class="c2pa-check-card">'
        . '<p class="c2pa-check-verdict"><i class="' . $icon . '" aria-hidden="true"></i>'
        . '<span>' . $t('c2pa_check_status_' . str_replace('-', '_', $status)) . '</span></p>';

    if ($status === 'invalid' && $failures !== []) {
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
        if ($isAdmin) {
            $html .= '<div class="c2pa-check-admin" data-c2pa-admin>'
                . $field('item', 'c2pa_check_panel_format', $e($text($row['format'] ?? null)))
                . $field('item', 'c2pa_check_panel_sha256', $codeHtml($row['file_sha256'] ?? null));
            if ($status === 'error' && ($row['status'] ?? null) === 'error') {
                $html .= $field('item', 'c2pa_check_panel_reason', $codeHtml($row['error'] ?? null));
            }
            $html .= '</div>';
        }
    }

    $html .= '<div class="clearerleft"></div></div>';

    return $html . '</div></div>';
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
