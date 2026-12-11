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
