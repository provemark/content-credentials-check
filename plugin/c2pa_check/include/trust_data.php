<?php

declare(strict_types=1);

// SPEC-035: the trust lists in the database, and what the forms on the setup
// page ask for.

/**
 * The lists, without their content, with fullname and username of who added
 * each (null when that user is gone). Null: they cannot be read.
 *
 * @return list<array<array-key, mixed>>|null
 */
function c2pa_check_trust_rows(): ?array
{
    require_once __DIR__ . '/database.php';

    try {
        return array_values(array_filter(c2pa_check_query(
            'SELECT t.ref, t.kind, t.form, t.sha256, t.certificates, t.issued, t.sequence, t.added_by, t.added_at,'
                . ' u.fullname, u.username'
                . ' FROM c2pa_check_trust t LEFT JOIN user u ON u.ref = t.added_by ORDER BY t.kind, t.ref'
        ), 'is_array'));
    } catch (Throwable) {
        return null;
    }
}

/**
 * AC4, AC11: the trust lists as every check uses them, with their identity.
 * Not ok: they cannot be read or used, and a check goes on without any.
 * Never throws. The verifier must be loaded.
 *
 * @return array{settings: Provemark\C2paVerifier\Trust\TrustSettings|null, id: string, ok: bool}
 */
function c2pa_check_trust_used(): array
{
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/trust.php';

    try {
        $rows = array_filter(c2pa_check_query('SELECT kind, sha256, content FROM c2pa_check_trust'), 'is_array');
        $used = c2pa_check_trust_settings(array_values($rows));
    } catch (Throwable) {
        $used = null;
    }
    return $used === null ? ['settings' => null, 'id' => '', 'ok' => false] : $used + ['ok' => true];
}

/**
 * Does what a form in the section asks for. ResourceSpace has already
 * refused a POST without its CSRF token (include/authenticate.php).
 *
 * Null: refused, and nothing was read or written (AC3). Otherwise one of
 * C2PA_CHECK_TRUST_OUTCOMES; only with "added" or "removed" did anything
 * change.
 *
 * @param array<array-key, mixed> $post
 * @param array<array-key, mixed> $files
 * @param (callable(string): bool)|null $uploaded whether PHP received this file with the request;
 *                                                null: is_uploaded_file()
 */
function c2pa_check_trust_post(
    bool $active,
    mixed $method,
    array $post,
    array $files,
    mixed $user,
    ?callable $uploaded = null,
): ?string {
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/trust.php';

    $uploaded ??= is_uploaded_file(...);
    $number = '/\A[1-9][0-9]{0,9}\z/';
    $userRef = is_int($user) ? (string) $user : $user;
    if (
        !$active || $method !== 'POST' || !checkperm('a')
        || !is_string($userRef) || preg_match($number, $userRef) !== 1
    ) {
        return null;
    }
    $action = $post['action'] ?? null;
    $list = $post['list'] ?? null;
    $kind = $post['kind'] ?? null;
    try {
        if ($action === 'remove' && is_string($list) && preg_match($number, $list) === 1) {
            c2pa_check_query('DELETE FROM c2pa_check_trust WHERE ref = ?', ['i', (int) $list]);
            return 'removed';
        }
        if ($action === 'add' && ($kind === 'signers' || $kind === 'timestamps')) {
            $file = $files['trust_list'] ?? null;
            return c2pa_check_trust_add(is_array($file) ? $file : [], $kind, (int) $userRef, $uploaded);
        }
    } catch (Throwable) {
        return 'failed';
    }
    return null;
}

/**
 * AC1, AC2: stores an uploaded list, or says why not. The file's name is not
 * kept. The content is stored as base64: it need not be UTF-8, and what is
 * read back must be what was uploaded. Throws when the database refuses.
 *
 * @param array<array-key, mixed> $file one entry of $_FILES
 * @param 'signers'|'timestamps' $kind
 * @param callable(string): bool $uploaded
 */
function c2pa_check_trust_add(array $file, string $kind, int $user, callable $uploaded): string
{
    require_once __DIR__ . '/environment.php';

    $error = $file['error'] ?? null;
    if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE, UPLOAD_ERR_NO_FILE], true)) {
        return 'size';
    }
    $path = $file['tmp_name'] ?? null;
    if ($error !== UPLOAD_ERR_OK || !is_string($path) || !$uploaded($path)) {
        return 'failed';
    }
    $content = file_get_contents($path, false, null, 0, C2PA_CHECK_TRUST_BYTES + 1);
    if ($content === false || c2pa_check_verifier(dirname(__DIR__) . '/vendor')['ok'] !== true) {
        return 'failed';
    }
    $read = c2pa_check_trust_read($content, $kind);
    if ($read['outcome'] !== 'ok') {
        return $read['outcome'];
    }
    $there = c2pa_check_query(
        'SELECT ref FROM c2pa_check_trust WHERE kind = ? AND sha256 = ?',
        ['s', $kind, 's', $read['sha256']]
    );
    if ($there !== []) {
        return 'there';
    }
    c2pa_check_query(
        'INSERT INTO c2pa_check_trust (kind, form, sha256, content, certificates, issued, sequence, added_by,'
            . ' added_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        ['s', $kind, 's', $read['form'], 's', $read['sha256'], 's', base64_encode($content),
            'i', $read['certificates'], 's', $read['issued'], 'i', $read['sequence'], 'i', $user,
            's', date('Y-m-d H:i:s')]
    );
    return 'added';
}
