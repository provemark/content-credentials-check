<?php

declare(strict_types=1);

// Included by ResourceSpace on pages/view.php while the plugin is active
// (register_plugin()). Defines hook functions only.

/**
 * SPEC-004: the Content Credentials panel (with SPEC-003's personal data for
 * who may read it, SPEC-034), below the resource display area
 * (pages/view.php, hook "custompanels"). view.php has already refused users
 * without access to $ref. Reads the stored row only: no verification, no
 * write. Prints nothing for an external share link ($k) or when the row
 * cannot be read. Returns false so further panels still render.
 */
function HookC2pa_checkViewCustompanels(): bool // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    $shareKey = $GLOBALS['k'] ?? '';
    $ref = $GLOBALS['ref'] ?? null;
    if ((is_string($shareKey) && $shareKey !== '') || !is_numeric($ref)) {
        return false;
    }

    require_once __DIR__ . '/../include/database.php';
    require_once __DIR__ . '/../include/levels.php';
    require_once __DIR__ . '/../include/panel.php';
    require_once __DIR__ . '/../include/permissions.php';
    require_once __DIR__ . '/../include/setup_page.php';

    $hadMode = array_key_exists('use_error_exception', $GLOBALS);
    $previousMode = $GLOBALS['use_error_exception'] ?? null;
    $GLOBALS['use_error_exception'] = true; // a failed query throws instead of exit()
    try {
        $mayRead = c2pa_check_may_read(); // SPEC-034
        $mayReview = c2pa_check_may_review();
        $isAdmin = checkperm('a');
        $rows = c2pa_check_query(
            'SELECT status, format, failure_codes, error, file_sha256, verifier_version, verified_at,'
                . ' timestamp_status, signed_at'
                . ($mayRead ? ', signer_organization, signer_name' : '') // SPEC-016 AC3: not for everyone
                . ' FROM c2pa_check_verification WHERE resource = ?',
            ['i', (int) $ref]
        );
        $row = $rows[0] ?? null;
        $privacy = null;
        $resource = null;
        $downloads = null;
        $review = '';
        if ($mayRead) { // SPEC-003 AC9: not for everyone, so others cause no query
            $privacyRows = c2pa_check_query(
                'SELECT status, findings FROM c2pa_check_privacy WHERE resource = ?',
                ['i', (int) $ref]
            );
            $privacy = is_array($privacyRows[0] ?? null) ? $privacyRows[0] : null;
            try { // SPEC-005 AC8: without the map position the panel still renders
                $resourceRows = c2pa_check_query(
                    'SELECT geo_lat, geo_long, file_extension FROM resource WHERE ref = ?',
                    ['i', (int) $ref]
                );
                $resource = is_array($resourceRows[0] ?? null) ? $resourceRows[0] : null;
            } catch (Throwable) {
                $resource = null;
            }
            $downloads = c2pa_check_view_download_state(is_array($row) ? $row : null, $resource);
            $review = ($mayReview ? c2pa_check_view_values((int) $ref, $privacy) : '')
                . c2pa_check_view_review((int) $ref, is_array($row) ? $row : null, $privacy, $resource, $mayReview)
                . c2pa_check_view_link((int) $ref, is_array($row) ? $row : null, $privacy)
                . c2pa_check_view_same((int) $ref);
        }
        $lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);
        if (!$isAdmin) {
            $lang['c2pa_check_privacy_admin_note'] = $lang['c2pa_check_privacy_reader_note'] ?? '';
        }
        $html = c2pa_check_render_panel(
            is_array($row) ? $row : null,
            $lang,
            $mayRead,
            $privacy,
            $resource,
            $downloads,
            // only who may open the setup page gets the link to it
            !$isAdmin ? '' : (is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/')
                . 'plugins/c2pa_check/pages/setup.php',
            c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null), // SPEC-019 AC9
            $review
        );
    } catch (Throwable) {
        $html = '';
    } finally {
        if ($hadMode) {
            $GLOBALS['use_error_exception'] = $previousMode;
        } else {
            unset($GLOBALS['use_error_exception']);
        }
    }

    echo $html;
    return false;
}

/**
 * SPEC-005 AC9: 'can-break' when downloads of this resource's original can
 * break its Content Credentials, 'unknown' when that cannot be worked out
 * (settings or field count unreadable, no resource row), null otherwise.
 * Only for the verdicts trusted, valid and expired (SPEC-013); no query for any other.
 * SPEC-025 AC8: none while those files are downloaded unchanged.
 *
 * @param array<array-key, mixed>|null $row
 * @param array<array-key, mixed>|null $resource
 */
function c2pa_check_view_download_state(?array $row, ?array $resource): ?string
{
    if ($row === null || !in_array($row['status'] ?? null, ['trusted', 'valid', 'expired'], true)) {
        return null;
    }
    if (($GLOBALS['c2pa_check_unchanged'] ?? null) === 'on') {
        return null;
    }
    if ($resource === null) {
        return 'unknown';
    }
    require_once __DIR__ . '/../include/download_risk.php';
    $extension = $resource['file_extension'] ?? null;
    $causes = c2pa_check_download_causes(
        c2pa_check_download_settings(),
        is_string($extension) ? $extension : null,
        c2pa_check_writable_mapped_fields()
    );
    if ($causes === null) {
        return 'unknown';
    }
    return $causes === [] ? null : 'can-break';
}

/**
 * SPEC-022 AC1: the line and the button to mark the resource as reviewed,
 * from the rows that the panel shows. Empty when there is nothing to review,
 * or when that or the mark cannot be read (AC7). Only for who may read what
 * was found; without $mayReview the line only (SPEC-034 AC2). The caller sets
 * $use_error_exception.
 *
 * @param array<array-key, mixed>|null $row
 * @param array<array-key, mixed>|null $privacy
 * @param array<array-key, mixed>|null $resource
 */
function c2pa_check_view_review(
    int $ref,
    ?array $row,
    ?array $privacy,
    ?array $resource,
    bool $mayReview
): string {
    if ($row === null || $privacy === null || $resource === null) {
        return '';
    }
    require_once __DIR__ . '/../include/review.php';
    require_once __DIR__ . '/../include/review_data.php';

    $state = c2pa_check_review_state([
        'status' => $row['status'] ?? null,
        'file_sha256' => $row['file_sha256'] ?? null,
        'pstatus' => $privacy['status'] ?? null,
        'findings' => $privacy['findings'] ?? null,
        'geo_lat' => $resource['geo_lat'] ?? null,
        'geo_long' => $resource['geo_long'] ?? null,
    ]);
    if ($state === null) {
        return '';
    }
    try {
        $mark = c2pa_check_review_mark($ref);
    } catch (Throwable) {
        return '';
    }
    ob_start();
    generateFormToken('c2pa_check_review');
    return c2pa_check_render_review(
        $ref,
        $state,
        $mark,
        $_GET['c2pa_check_review'] ?? null,
        c2pa_check_lang_strings($GLOBALS['lang'] ?? []),
        (is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/')
            . 'plugins/c2pa_check/pages/review.php',
        (string) ob_get_clean(),
        $mayReview
    );
}

/**
 * SPEC-030 AC8: for a file to review, with clean and sign and the link on,
 * whether downloads by users would be linked to the original, and if not,
 * why. Empty otherwise. Only for who may read what was found; the caller
 * sees to that, and sets $use_error_exception.
 *
 * @param array<array-key, mixed>|null $row
 * @param array<array-key, mixed>|null $privacy
 */
function c2pa_check_view_link(int $ref, ?array $row, ?array $privacy): string
{
    require_once __DIR__ . '/../include/guard.php';

    if (
        !c2pa_check_guard_links()
        || c2pa_check_guard_resource($ref, c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null)) !== 'to_review'
    ) {
        return '';
    }
    return c2pa_check_render_link_panel(
        c2pa_check_link_prediction($row, $privacy),
        c2pa_check_lang_strings($GLOBALS['lang'] ?? [])
    );
}

/**
 * SPEC-031 AC4: how many other resources share a serial number or a signer
 * certificate with this one, under this installation's key. Empty without
 * a usable key (AC7), when it shares nothing, or when that cannot be read
 * (AC8). Only for who may read what was found; the caller sees to that.
 */
function c2pa_check_view_same(int $ref): string
{
    require_once __DIR__ . '/../include/linkability.php';
    require_once __DIR__ . '/../include/link_data.php';
    require_once __DIR__ . '/../include/setup_page.php';

    $key = c2pa_check_link_key($GLOBALS['scramble_key'] ?? null);
    if ($key === null) {
        return '';
    }
    try {
        $shared = c2pa_check_link_shared($ref, $key['id']);
    } catch (Throwable) {
        return '';
    }
    return c2pa_check_render_link_shared(
        $ref,
        $shared,
        c2pa_check_lang_strings($GLOBALS['lang'] ?? []),
        (is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/') . 'pages/search.php'
    );
}

/**
 * SPEC-023 AC1: the button to see the values, when the panel names kinds of
 * personal data and this user has full access to the resource. Only for who
 * may review (SPEC-034): the caller sees to that, and sets $use_error_exception.
 *
 * @param array<array-key, mixed>|null $privacy
 */
function c2pa_check_view_values(int $ref, ?array $privacy): string
{
    require_once __DIR__ . '/../include/report.php';
    require_once __DIR__ . '/../include/values.php';
    require_once __DIR__ . '/../include/values_data.php';

    if (c2pa_check_report_places($privacy['status'] ?? null, $privacy['findings'] ?? null)[0] === []) {
        return '';
    }
    try {
        if (!c2pa_check_full_access($ref)) {
            return '';
        }
    } catch (Throwable) {
        return '';
    }
    ob_start();
    generateFormToken('c2pa_check_values');
    return c2pa_check_render_values_form(
        $ref,
        c2pa_check_lang_strings($GLOBALS['lang'] ?? []),
        (is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/')
            . 'plugins/c2pa_check/pages/values.php',
        (string) ob_get_clean()
    );
}

/**
 * SPEC-026 AC3: the warning above the download options (pages/view.php, hook
 * "renderbeforerecorddownload"), for everyone who can see them, also through
 * a share link. Off: nothing is read (AC2). A share link has the permissions
 * of whoever made it, so with one nobody counts as an administrator.
 * SPEC-027 AC7: with clean, a file in a format that can be cleaned is said
 * to be downloaded as a copy.
 */
function HookC2pa_checkViewRenderbeforerecorddownload(): void // phpcs:ignore PSR1.Methods.CamelCapsMethodName
{
    require_once __DIR__ . '/../include/guard.php';

    $ref = c2pa_check_guard_ref($GLOBALS['ref'] ?? null); // an int on pages/view.php
    if (c2pa_check_guard_mode($GLOBALS['c2pa_check_guard'] ?? null) === 'off' || $ref <= 0) {
        return;
    }
    require_once __DIR__ . '/../include/levels.php';
    require_once __DIR__ . '/../include/setup_page.php';
    require_once __DIR__ . '/../include/clean.php';

    $resource = $GLOBALS['resource'] ?? null; // get_resource_data() on pages/view.php
    $extension = is_array($resource) ? ($resource['file_extension'] ?? null) : null;
    $state = c2pa_check_guard_resource($ref, c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null));
    $administrator = c2pa_check_guard_administrator();
    $copy = c2pa_check_guard_cleans(c2pa_check_guard_mode($GLOBALS['c2pa_check_guard'] ?? null))
        && is_string($extension) && c2pa_check_clean_format($extension) !== null;
    // SPEC-029 AC8: with clean and sign, the organisation; when signing does not work, the file is blocked
    $signer = null;
    if ($copy && $state !== 'clear' && !$administrator && c2pa_check_guard_signs()) {
        $signer = c2pa_check_guard_signer();
        $copy = $signer !== null;
    }
    // SPEC-030 AC8: linked to the original, when it would be
    $linked = $signer !== null && c2pa_check_guard_links() && c2pa_check_guard_link_prediction($ref) === 'linked';
    echo c2pa_check_render_guard_warning(
        $state,
        $administrator,
        c2pa_check_lang_strings($GLOBALS['lang'] ?? []),
        $copy,
        $signer,
        $linked
    );
}
