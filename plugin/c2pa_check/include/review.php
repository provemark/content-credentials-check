<?php

declare(strict_types=1);

// SPEC-022: a resource marked as reviewed. Pure: what there is to review
// about a resource, and whether a mark still counts for it.

/**
 * What there is to review about a resource, from its row as the report reads
 * it plus file_sha256. Null: nothing, because the report does not list it or
 * it is not known which file was checked.
 *
 * @param array<array-key, mixed> $row
 * @return array{file_sha256: string, places: string, map_copied: bool, verdict: string}|null
 */
function c2pa_check_review_state(array $row): ?array
{
    require_once __DIR__ . '/report.php';

    $sha256 = $row['file_sha256'] ?? null;
    if (!is_string($sha256) || preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
        return null;
    }
    $read = c2pa_check_report_row($row);
    if (!$read['listed']) {
        return null;
    }
    return [
        'file_sha256' => $sha256,
        'places' => c2pa_check_report_places_text($read['places']),
        'map_copied' => $read['map'],
        'verdict' => $read['shown'],
    ];
}

/**
 * AC3: whether $mark, a row of c2pa_check_review, counts for the resource as
 * it is $now: the same file, and nothing in it that was not there at the
 * review. A mark that cannot be read does not count.
 *
 * @param array<array-key, mixed> $mark
 * @param array{file_sha256: string, places: string, map_copied: bool, verdict: string} $now
 */
function c2pa_check_review_counts(array $mark, array $now): bool
{
    $places = $mark['places'] ?? null;
    $mapCopied = $mark['map_copied'] ?? null;
    $verdict = $mark['verdict'] ?? null;
    if (
        !is_string($places) || !is_numeric($mapCopied) || !is_string($verdict)
        || ($mark['file_sha256'] ?? null) !== $now['file_sha256']
    ) {
        return false;
    }
    if (array_diff(c2pa_check_review_pairs($now['places']), c2pa_check_review_pairs($places)) !== []) {
        return false;
    }
    if ($now['map_copied'] && (int) $mapCopied !== 1) {
        return false;
    }
    return !in_array($now['verdict'], ['invalid', 'error'], true) || $now['verdict'] === $verdict;
}

/**
 * "location:file+manifest;rights:file" as location:file, location:manifest, rights:file.
 *
 * @return list<string>
 */
function c2pa_check_review_pairs(string $places): array
{
    $pairs = [];
    foreach (explode(';', $places) as $part) {
        [$category, $where] = explode(':', $part, 2) + [1 => ''];
        foreach (explode('+', $where) as $place) {
            $pairs[] = $category . ':' . $place;
        }
    }
    return $pairs;
}

/**
 * AC4: stands for what there was to review, in the form on the page: the
 * mark is refused when it has become something else. Not a secret.
 *
 * @param array{file_sha256: string, places: string, map_copied: bool, verdict: string} $state
 */
function c2pa_check_review_token(array $state): string
{
    return hash('sha256', implode("\n", [
        $state['file_sha256'], $state['places'], $state['map_copied'] ? '1' : '0', $state['verdict'],
    ]));
}

/**
 * SPEC-033 AC8: how many resources were marked in the go that made $mark; 1
 * for one made on the resource's own page, or before this was recorded.
 *
 * @param array<array-key, mixed> $mark
 */
function c2pa_check_review_together(array $mark): int
{
    $together = $mark['together'] ?? null;
    return is_numeric($together) ? max(1, (int) $together) : 1;
}

/**
 * AC1: the line and the button on a resource's page. SPEC-034 AC2: without
 * $mayReview the line only, and nothing when there is no line.
 *
 * @param array{file_sha256: string, places: string, map_copied: bool, verdict: string} $state
 * @param array<array-key, mixed>|null $mark   as c2pa_check_review_mark() gives it
 * @param mixed                  $message      "changed" or "failed": what became of the last request
 * @param array<string, string>  $lang
 * @param string                 $action       the address the form is sent to
 * @param string                 $tokenHtml    ResourceSpace's CSRF token, as HTML
 */
function c2pa_check_render_review(
    int $ref,
    array $state,
    ?array $mark,
    mixed $message,
    array $lang,
    string $action,
    string $tokenHtml,
    bool $mayReview = true,
): string {
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $lang[$key] ?? $key;
    $text = static fn (mixed $value): string => is_string($value) ? $value : '';

    $reviewed = $mark !== null && c2pa_check_review_counts($mark, $state);
    $html = '<div class="clearerleft c2pa-check-review" data-c2pa-review="'
        . ($reviewed ? 'reviewed' : ($mark === null ? 'open' : 'again')) . '">';
    if ($mayReview && ($message === 'changed' || $message === 'failed')) {
        $key = $message === 'changed' ? 'c2pa_check_review_changed' : 'error_generic';
        $html .= '<p role="alert"><strong>' . $e($t($key)) . '</strong></p>';
    }
    if ($reviewed) {
        $who = $text($mark['fullname'] ?? null);
        $who = $who !== '' ? $who : $text($mark['username'] ?? null);
        $who = $who !== '' ? $who : $t('c2pa_check_review_former_user');
        $others = c2pa_check_review_together($mark) - 1;
        $key = $others === 0 ? '' : ($others === 1 ? '_one' : '_many');
        // strtr() does not look again at what it has put in
        $html .= '<p>' . $e(strtr(
            $t('c2pa_check_review_done' . $key),
            ['%u' => $who, '%d' => $text($mark['reviewed_at'] ?? null), '%n' => (string) $others]
        )) . '</p>';
    } elseif ($mark !== null) {
        $html .= '<p>' . $e($t('c2pa_check_review_again')) . '</p>';
    }
    if (!$mayReview) {
        return $mark === null ? '' : $html . '</div>';
    }
    $hidden = static fn (string $name, string $value): string
        => '<input type="hidden" name="' . $name . '" value="' . $value . '">';
    return $html . '<form method="post" action="' . $e($action) . '">' . $tokenHtml
        . $hidden('ref', (string) $ref)
        . $hidden('action', $reviewed ? 'remove' : 'mark')
        . $hidden('shown', c2pa_check_review_token($state))
        . '<input type="submit" value="'
        . $e($t($reviewed ? 'c2pa_check_review_remove' : 'c2pa_check_review_mark')) . '"></form></div>';
}
