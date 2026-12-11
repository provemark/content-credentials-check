<?php

declare(strict_types=1);

// SPEC-023: the values behind the findings, as HTML for the administrator
// who asks for them. Pure: nothing is read, stored or logged here.

// AC3: at most this many values per kind and place, of this many characters.
const C2PA_CHECK_VALUES_MAX = 100;
const C2PA_CHECK_VALUE_LENGTH = 500;

// AC2: kinds of which the page says only that they are there.
const C2PA_CHECK_VALUES_NOT_SHOWN = ['maker_note', 'embedded_image', 'after_image', 'identity'];

/**
 * AC1: each kind, each place, and the fields and values found there, in the
 * order of the panel. Empty when nothing was found.
 *
 * @param list<array{category: string, where: string, item: string, values: list<mixed>}> $found as
 *     c2pa_check_file_found() and c2pa_check_manifest_found() give it
 * @param array<string, string> $lang
 */
function c2pa_check_render_values(array $found, array $lang, string $profile): string
{
    require_once __DIR__ . '/levels.php';

    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e($lang[$key] ?? $key);

    $entries = [];
    foreach ($found as $entry) {
        $entries[$entry['category']][$entry['where']][] = $entry;
    }
    if ($entries === []) {
        return '';
    }

    $html = '<ul class="c2pa-check-values">';
    foreach (c2pa_check_categories_by_level($profile) as $category) {
        if (!isset($entries[$category])) {
            continue;
        }
        $html .= '<li data-category="' . $category . '">'
            . '<strong>' . $t('c2pa_check_category_' . $category) . '</strong>';
        foreach (['file', 'manifest', 'ingredient_manifest'] as $place) {
            if (!isset($entries[$category][$place])) {
                continue;
            }
            $html .= '<p data-place="' . $place . '">' . $t(c2pa_check_where_key($category, $place)) . '</p>';
            $fields = '';
            $count = 0;
            $texts = in_array($category, C2PA_CHECK_VALUES_NOT_SHOWN, true)
                ? [] : c2pa_check_place_texts($entries[$category][$place]);
            foreach ($texts as [$item, $text]) {
                if (++$count > C2PA_CHECK_VALUES_MAX) {
                    break;
                }
                // bdi: a value written from right to left does not turn the text around it
                $fields .= '<dt>' . $e($item) . '</dt><dd><bdi>' . $e($text) . '</bdi></dd>';
            }
            $html .= $fields === '' ? '<p>' . $t('c2pa_check_values_present') . '</p>' : '<dl>' . $fields . '</dl>';
            if ($count > C2PA_CHECK_VALUES_MAX) {
                $html .= '<p>' . $t('c2pa_check_values_more') . '</p>';
            }
        }
        $html .= '</li>';
    }
    return $html . '</ul>';
}

/**
 * The field and the text of each value found in one place.
 *
 * @param list<array{category: string, where: string, item: string, values: list<mixed>}> $entries
 * @return \Generator<int, array{string, string}>
 */
function c2pa_check_place_texts(array $entries): \Generator
{
    foreach ($entries as $entry) {
        foreach (c2pa_check_value_texts($entry['values']) as $text) {
            yield [$entry['item'], $text];
        }
    }
}

/**
 * The texts in a value: one per string or number in it, after the names of
 * the parts it is in ("geo/lat: 1").
 *
 * @return \Generator<int, string>
 */
function c2pa_check_value_texts(mixed $value, string $part = ''): \Generator
{
    if (is_array($value)) {
        foreach ($value as $key => $inner) {
            $name = is_string($key) ? c2pa_check_clean_value($key) : '';
            yield from c2pa_check_value_texts($inner, $name === '' || $part === '' ? $part . $name : "$part/$name");
        }
        return;
    }
    $text = match (true) {
        is_bool($value) => $value ? 'true' : 'false',
        is_scalar($value) => c2pa_check_clean_value((string) $value),
        default => '',
    };
    if ($text !== '') {
        $text = $part === '' ? $text : "$part: $text";
        yield mb_strlen($text) > C2PA_CHECK_VALUE_LENGTH
            ? mb_substr($text, 0, C2PA_CHECK_VALUE_LENGTH) . '…' : $text;
    }
}

/**
 * AC3: $value as text on one line, without control characters and without
 * the characters that turn the direction of text.
 */
function c2pa_check_clean_value(string $value): string
{
    $value = (string) preg_replace(
        '/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u',
        '',
        mb_scrub($value, 'UTF-8')
    );
    return trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', $value));
}

/**
 * The page with the values of one resource.
 *
 * @param array{found: list<array{category: string, where: string, item: string, values: list<mixed>}>,
 *     complete: bool, sha256: string|null} $read as c2pa_check_read_values() gives it
 * @param string|null           $checked the SHA-256 of the file that was last checked
 * @param array<string, string> $lang
 */
function c2pa_check_render_values_page(
    array $read,
    ?string $checked,
    array $lang,
    string $profile,
    string $backUrl,
): string {
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e($lang['c2pa_check_values_' . $key] ?? 'c2pa_check_values_' . $key);

    $html = '<div class="BasicsBox c2pa-check-values-page"><h1>' . $t('title') . '</h1>'
        . '<p><a href="' . $e($backUrl) . '">' . $t('back') . '</a></p>'
        . '<p>' . $t('note') . '</p>';
    if ($checked !== null && $read['sha256'] !== null && $checked !== $read['sha256']) {
        $html .= '<p role="alert"><strong>' . $t('changed') . '</strong></p>';
    }
    if (!$read['complete']) {
        $html .= '<p role="alert"><strong>' . $t('incomplete') . '</strong></p>';
    } elseif ($read['found'] === []) {
        $html .= '<p>' . $t('none') . '</p>';
    }
    return $html . c2pa_check_render_values($read['found'], $lang, $profile) . '</div>';
}

/**
 * AC1: the button in the panel, for administrators with full access.
 *
 * @param array<string, string> $lang
 * @param string $action    the address the form is sent to
 * @param string $tokenHtml ResourceSpace's CSRF token, as HTML
 */
function c2pa_check_render_values_form(int $ref, array $lang, string $action, string $tokenHtml): string
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<form method="post" action="' . $e($action) . '" class="c2pa-check-values-form">' . $tokenHtml
        . '<input type="hidden" name="ref" value="' . $ref . '"><input type="submit" value="'
        . $e($lang['c2pa_check_values_button'] ?? 'c2pa_check_values_button') . '"></form>';
}
