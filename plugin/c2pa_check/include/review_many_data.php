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
    require_once __DIR__ . '/permissions.php';

    $userRef = is_int($user) ? (string) $user : $user;
    if (
        !$active || $method !== 'POST' || !c2pa_check_may_review()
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
        $go = c2pa_check_review_many_go($post['at'] ?? null, $post['marked'] ?? null);
        if ($go === null) {
            return null;
        }
        $work = static fn (): array => ['outcome' => 'undone', 'at' => $go[0], 'refused' => [],
            'marked' => c2pa_check_review_many_undo((int) $userRef, $go[0], $go[1])];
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
    $count = c2pa_check_review_many_count($user, $at, $together);
    c2pa_check_query(
        'DELETE FROM c2pa_check_review WHERE reviewed_by = ? AND reviewed_at = ? AND together = ?',
        ['i', $user, 's', $at, 'i', $together]
    );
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
    require_once __DIR__ . '/review_many.php';

    $groups = [];
    $read = c2pa_check_review_many_stream(
        $collection,
        $profile,
        static function (array $item) use (&$groups): void {
            $groups = c2pa_check_review_groups_add($groups, $item);
        }
    );
    return $read ? c2pa_check_review_groups_sorted($groups) : null;
}

/**
 * AC2: one group of c2pa_check_review_many_groups(), and at most a hundred of
 * its resources with a number above $after, the lowest first; from the
 * beginning when there are none above it. 'next' is the number to go on
 * after, when there are more. 'left_out' counts those of this hundred that
 * the user may not open. 'token' null: the resource cannot be
 * marked (SPEC-022), because it is not known which file was checked, or it
 * has changed while this was read.
 *
 * Null: there is no such group (AC5). False: it could not be read (AC6).
 *
 * @return array{
 *     group: array{id: string, kinds: list<string>, verdict: string, map: bool, level: string|null, count: int},
 *     items: list<array{ref: int, verdict: string, places: array<string, list<string>>, token: string|null,
 *         title: string, preview: string}>,
 *     next: int|null,
 *     left_out: int
 * }|false|null
 */
function c2pa_check_review_many_group(?int $collection, string $profile, string $id, int $after): array|false|null
{
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/report.php';
    require_once __DIR__ . '/review_many.php';

    $groups = [];
    $first = [];  // of the whole group
    $above = [];  // above $after; one more than a page, to know whether there is a next
    $read = c2pa_check_review_many_stream(
        $collection,
        $profile,
        static function (array $item) use (&$groups, &$first, &$above, $id, $after): void {
            if (c2pa_check_review_group($item)['id'] !== $id) {
                return;
            }
            $groups = c2pa_check_review_groups_add($groups, $item);
            if (count($first) <= C2PA_CHECK_REVIEW_MANY) {
                $first[] = $item;
            }
            if ($item['ref'] > $after && count($above) <= C2PA_CHECK_REVIEW_MANY) {
                $above[] = $item;
            }
        }
    );
    $found = $above === [] ? $first : $above;
    $page = array_slice($found, 0, C2PA_CHECK_REVIEW_MANY);
    if (!$read || $groups === [] || $page === []) {
        return $read ? null : false;
    }
    try {
        $items = c2pa_check_with_exceptions(static fn (): array => c2pa_check_review_many_items($page));
    } catch (Throwable) {
        return false;
    }
    return [
        'group' => array_values($groups)[0],
        'items' => $items,
        'next' => count($found) > count($page) ? $page[count($page) - 1]['ref'] : null,
        'left_out' => count($page) - count($items),
    ];
}

/**
 * Gives every resource to review to $onListed, read as the report reads
 * them. False when the results or the marks cannot be read.
 *
 * @param callable(array{ref: int, verdict: string, places: array<string, list<string>>, map: bool,
 *     checked_at: string, level?: string|null, reviewed_at?: string}): void $onListed
 */
function c2pa_check_review_many_stream(?int $collection, string $profile, callable $onListed): bool
{
    require_once __DIR__ . '/report.php';
    require_once __DIR__ . '/report_data.php';

    return c2pa_check_report_stream(
        static function (int $after, int $limit) use ($collection): ?array {
            $rows = c2pa_check_report_rows_page($after, $limit, $collection);
            return $rows === null ? null : c2pa_check_report_rows_marked($rows);
        },
        1000,
        0,
        $onListed,
        $profile,
        null,
        'open'
    ) !== null;
}

/**
 * What the page shows of each of $found that may be opened. Throws when the
 * database refuses.
 *
 * @param non-empty-list<array{ref: int, verdict: string, places: array<string, list<string>>, map: bool, ...}> $found
 * @return list<array{ref: int, verdict: string, places: array<string, list<string>>, token: string|null,
 *     title: string, preview: string}>
 */
function c2pa_check_review_many_items(array $found): array
{
    require_once __DIR__ . '/review.php';
    require_once __DIR__ . '/review_data.php';

    $refs = array_column($found, 'ref');
    $states = [];
    foreach (c2pa_check_review_rows($refs) as $row) {
        if (is_array($row) && is_numeric($row['ref'] ?? null)) {
            $states[(int) $row['ref']] = c2pa_check_review_state($row);
        }
    }
    $previews = [];
    $parameters = [];
    foreach ($refs as $ref) {
        array_push($parameters, 'i', $ref);
    }
    $rows = c2pa_check_query(
        'SELECT ref, has_image, preview_extension FROM resource WHERE ref IN ('
            . implode(', ', array_fill(0, count($refs), '?')) . ')',
        $parameters
    );
    foreach ($rows as $row) {
        $hasImage = is_array($row) && is_numeric($row['has_image'] ?? null) && (int) $row['has_image'] !== 0;
        if ($hasImage && is_numeric($row['ref'] ?? null)) {
            $extension = $row['preview_extension'] ?? null;
            $previews[(int) $row['ref']] = is_string($extension) && $extension !== '' ? $extension : 'jpg';
        }
    }

    $items = [];
    foreach ($found as $item) {
        $ref = $item['ref'];
        if (!in_array(get_resource_access($ref), [0, 1, '0', '1'], true)) {
            continue;
        }
        $state = $states[$ref] ?? null;
        // the token stands for what is shown here, and for nothing read later
        $same = $state !== null && $state['verdict'] === $item['verdict'] && $state['map_copied'] === $item['map']
            && $state['places'] === c2pa_check_report_places_text($item['places']);
        $field = $GLOBALS['view_title_field'] ?? null;
        $title = is_numeric($field) ? get_data_by_field($ref, (int) $field) : '';
        $items[] = [
            'ref' => $ref,
            'verdict' => $item['verdict'],
            'places' => $item['places'],
            'token' => $same ? c2pa_check_review_token($state) : null,
            'title' => is_string($title) ? i18n_get_translated($title) : '',
            'preview' => isset($previews[$ref]) ? get_resource_path($ref, false, 'thm', false, $previews[$ref]) : '',
        ];
    }
    return $items;
}

/**
 * The place on the page that the form came from, with what became of it, as
 * the query of an address. Null when it is not a place: then the form is
 * refused before anything is done (AC5).
 *
 * @param array<array-key, mixed> $post
 * @param array{outcome: string, at: string, marked: int, refused: list<int>}|null $result
 */
function c2pa_check_review_many_query(array $post, ?array $result = null): ?string
{
    $patterns = ['collection' => '/\A[1-9][0-9]{0,9}\z/', 'group' => '/\A[0-9a-f]{16}\z/',
        'after' => '/\A(0|[1-9][0-9]{0,9})\z/'];
    $query = [];
    foreach ($patterns as $name => $pattern) {
        if ($name === 'collection' && !array_key_exists($name, $post)) {
            continue;
        }
        $value = $post[$name] ?? null;
        if (!is_string($value) || preg_match($pattern, $value) !== 1) {
            return null;
        }
        if ($name !== 'after' || $value !== '0') {
            $query[$name] = $value;
        }
    }
    if ($result !== null && $result['outcome'] === 'done') {
        if ($result['marked'] > 0) {
            $query += ['at' => $result['at'], 'marked' => (string) $result['marked']];
        }
        if ($result['refused'] !== []) {
            $query['refused'] = implode(',', $result['refused']);
        }
    } elseif ($result !== null && $result['outcome'] === 'undone') {
        $query['undone'] = (string) $result['marked'];
    } elseif ($result !== null) {
        $query['result'] = $result['outcome'];
    }
    return http_build_query($query);
}

/**
 * What the page has to say about the last go, from its address. The marks of
 * that go are looked up ('marked': how many of them are still there): an address alone does not make the page say that
 * something was marked.
 *
 * @param array<array-key, mixed> $get
 * @return array{at: string, together: int, marked: int, refused: list<int>, undone: int|null, result: string}
 */
function c2pa_check_review_many_message(array $get, mixed $user): array
{
    require_once __DIR__ . '/database.php';

    $message = ['at' => '', 'together' => 0, 'marked' => 0, 'refused' => [], 'undone' => null, 'result' => ''];
    $go = c2pa_check_review_many_go($get['at'] ?? null, $get['marked'] ?? null);
    if ($go !== null && is_numeric($user)) {
        try {
            $count = c2pa_check_review_many_count((int) $user, $go[0], $go[1]);
            $message = ['at' => $go[0], 'together' => $go[1], 'marked' => $count] + $message;
        } catch (Throwable) {
            // then it is not said
        }
    }
    $refused = $get['refused'] ?? null;
    if (is_string($refused) && preg_match('/\A[1-9][0-9]{0,9}(,[1-9][0-9]{0,9}){0,99}\z/', $refused) === 1) {
        $message['refused'] = array_map(intval(...), explode(',', $refused));
    }
    $undone = $get['undone'] ?? null;
    if (is_string($undone) && preg_match('/\A[0-9]{1,3}\z/', $undone) === 1) {
        $message['undone'] = (int) $undone;
    }
    $result = $get['result'] ?? null;
    if ($result === 'nothing' || $result === 'failed') {
        $message['result'] = $result;
    }
    return $message;
}

/**
 * The time and the number of a go, as the form or the address has them.
 * Null when they are not.
 *
 * @return array{string, int}|null
 */
function c2pa_check_review_many_go(mixed $at, mixed $marked): ?array
{
    $date = is_string($at) ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $at) : false;
    if (
        !is_string($at) || $date === false || $date->format('Y-m-d H:i:s') !== $at
        || !is_string($marked) || preg_match('/\A[1-9][0-9]{0,2}\z/', $marked) !== 1
        || (int) $marked > C2PA_CHECK_REVIEW_MANY
    ) {
        return null;
    }
    return [$at, (int) $marked];
}

/** How many marks of a go are still there. Throws when the database refuses. */
function c2pa_check_review_many_count(int $user, string $at, int $together): int
{
    return count(c2pa_check_query(
        'SELECT resource FROM c2pa_check_review WHERE reviewed_by = ? AND reviewed_at = ? AND together = ?',
        ['i', $user, 's', $at, 'i', $together]
    ));
}
