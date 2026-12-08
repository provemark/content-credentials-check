<?php

declare(strict_types=1);

// SPEC-006: the report across the library. Administrators only; read-only.
// ?format=csv gives the list as a CSV download.

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
require_once __DIR__ . '/../include/setup_page.php';
require_once __DIR__ . '/../include/report.php';
require_once __DIR__ . '/../include/report_data.php';

$c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);

if (!checkperm('a')) {
    exit(escape($c2pa_check_lang['error-permissiondenied'] ?? 'Permission denied.'));
}

$c2pa_check_rows = c2pa_check_report_rows_data();
$c2pa_check_report = c2pa_check_report_build($c2pa_check_rows ?? []);
$c2pa_check_base = is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/';

if (getval('format', '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="c2pa-check-report.csv"');
    header('X-Content-Type-Options: nosniff');
    echo c2pa_check_report_csv($c2pa_check_report['list']);
    exit();
}

$c2pa_check_scope = c2pa_check_report_scope();

include __DIR__ . '/../../../include/header.php';
echo '<div class="BasicsBox c2pa-check-report">'
    . '<h1>' . escape($c2pa_check_lang['c2pa_check_report_title'] ?? 'c2pa_check_report_title') . '</h1>'
    . ($c2pa_check_rows === null
        ? '<p data-c2pa-report-rows="unreadable">'
            . escape($c2pa_check_lang['c2pa_check_report_rows_unreadable'] ?? '') . '</p>'
        : '')
    . c2pa_check_report_summary($c2pa_check_scope, $c2pa_check_report, $c2pa_check_lang)
    . c2pa_check_report_rows(
        $c2pa_check_report['list'],
        $c2pa_check_lang,
        1000,
        $c2pa_check_base . 'pages/view.php?ref=',
        $c2pa_check_base . 'plugins/c2pa_check/pages/report.php?format=csv'
    )
    . '</div>';
include __DIR__ . '/../../../include/footer.php';
