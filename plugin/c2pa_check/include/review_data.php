<?php

declare(strict_types=1);

// SPEC-022: the marks in the database, and what the form on a resource's
// page asks for.

/**
 * The mark of a resource, with fullname and username of the user who set it
 * (null when that user is gone); null: no mark. Throws when it cannot be
 * read; the caller sets $use_error_exception.
 *
 * @return array<array-key, mixed>|null
 */
function c2pa_check_review_mark(int $ref): ?array
{
    require_once __DIR__ . '/database.php';

    $rows = c2pa_check_query(
        // m.*: the column "together" can be missing until c2pa_check_tables_ready() has run
        'SELECT m.*, u.fullname, u.username'
            . ' FROM c2pa_check_review m LEFT JOIN user u ON u.ref = m.reviewed_by WHERE m.resource = ?',
        ['i', $ref]
    );
    $mark = $rows[0] ?? null;
    return is_array($mark) ? $mark : null;
}

/**
 * Does what the form on a resource's page asks for. ResourceSpace has
 * already refused a POST without its CSRF token (include/authenticate.php).
 *
 * Null: refused, and nothing was read or written (AC5). Otherwise the
 * resource, and the outcome: "done"; "changed", when the file or the
 * findings are not those that the page showed (AC4); "failed", when the
 * database refused.
 *
 * @param array<array-key, mixed> $post
 * @return array{ref: int, outcome: 'done'|'changed'|'failed'}|null
 */
function c2pa_check_review_post(bool $active, mixed $method, array $post, mixed $user): ?array
{
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/permissions.php';
    require_once __DIR__ . '/review.php';

    $number = '/\A[1-9][0-9]{0,9}\z/';
    $asked = $post['ref'] ?? null;
    $action = $post['action'] ?? null;
    $userRef = is_int($user) ? (string) $user : $user;
    if (
        !$active || $method !== 'POST' || !c2pa_check_may_review()
        || !in_array($action, ['mark', 'remove'], true)
        || !is_string($asked) || preg_match($number, $asked) !== 1
        || !is_string($userRef) || preg_match($number, $userRef) !== 1
    ) {
        return null;
    }
    $ref = (int) $asked;

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true; // a failed query throws instead of exit()
    $outcome = null;
    try {
        if (!in_array(get_resource_access($ref), [0, 1, '0', '1'], true)) {
            return null;
        }
        $outcome = 'failed';
        if ($action === 'remove') {
            c2pa_check_query('DELETE FROM c2pa_check_review WHERE resource = ?', ['i', $ref]);
            $outcome = 'done';
        } else {
            $outcome = c2pa_check_review_store($ref, $post['shown'] ?? null, (int) $userRef) ? 'done' : 'changed';
        }
    } catch (Throwable) {
        // $outcome is still null when it was the access that could not be read
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
    return $outcome === null ? null : ['ref' => $ref, 'outcome' => $outcome];
}

/**
 * What there is to review about $refs, rows for c2pa_check_review_state();
 * none for a resource that is gone or not checked. Throws when the database
 * refuses.
 *
 * @param non-empty-list<int> $refs
 * @return array<mixed>
 */
function c2pa_check_review_rows(array $refs): array
{
    $parameters = [];
    foreach ($refs as $ref) {
        array_push($parameters, 'i', $ref);
    }
    return c2pa_check_query(
        'SELECT r.ref, v.status, v.file_sha256, p.status pstatus, p.findings, r.geo_lat, r.geo_long'
            . ' FROM resource r'
            . ' JOIN c2pa_check_verification v ON v.resource = r.ref'
            . ' JOIN c2pa_check_privacy p ON p.resource = r.ref'
            . ' WHERE r.ref IN (' . implode(', ', array_fill(0, count($refs), '?')) . ')',
        $parameters
    );
}

/**
 * Stores the mark for the resource as it is now, if that is what was $shown.
 * Throws when the database refuses.
 */
function c2pa_check_review_store(int $ref, mixed $shown, int $user): bool
{
    $rows = c2pa_check_review_rows([$ref]);
    $row = $rows[0] ?? null;
    $state = is_array($row) ? c2pa_check_review_state($row) : null;
    if ($state === null || $shown !== c2pa_check_review_token($state)) {
        return false;
    }
    c2pa_check_query(
        'REPLACE INTO c2pa_check_review (resource, file_sha256, places, map_copied, verdict, reviewed_by,'
            . ' reviewed_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
        ['i', $ref, 's', $state['file_sha256'], 's', $state['places'], 'i', $state['map_copied'] ? 1 : 0,
            's', $state['verdict'], 'i', $user, 's', date('Y-m-d H:i:s')]
    );
    return true;
}
