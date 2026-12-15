<?php

declare(strict_types=1);

// SPEC-026: files with personal data of level High that nobody has reviewed,
// and what the resource page says about them.

/**
 * AC1: the setting, "off" for anything that is not "warn", "block" or, from
 * SPEC-027, "clean", or, from SPEC-029, "clean_sign".
 *
 * @return 'off'|'warn'|'block'|'clean'|'clean_sign'
 */
function c2pa_check_guard_mode(mixed $setting): string
{
    return in_array($setting, ['warn', 'block', 'clean', 'clean_sign'], true) ? $setting : 'off';
}

/** SPEC-029 AC1: whether the mode sends a cleaned copy (SPEC-027), signed or not. */
function c2pa_check_guard_cleans(string $mode): bool
{
    return $mode === 'clean' || $mode === 'clean_sign';
}

/**
 * SPEC-029 AC8: for the resource page with clean and sign, the organisation
 * in the certificate (its name when it has no organisation); null when
 * signing does not work, so that the page warns as with block. AC2's checks
 * without the test signature.
 */
function c2pa_check_guard_signer(): ?string
{
    require_once __DIR__ . '/sign.php';

    $state = c2pa_check_signing_state(
        c2pa_check_signing_config($GLOBALS),
        dirname(__DIR__, 3),
        get_temp_dir(),
        null,
        false
    );
    if (!$state['ok']) {
        return null;
    }
    return ($state['organization'] ?? '') !== '' ? (string) $state['organization'] : (string) $state['name'];
}

/** SPEC-029: whether the setting is "clean and sign". */
function c2pa_check_guard_signs(): bool
{
    return c2pa_check_guard_mode($GLOBALS['c2pa_check_guard'] ?? null) === 'clean_sign';
}

/**
 * SPEC-030 AC8: whether a download would be linked to the original, from
 * what the plugin stored: 'linked'; 'no_credentials' when the original has
 * none; 'not_valid' when they are not valid or trusted, or when the
 * findings are not known; 'expired' when they are valid only here, by a
 * trust list (SPEC-035 AC10); 'action_text' when the text of an action, which
 * cannot be redacted, was found in them. The download itself decides,
 * after signing and the check (AC2, AC4). Pure.
 *
 * @param array<array-key, mixed>|null $row     status, without_lists of c2pa_check_verification
 * @param array<array-key, mixed>|null $privacy status, findings of c2pa_check_privacy
 * @return 'linked'|'no_credentials'|'not_valid'|'expired'|'action_text'
 */
function c2pa_check_link_prediction(?array $row, ?array $privacy): string
{
    require_once __DIR__ . '/verification.php';

    $status = $row['status'] ?? null;
    if (in_array($status, ['none', 'unsupported'], true)) {
        return 'no_credentials';
    }
    $findings = is_array($privacy) && ($privacy['status'] ?? null) === 'done' && is_string($privacy['findings'] ?? null)
        ? json_decode($privacy['findings'], true) : null;
    if (!in_array($status, ['valid', 'trusted'], true) || !is_array($findings)) {
        return 'not_valid';
    }
    if (!c2pa_check_linkable_status($status, $row['without_lists'] ?? null)) {
        return 'expired';
    }
    foreach ($findings as $finding) {
        if (
            is_array($finding) && ($finding['category'] ?? null) === 'action_text'
            && in_array($finding['where'] ?? null, ['manifest', 'ingredient_manifest'], true)
        ) {
            return 'action_text';
        }
    }
    return 'linked';
}

/**
 * SPEC-030 AC8: c2pa_check_link_prediction() for a resource, read from the
 * database; 'not_valid' when that cannot be read.
 *
 * @return 'linked'|'no_credentials'|'not_valid'|'expired'|'action_text'
 */
function c2pa_check_guard_link_prediction(int $ref): string
{
    require_once __DIR__ . '/database.php';

    $first = static function (array $rows): ?array {
        $row = $rows[0] ?? null;
        return is_array($row) ? $row : null;
    };
    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        return c2pa_check_link_prediction(
            $first(c2pa_check_query(
                'SELECT status, without_lists FROM c2pa_check_verification WHERE resource = ?',
                ['i', $ref]
            )),
            $first(c2pa_check_query('SELECT status, findings FROM c2pa_check_privacy WHERE resource = ?', ['i', $ref]))
        );
    } catch (Throwable) {
        return 'not_valid';
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
}

/**
 * SPEC-030 AC8: the panel's line for an administrator: whether downloads
 * by users get a linked copy, and if not, why.
 *
 * @param array<string, string> $lang
 */
function c2pa_check_render_link_panel(string $prediction, array $lang): string
{
    $text = $prediction === 'linked'
        ? ($lang['c2pa_check_link_panel_linked'] ?? 'c2pa_check_link_panel_linked')
        : ($lang['c2pa_check_link_panel_unlinked'] ?? 'c2pa_check_link_panel_unlinked') . ' '
            . ($lang['c2pa_check_link_reason_' . $prediction] ?? 'c2pa_check_link_reason_' . $prediction);
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<p data-c2pa-link="' . $e($prediction) . '">' . $e($text) . '</p>';
}

/** SPEC-030 AC1, AC2: whether a signed copy is linked to the original: clean and sign, with the link on. */
function c2pa_check_guard_links(): bool
{
    return c2pa_check_guard_signs() && ($GLOBALS['c2pa_check_link'] ?? null) === 'on';
}

/**
 * Whether a resource is to review: its highest level in $profile is High
 * and no mark counts for it (SPEC-022 AC3). "not_checked" when its findings
 * are not known (AC7): no row, a check that failed, findings that cannot be
 * read. Pure.
 *
 * @param array<array-key, mixed>|null $privacy  status, findings
 * @param array<array-key, mixed>|null $row      status, file_sha256 of c2pa_check_verification
 * @param array<array-key, mixed>|null $resource geo_lat, geo_long
 * @param array<array-key, mixed>|null $mark     the row of c2pa_check_review
 * @return 'clear'|'to_review'|'not_checked'
 */
function c2pa_check_guard_state(?array $privacy, ?array $row, ?array $resource, ?array $mark, string $profile): string
{
    require_once __DIR__ . '/report.php';
    require_once __DIR__ . '/levels.php';
    require_once __DIR__ . '/review.php';

    if ($privacy === null || ($privacy['status'] ?? null) !== 'done') {
        return 'not_checked';
    }
    [$places, $broken] = c2pa_check_report_places($privacy['status'], $privacy['findings'] ?? null);
    if ($broken) {
        return 'not_checked';
    }
    if (c2pa_check_level($profile, array_keys($places)) !== 'high') {
        return 'clear';
    }
    $state = c2pa_check_review_state([
        'status' => $row['status'] ?? null,
        'file_sha256' => $row['file_sha256'] ?? null,
        'pstatus' => $privacy['status'],
        'findings' => $privacy['findings'] ?? null,
        'geo_lat' => $resource['geo_lat'] ?? null,
        'geo_long' => $resource['geo_long'] ?? null,
    ]);
    return $state !== null && $mark !== null && c2pa_check_review_counts($mark, $state) ? 'clear' : 'to_review';
}

/**
 * c2pa_check_guard_state() for a resource, read from the database. Any
 * failure to read is "not_checked" (AC7). While it runs, ResourceSpace's
 * errorhandler() throws instead of calling exit().
 *
 * @return 'clear'|'to_review'|'not_checked'
 */
function c2pa_check_guard_resource(int $ref, string $profile): string
{
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/review_data.php';

    $first = static function (array $rows): ?array {
        $row = $rows[0] ?? null;
        return is_array($row) ? $row : null;
    };
    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        $privacy = $first(c2pa_check_query(
            'SELECT status, findings FROM c2pa_check_privacy WHERE resource = ?',
            ['i', $ref]
        ));
        $row = $first(c2pa_check_query(
            'SELECT status, file_sha256 FROM c2pa_check_verification WHERE resource = ?',
            ['i', $ref]
        ));
        $resource = $first(c2pa_check_query('SELECT geo_lat, geo_long FROM resource WHERE ref = ?', ['i', $ref]));
        $mark = c2pa_check_review_mark($ref);
        return c2pa_check_guard_state($privacy, $row, $resource, $mark, $profile);
    } catch (Throwable) {
        return 'not_checked';
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
}

/**
 * AC3: the warning above the download options; empty when the file is
 * clear. Only an administrator reads that the file has not been reviewed.
 * SPEC-027 AC7: with $copy (clean, a format that can be cleaned, not an
 * administrator), that the original is downloaded as a copy instead.
 * SPEC-029 AC8: with $signer as well (clean and sign, signing works), that
 * the copy has the Content Credentials of that organisation.
 *
 * @param array<string, string> $lang
 */
function c2pa_check_render_guard_warning(
    string $state,
    bool $administrator,
    array $lang,
    bool $copy = false,
    ?string $signer = null,
    bool $linked = false,
): string {
    $key = match ($state) {
        'to_review' => $administrator ? 'c2pa_check_guard_admin' : 'c2pa_check_guard_user',
        'not_checked' => 'c2pa_check_guard_not_checked',
        default => null,
    };
    if ($key === null) {
        return '';
    }
    $kind = $state === 'to_review' ? 'to-review' : 'not-checked';
    $text = $lang[$key] ?? $key;
    if ($copy && !$administrator) {
        [$key, $kind] = match (true) {
            $signer === null => ['c2pa_check_guard_copy', 'copy'],
            $linked => ['c2pa_check_guard_linked', 'linked'], // SPEC-030 AC8
            default => ['c2pa_check_guard_signed', 'signed'],
        };
        $text = str_replace('%s', $signer ?? '', $lang[$key] ?? $key);
    }
    return '<div class="c2pa-check-download-warning" data-c2pa-download-warning="' . $kind . '"><p><strong>'
        . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</strong></p></div>';
}

/**
 * Permission "a" without a share link: a share link has the permissions of
 * whoever made it (docs/measurements/2026-12-12-download-warning.md).
 */
function c2pa_check_guard_administrator(): bool
{
    $shareKey = $GLOBALS['k'] ?? '';
    return checkperm('a') && (!is_string($shareKey) || $shareKey === '');
}

/**
 * AC4, AC5: whether downloads are blocked for this visitor. With SPEC-027's
 * clean as well: the original is then sent as a cleaned copy when one can be
 * made, also in a collection.
 */
function c2pa_check_guard_blocks(): bool
{
    return in_array(
        c2pa_check_guard_mode($GLOBALS['c2pa_check_guard'] ?? null),
        ['block', 'clean', 'clean_sign'],
        true
    ) && !c2pa_check_guard_administrator();
}

/**
 * SPEC-027 AC2: a checked copy of the file that pages/download.php is about
 * to send ($path, of extension $ext), in ResourceSpace's temporary folder;
 * removed at the end of the request, also when the download is broken off
 * (ResourceSpace does not remove it: docs/measurements/2026-12-12-cleaned-copy.md).
 * Null when no copy passes (AC4). SPEC-029 AC3: with $sign, the copy signed
 * with the organisation's certificate; null when that fails (AC5).
 *
 * @param array<array-key, mixed> $globals
 */
function c2pa_check_guard_clean_download(array $globals, bool $sign = false): ?string
{
    $path = $globals['path'] ?? null;
    $extension = $globals['ext'] ?? null;
    return is_string($path) && is_string($extension) ? c2pa_check_guard_copy($path, $extension, $sign) : null;
}

/**
 * SPEC-027 AC2, AC5: a checked copy of $path in ResourceSpace's temporary
 * folder, removed at the end of the request if it is still there; null when
 * no copy passes (AC4). SPEC-029 AC3, AC5: with $sign, the copy signed with
 * the organisation's certificate, and the copy itself removed at once; null
 * when signing does not work or fails. SPEC-030 AC2: linked to $path, the
 * original, when the setting says so.
 */
function c2pa_check_guard_copy(string $path, string $extension, bool $sign = false): ?string
{
    require_once __DIR__ . '/clean.php';

    $exiftool = get_utility_path('exiftool');
    $identify = get_utility_path('im-identify');
    if (!is_string($exiftool) || !is_string($identify)) {
        return null;
    }
    $copy = c2pa_check_clean_copy($path, $extension, get_temp_dir(), $exiftool, $identify);
    if ($copy !== null && $sign) {
        $cleaned = $copy;
        $original = c2pa_check_guard_links() ? $path : null; // SPEC-030 AC2
        $copy = c2pa_check_guard_sign($cleaned, $extension, $exiftool, $identify, $original);
        unlink($cleaned);
    }
    if ($copy !== null) {
        register_shutdown_function(static function () use ($copy): void {
            if (is_file($copy)) {
                unlink($copy);
            }
        });
    }
    return $copy;
}

/**
 * SPEC-029 AC1, AC3, AC5: the cleaned copy signed with the configured
 * certificate, in ResourceSpace's temporary folder; null when signing does
 * not work (AC2's checks, without the test signature: signing the copy is
 * one) or the signed copy fails AC4. SPEC-030 AC2, AC5: with $original,
 * linked to it as c2pa_check_sign_download() says.
 */
function c2pa_check_guard_sign(
    string $copy,
    string $extension,
    string $exiftool,
    string $identify,
    ?string $original = null,
): ?string {
    require_once __DIR__ . '/sign.php';

    $config = c2pa_check_signing_config($GLOBALS);
    $state = c2pa_check_signing_state($config, dirname(__DIR__, 3), get_temp_dir(), null, false);
    return $state['ok']
        ? c2pa_check_sign_download($copy, $extension, $original, get_temp_dir(), $config, $exiftool, $identify)
        : null;
}

/** A resource number from ResourceSpace (an int, or digits); 0 when it is none. */
function c2pa_check_guard_ref(mixed $ref): int
{
    return is_int($ref) || (is_string($ref) && ctype_digit($ref)) ? max((int) $ref, 0) : 0;
}

/**
 * AC4: whether pages/download.php, with these globals, is about to send the
 * original of a file that is not clear, to a visitor who is blocked. Other
 * sizes and alternative files are as with off, and so is a file that an
 * offline job made for the user (`userfile`): there `$ref` holds the user's
 * number, and a collection's zip was made without the files to review (AC5).
 *
 * @param array<array-key, mixed> $globals
 */
function c2pa_check_guard_download_blocked(array $globals): bool
{
    require_once __DIR__ . '/levels.php';

    $ref = c2pa_check_guard_ref($globals['ref'] ?? null);
    $alternative = $globals['alternative'] ?? -1;
    if (
        $ref === 0 || ($globals['size'] ?? '') !== '' || ($globals['userfiledownload'] ?? '') !== ''
        || !is_numeric($alternative) || (int) $alternative !== -1
        || !c2pa_check_guard_blocks()
    ) {
        return false;
    }
    return c2pa_check_guard_resource($ref, c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null)) !== 'clear';
}

/**
 * AC4: the page sent with HTTP 403 instead of the file.
 *
 * @param array<string, string> $lang
 */
function c2pa_check_render_blocked(array $lang): string
{
    $text = htmlspecialchars(
        $lang['c2pa_check_guard_blocked'] ?? 'c2pa_check_guard_blocked',
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $text . '</title></head>'
        . '<body><p>' . $text . '</p></body></html>';
}

/**
 * AC5: for process_collection_download(), a path where no file is, so that
 * ResourceSpace leaves the original of a file that is not clear out; null:
 * as with off. The original is used when no size is asked for, or when the
 * size asked for is not there.
 *
 * SPEC-027 AC5: with clean, a checked copy of the original when the
 * original is asked for ($size ''); any other size of a file that is not
 * clear is left out, as the hook modifycollectiondownload leaves it out
 * with block. No copy takes the place of a size that is not there:
 * ResourceSpace would then check the right to that size, not to the
 * original.
 */
function c2pa_check_guard_collection_file(mixed $resource, mixed $size, mixed $exists): ?string
{
    require_once __DIR__ . '/levels.php';

    $ref = c2pa_check_guard_ref(is_array($resource) ? ($resource['ref'] ?? null) : null);
    $clean = c2pa_check_guard_cleans(c2pa_check_guard_mode($GLOBALS['c2pa_check_guard'] ?? null));
    if ($ref === 0 || ($size !== '' && $exists !== false && !$clean) || !c2pa_check_guard_blocks()) {
        return null;
    }
    if (c2pa_check_guard_resource($ref, c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null)) === 'clear') {
        return null;
    }
    $extension = is_array($resource) ? ($resource['file_extension'] ?? null) : null;
    if ($clean && $size === '' && is_string($extension)) {
        $copy = c2pa_check_guard_copy(
            get_resource_path($ref, true, '', false, $extension),
            $extension,
            c2pa_check_guard_signs()
        );
        if ($copy !== null) {
            return $copy;
        }
    }
    return sys_get_temp_dir() . '/c2pa_check_left_out_' . bin2hex(random_bytes(8));
}

/**
 * AC5: the state of each resource of a collection, from one query; null
 * when that cannot be read.
 *
 * @return array<int, 'clear'|'to_review'|'not_checked'>|null
 */
function c2pa_check_guard_collection_states(int $collection, string $profile): ?array
{
    require_once __DIR__ . '/database.php';

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true;
    try {
        $rows = c2pa_check_query(
            'SELECT cr.resource, p.status pstatus, p.findings, v.status, v.file_sha256, r.geo_lat, r.geo_long,'
                . ' m.file_sha256 m_file_sha256, m.places m_places, m.map_copied m_map_copied, m.verdict m_verdict'
                . ' FROM collection_resource cr JOIN resource r ON r.ref = cr.resource'
                . ' LEFT JOIN c2pa_check_privacy p ON p.resource = cr.resource'
                . ' LEFT JOIN c2pa_check_verification v ON v.resource = cr.resource'
                . ' LEFT JOIN c2pa_check_review m ON m.resource = cr.resource'
                . ' WHERE cr.collection = ?',
            ['i', $collection]
        );
    } catch (Throwable) {
        return null;
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }
    $states = [];
    foreach ($rows as $row) {
        $ref = is_array($row) ? c2pa_check_guard_ref($row['resource'] ?? null) : 0;
        if ($ref === 0) {
            continue;
        }
        $privacy = ($row['pstatus'] ?? null) === null ? null
            : ['status' => $row['pstatus'], 'findings' => $row['findings'] ?? null];
        $mark = ($row['m_file_sha256'] ?? null) === null ? null : [
            'file_sha256' => $row['m_file_sha256'], 'places' => $row['m_places'] ?? null,
            'map_copied' => $row['m_map_copied'] ?? null, 'verdict' => $row['m_verdict'] ?? null,
        ];
        $states[$ref] = c2pa_check_guard_state($privacy, $row, $row, $mark, $profile);
    }
    return $states;
}

/**
 * AC5: the resources of a collection's download without those that are
 * not clear, how many were taken out, and how many will be cleaned copies;
 * with $states null, none is clear. With $clean (SPEC-027 AC5), those not
 * clear in a format that can be cleaned are kept, to be cleaned copies.
 * Null when $result is not a list of resources (ResourceSpace's search can
 * give a string): then it is left as it is.
 *
 * @param array<int, string>|null $states
 * @return array{list<mixed>, int, int}|null
 */
function c2pa_check_guard_filter(mixed $result, ?array $states, bool $clean = false): ?array
{
    require_once __DIR__ . '/clean.php';

    if (!is_array($result)) {
        return null;
    }
    $kept = [];
    $cleaned = 0;
    foreach ($result as $resource) {
        $ref = is_array($resource) ? c2pa_check_guard_ref($resource['ref'] ?? null) : 0;
        $extension = is_array($resource) ? ($resource['file_extension'] ?? null) : null;
        if ($states !== null && ($states[$ref] ?? null) === 'clear') {
            $kept[] = $resource;
        } elseif ($clean && $ref !== 0 && is_string($extension) && c2pa_check_clean_format($extension) !== null) {
            $kept[] = $resource;
            $cleaned++;
        }
    }
    return [$kept, count($result) - count($kept), $cleaned];
}

/**
 * AC5: the line on the page of a collection's download; empty when nothing
 * is left out.
 *
 * @param array<string, string> $lang
 */
function c2pa_check_render_left_out(int $count, array $lang): string
{
    if ($count <= 0) {
        return '';
    }
    $text = str_replace('%n', (string) $count, $lang['c2pa_check_guard_left_out'] ?? 'c2pa_check_guard_left_out');
    return '<div class="Question c2pa-check-left-out" data-c2pa-left-out="' . $count . '"><p><strong>'
        . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong></p></div>';
}

/**
 * SPEC-027 AC5: the line on the page of a collection's download that says
 * how many files will be cleaned copies; empty when none will.
 *
 * @param array<string, string> $lang
 */
function c2pa_check_render_cleaned(int $count, array $lang): string
{
    if ($count <= 0) {
        return '';
    }
    $text = str_replace('%n', (string) $count, $lang['c2pa_check_guard_cleaned'] ?? 'c2pa_check_guard_cleaned');
    return '<div class="Question c2pa-check-cleaned" data-c2pa-cleaned="' . $count . '"><p><strong>'
        . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong></p></div>';
}

/**
 * AC5: how many files the last call of the hook modifycollectiondownload
 * left out, and (SPEC-027) how many will be cleaned copies; null: it did not
 * run.
 *
 * @param array{left_out: int, cleaned: int}|null $set
 * @return array{left_out: int, cleaned: int}|null
 */
function c2pa_check_guard_counts(?array $set = null, bool $reset = false): ?array
{
    static $counts = null;
    if ($reset || $set !== null) {
        $counts = $set;
    }
    $leftOut = is_array($counts) ? ($counts['left_out'] ?? null) : null;
    $cleaned = is_array($counts) ? ($counts['cleaned'] ?? null) : null;
    return is_int($leftOut) && is_int($cleaned) ? ['left_out' => $leftOut, 'cleaned' => $cleaned] : null;
}
