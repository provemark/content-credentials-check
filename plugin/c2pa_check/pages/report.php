<?php

declare(strict_types=1);

// SPEC-006: the report across the library. Administrators only; read-only.
// ?format=csv gives the list as a CSV download. SPEC-010: rows are read in
// pages of 1 000, so memory does not grow with the library.

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
require_once __DIR__ . '/../include/levels.php';
require_once __DIR__ . '/../include/setup_page.php';
require_once __DIR__ . '/../include/report.php';
require_once __DIR__ . '/../include/report_data.php';
require_once __DIR__ . '/../include/linkability.php';
require_once __DIR__ . '/../include/link_data.php';
require_once __DIR__ . '/../include/officer.php';
require_once __DIR__ . '/../include/review_many.php';
require_once __DIR__ . '/../include/permissions.php';

$c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);

if (!c2pa_check_may_read()) {
    exit(escape($c2pa_check_lang['error-permissiondenied'] ?? 'Permission denied.'));
}

$c2pa_check_base = is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/';

// SPEC-020: ?collection=<number>. From the address only: getval() also reads
// cookies, and gives the default for a list. Present but not a collection that
// this administrator may open: never the report of the library instead (AC4).
$c2pa_check_asked = array_key_exists('collection', $_GET);
$c2pa_check_collection = $c2pa_check_asked ? c2pa_check_report_collection($_GET['collection']) : null;
$c2pa_check_ref = $c2pa_check_collection['ref'] ?? null;
$c2pa_check_page = static fn (int $after, int $limit): ?array
    => c2pa_check_report_rows_page($after, $limit, $c2pa_check_ref);

if ($c2pa_check_asked && $c2pa_check_collection === null) {
    include __DIR__ . '/../../../include/header.php';
    echo '<div class="BasicsBox c2pa-check-report">'
        . '<h1>' . escape($c2pa_check_lang['c2pa_check_report_title'] ?? 'c2pa_check_report_title') . '</h1>'
        . '<p>' . escape($c2pa_check_lang['c2pa_check_collection_unavailable'] ?? '') . '</p>'
        . '</div>';
    include __DIR__ . '/../../../include/footer.php';
    exit();
}

// SPEC-019 AC9: the plugin's setting
$c2pa_check_chosen = c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null);

// SPEC-019 AC7: ?level=high, medium or low; anything else is no choice
$c2pa_check_only = c2pa_check_report_chosen_level(getval('level', ''));

// SPEC-022 AC6: ?review=reviewed or all; anything else: what there is to
// review. From the address only, as above.
$c2pa_check_review = c2pa_check_report_chosen_review($_GET['review'] ?? null);

// SPEC-031 AC6: the kinds that each resource shares with another in scope;
// nothing of it without a usable key (AC7); null when it cannot be read (AC8)
$c2pa_check_key = c2pa_check_link_key($GLOBALS['scramble_key'] ?? null);
$c2pa_check_shares = $c2pa_check_key === null ? null : c2pa_check_report_query(
    static fn (): array => c2pa_check_link_scope_shares($c2pa_check_ref, $c2pa_check_key['id'])
);

if (getval('format', '') === 'csv') {
    // SPEC-010 AC4/AC6: written to a buffer (2 MiB in memory, the rest in a
    // temporary file removed at the end of the request) and sent only when
    // every page was read; otherwise the header line only, as SPEC-006 sends
    // when its query fails.
    $c2pa_check_buffer = fopen('php://temp/maxmemory:2097152', 'w+');
    [$c2pa_check_complete] = $c2pa_check_buffer === false ? [false] : c2pa_check_report_with_marks(
        $c2pa_check_page,
        c2pa_check_report_rows_marked(...),
        static fn (callable $page, bool $known): bool => ftruncate($c2pa_check_buffer, 0)
            && rewind($c2pa_check_buffer)
            && c2pa_check_report_csv_write(
                $page,
                1000,
                $c2pa_check_buffer,
                $c2pa_check_chosen,
                $c2pa_check_only,
                $known ? $c2pa_check_review : 'all',
                $c2pa_check_shares
            )
    );
    // SPEC-031 AC8: without the kinds, the header line only, as for any other failed query
    $c2pa_check_complete = $c2pa_check_complete && ($c2pa_check_key === null || $c2pa_check_shares !== null);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . c2pa_check_report_csv_name($c2pa_check_ref) . '"');
    header('X-Content-Type-Options: nosniff');
    if ($c2pa_check_complete && $c2pa_check_buffer !== false && rewind($c2pa_check_buffer)) {
        fpassthru($c2pa_check_buffer);
    } else {
        echo c2pa_check_report_csv_header($c2pa_check_key === null ? null : []);
    }
    if ($c2pa_check_buffer !== false) {
        fclose($c2pa_check_buffer);
    }
    exit();
}

[$c2pa_check_streamed, $c2pa_check_known] = c2pa_check_report_with_marks(
    $c2pa_check_page,
    c2pa_check_report_rows_marked(...),
    static fn (callable $page, bool $known): ?array => c2pa_check_report_stream(
        $page,
        1000,
        1000,
        null,
        $c2pa_check_chosen,
        $c2pa_check_only,
        $known ? $c2pa_check_review : 'all'
    )
);
$c2pa_check_report = $c2pa_check_streamed ?? c2pa_check_report_build([]);

$c2pa_check_scope = c2pa_check_report_scope($c2pa_check_ref);
// SPEC-031 AC6
$c2pa_check_largest = $c2pa_check_key === null || $c2pa_check_shares === null ? null : c2pa_check_report_query(
    static fn (): array => c2pa_check_link_scope_largest($c2pa_check_ref, $c2pa_check_key['id'])
);
$c2pa_check_same = $c2pa_check_shares === null || $c2pa_check_largest === null
    ? null
    : c2pa_check_link_scope_summary($c2pa_check_shares, $c2pa_check_largest);
$c2pa_check_url = $c2pa_check_base . 'plugins/c2pa_check/pages/report.php';
$c2pa_check_empty = $c2pa_check_collection !== null && ($c2pa_check_scope['in_scope'] ?? null) === 0;

include __DIR__ . '/../../../include/header.php';
echo '<div class="BasicsBox c2pa-check-report">'
    . '<h1>' . escape($c2pa_check_lang['c2pa_check_report_title'] ?? 'c2pa_check_report_title') . '</h1>'
    . ($c2pa_check_collection === null ? '' : c2pa_check_report_collection_heading(
        $c2pa_check_collection,
        $c2pa_check_scope,
        $c2pa_check_lang,
        $c2pa_check_url
    ))
    // SPEC-032 AC9
    . c2pa_check_render_officer_link(
        $c2pa_check_base . 'plugins/c2pa_check/pages/officer.php',
        $c2pa_check_ref,
        $c2pa_check_lang
    )
    // SPEC-033; SPEC-034 AC2: not for who may only read
    . (!c2pa_check_may_review() ? '' : c2pa_check_render_many_link(
        $c2pa_check_base . 'plugins/c2pa_check/pages/review_many.php',
        $c2pa_check_ref,
        $c2pa_check_lang
    ))
    . ($c2pa_check_streamed === null
        ? '<p data-c2pa-report-rows="unreadable">'
            . escape($c2pa_check_lang['c2pa_check_report_rows_unreadable'] ?? '') . '</p>'
        : '')
    . ($c2pa_check_known ? '' : '<p data-c2pa-review="unreadable">'
        . escape($c2pa_check_lang['c2pa_check_review_unknown'] ?? '') . '</p>')
    // SPEC-020 AC6: the heading has said that the collection is empty
    . ($c2pa_check_empty ? '' : c2pa_check_report_summary($c2pa_check_scope, $c2pa_check_report, $c2pa_check_lang)
    . ($c2pa_check_key === null ? '' : c2pa_check_render_link_report(
        $c2pa_check_same,
        $c2pa_check_collection !== null,
        $c2pa_check_lang
    ))
    . c2pa_check_report_rows(
        $c2pa_check_report['list'],
        $c2pa_check_lang,
        1000,
        $c2pa_check_base . 'pages/view.php?ref=',
        $c2pa_check_url . '?format=csv' . ($c2pa_check_ref === null ? '' : '&collection=' . $c2pa_check_ref),
        $c2pa_check_report['listed'],
        $c2pa_check_only,
        $c2pa_check_url . ($c2pa_check_ref === null ? '' : '?collection=' . $c2pa_check_ref),
        !$c2pa_check_known || $c2pa_check_streamed === null ? null : ['chosen' => $c2pa_check_review,
            'to_review' => $c2pa_check_report['to_review'], 'reviewed' => $c2pa_check_report['reviewed']],
        // SPEC-024 AC5: a search is of the library
        $c2pa_check_ref === null ? $c2pa_check_base . 'pages/search.php?search=' : ''
    ))
    . '</div>';
include __DIR__ . '/../../../include/footer.php';
