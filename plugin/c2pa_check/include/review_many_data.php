<?php

declare(strict_types=1);

// SPEC-033: marks several resources as reviewed in one go, each under the
// rules of SPEC-022, and undoes such a go.

const C2PA_CHECK_REVIEW_MANY = 100;

/**
 * Does what the form on the page "Review together" asks for. ResourceSpace
 * has already refused a POST without its CSRF token (include/authenticate.php).
 *
 * Null: refused, and nothing was read or written (AC5). Otherwise the outcome:
 * - "done": 'marked' resources have a mark, all with the time 'at'; those in
 *   'refused' have not, because they are not as the page showed them, or may
 *   not be opened (AC4);
 * - "nothing": nothing was ticked;
 * - "undone": the marks of the go 'at' are gone, 'marked' of them (AC7);
 * - "failed": the database refused, and nothing was stored or removed (AC6).
 *
 * @param array<array-key, mixed> $post action "mark" with ticked[], each
 *     "<resource>-<token>"; or action "undo" with at and marked, as "done" gave them
 * @return array{outcome: 'done'|'nothing'|'undone'|'failed', at: string, marked: int, refused: list<int>}|null
 */
function c2pa_check_review_many_post(bool $active, mixed $method, array $post, mixed $user): ?array
{
    require_once __DIR__ . '/database.php';

    $userRef = is_int($user) ? (string) $user : $user;
    if (
        !$active || $method !== 'POST' || !checkperm('a')
        || !is_string($userRef) || preg_match('/\A[1-9][0-9]{0,9}\z/', $userRef) !== 1
    ) {
        return null;
    }
    $nothing = ['at' => '', 'marked' => 0, 'refused' => []];

    $action = $post['action'] ?? null;
    if ($action === 'mark') {
        $ticked = c2pa_check_review_many_ticked($post['ticked'] ?? []);
        if ($ticked === null || $ticked === []) {
            return $ticked === null ? null : ['outcome' => 'nothing'] + $nothing;
        }
        $work = static function () use ($ticked, $userRef): array {
            $at = date('Y-m-d H:i:s');
            [$marked, $refused] = c2pa_check_review_many_store($ticked, (int) $userRef, $at);
            return ['outcome' => 'done', 'at' => $at, 'marked' => $marked, 'refused' => $refused];
        };
    } elseif ($action === 'undo') {
        $at = $post['at'] ?? null;
        $marked = $post['marked'] ?? null;
        $date = is_string($at) ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $at) : false;
        if (
            !is_string($at) || $date === false || $date->format('Y-m-d H:i:s') !== $at
            || !is_string($marked) || preg_match('/\A[1-9][0-9]{0,2}\z/', $marked) !== 1
            || (int) $marked > C2PA_CHECK_REVIEW_MANY
        ) {
            return null;
        }
        $work = static fn (): array => ['outcome' => 'undone', 'at' => $at, 'refused' => [],
            'marked' => c2pa_check_review_many_undo((int) $userRef, $at, (int) $marked)];
    } else {
        return null;
    }

    try {
        return c2pa_check_with_exceptions($work);
    } catch (Throwable) {
        return ['outcome' => 'failed'] + $nothing;
    }
}

/**
 * The ticked resources with the token that the page gave each. Null when
 * there are more than a page holds, or one is not a resource with its token,
 * or is there twice.
 *
 * @return array<int, string>|null
 */
function c2pa_check_review_many_ticked(mixed $boxes): ?array
{
    if (!is_array($boxes) || count($boxes) > C2PA_CHECK_REVIEW_MANY) {
        return null;
    }
    $ticked = [];
    foreach ($boxes as $box) {
        if (!is_string($box) || preg_match('/\A([1-9][0-9]{0,9})-([0-9a-f]{64})\z/', $box, $parts) !== 1) {
            return null;
        }
        if (array_key_exists((int) $parts[1], $ticked)) {
            return null;
        }
        $ticked[(int) $parts[1]] = $parts[2];
    }
    return $ticked;
}

/**
 * Marks those of $ticked that are as they were shown and may be opened, in
 * one statement: all of them, or none. Throws when the database refuses.
 *
 * @param non-empty-array<int, string> $ticked resource => token
 * @return array{int, list<int>} how many were marked, and which were refused
 */
function c2pa_check_review_many_store(array $ticked, int $user, string $at): array
{
    require_once __DIR__ . '/review.php';
    require_once __DIR__ . '/review_data.php';

    if (!c2pa_check_tables_ready()) {
        throw new RuntimeException('c2pa_check: the tables are not complete');
    }
    $states = [];
    foreach (c2pa_check_review_rows(array_keys($ticked)) as $row) {
        if (is_array($row) && is_numeric($row['ref'] ?? null)) {
            $states[(int) $row['ref']] = c2pa_check_review_state($row);
        }
    }
    $marked = [];
    foreach ($ticked as $ref => $token) {
        $state = $states[$ref] ?? null;
        if (
            $state !== null && c2pa_check_review_token($state) === $token
            && in_array(get_resource_access($ref), [0, 1, '0', '1'], true)
        ) {
            $marked[$ref] = $state;
        }
    }
    if ($marked !== []) {
        $parameters = [];
        foreach ($marked as $ref => $state) {
            array_push($parameters, 'i', $ref, 's', $state['file_sha256'], 's', $state['places']);
            array_push($parameters, 'i', $state['map_copied'] ? 1 : 0, 's', $state['verdict']);
            array_push($parameters, 'i', $user, 's', $at, 'i', count($marked));
        }
        c2pa_check_query(
            'REPLACE INTO c2pa_check_review (resource, file_sha256, places, map_copied, verdict, reviewed_by,'
                . ' reviewed_at, together) VALUES '
                . implode(', ', array_fill(0, count($marked), '(?, ?, ?, ?, ?, ?, ?, ?)')),
            $parameters
        );
    }
    return [count($marked), array_keys(array_diff_key($ticked, $marked))];
}

/**
 * Takes away the marks that $user made in the go at $at; a mark that someone
 * made since has replaced them, and stays. Gives how many there were. Throws
 * when the database refuses.
 */
function c2pa_check_review_many_undo(int $user, string $at, int $together): int
{
    $where = ' WHERE reviewed_by = ? AND reviewed_at = ? AND together = ?';
    $parameters = ['i', $user, 's', $at, 'i', $together];
    $count = count(c2pa_check_query('SELECT resource FROM c2pa_check_review' . $where, $parameters));
    c2pa_check_query('DELETE FROM c2pa_check_review' . $where, $parameters);
    return $count;
}

/**
 * AC1: the resources to review in the library or a collection, in their
 * groups; read as the report reads them, so that the numbers add up to its
 * "To review". Null when the results or the marks cannot be read (AC6).
 *
 * @return list<array{id: string, kinds: list<string>, verdict: string, map: bool, level: string|null, count: int}>|null
 */
function c2pa_check_review_many_groups(?int $collection, string $profile): ?array
{
    require_once __DIR__ . '/report.php';
    require_once __DIR__ . '/report_data.php';
    require_once __DIR__ . '/review_many.php';

    $groups = [];
    $report = c2pa_check_report_stream(
        static function (int $after, int $limit) use ($collection): ?array {
            $rows = c2pa_check_report_rows_page($after, $limit, $collection);
            return $rows === null ? null : c2pa_check_report_rows_marked($rows);
        },
        1000,
        0,
        static function (array $item) use (&$groups): void {
            $groups = c2pa_check_review_groups_add($groups, $item);
        },
        $profile,
        null,
        'open'
    );
    return $report === null ? null : c2pa_check_review_groups_sorted($groups);
}
