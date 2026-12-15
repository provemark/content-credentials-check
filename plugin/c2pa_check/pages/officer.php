<?php

declare(strict_types=1);

// SPEC-032: the privacy officer's page, for the library or one collection.
// Administrators only; read-only. Its numbers come from the functions of the
// report (SPEC-006, SPEC-020), so that the two never disagree.

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
require_once __DIR__ . '/../include/levels.php';
require_once __DIR__ . '/../include/setup_page.php';
require_once __DIR__ . '/../include/report.php';
require_once __DIR__ . '/../include/report_data.php';
require_once __DIR__ . '/../include/environment.php';
require_once __DIR__ . '/../include/verification.php';
require_once __DIR__ . '/../include/officer.php';
require_once __DIR__ . '/../include/officer_data.php';
require_once __DIR__ . '/../include/guard.php';
require_once __DIR__ . '/../include/linkability.php';
require_once __DIR__ . '/../include/link_data.php';
require_once __DIR__ . '/../include/permissions.php';

$c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);

if (!c2pa_check_may_read()) {
    exit(escape($c2pa_check_lang['error-permissiondenied'] ?? 'Permission denied.'));
}

$c2pa_check_title = '<h1>'
    . escape($c2pa_check_lang['c2pa_check_officer_title'] ?? 'c2pa_check_officer_title') . '</h1>';

// AC2: ?collection=<number>, from the address only, as SPEC-020 reads it
$c2pa_check_asked = array_key_exists('collection', $_GET);
$c2pa_check_collection = $c2pa_check_asked ? c2pa_check_report_collection($_GET['collection']) : null;
$c2pa_check_ref = $c2pa_check_collection['ref'] ?? null;

include __DIR__ . '/../../../include/header.php';
if ($c2pa_check_asked && $c2pa_check_collection === null) {
    echo '<div class="BasicsBox c2pa-check-officer">' . $c2pa_check_title
        . '<p>' . escape($c2pa_check_lang['c2pa_check_collection_unavailable'] ?? '') . '</p></div>';
    include __DIR__ . '/../../../include/footer.php';
    exit();
}

$c2pa_check_profile = c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null);

// AC4: the download setting, as the download reads it (SPEC-026 to SPEC-030)
$c2pa_check_mode = c2pa_check_guard_mode($GLOBALS['c2pa_check_guard'] ?? null);
$c2pa_check_setting = [
    'mode' => $c2pa_check_mode,
    'signs' => $c2pa_check_mode === 'clean_sign' ? c2pa_check_guard_signer() !== null : null,
    'link' => ($GLOBALS['c2pa_check_link'] ?? null) === 'on',
    'unchanged' => ($GLOBALS['c2pa_check_unchanged'] ?? null) === 'on',
];
$c2pa_check_downloads = ['to_review' => 0, 'not_checked' => 0, 'forms' => []];
// AC1: every kind counts a resource once, wherever it was found. AC3: the
// marks that count, with who made them; read as the report reads them. AC4:
// what a download would give, from the same rows
$c2pa_check_kinds = [];
$c2pa_check_reviewers = [];
[$c2pa_check_report, $c2pa_check_known] = c2pa_check_report_with_marks(
    static fn (int $after, int $limit): ?array => c2pa_check_report_rows_page($after, $limit, $c2pa_check_ref, true),
    static function (
        array $rows
    ) use (
        &$c2pa_check_reviewers,
        &$c2pa_check_downloads,
        $c2pa_check_setting,
        $c2pa_check_profile
    ): ?array {
        $marked = c2pa_check_report_rows_marked($rows, true);
        foreach ($marked ?? [] as $row) {
            $c2pa_check_reviewers = c2pa_check_officer_add_review($c2pa_check_reviewers, $row);
            if (is_array($row)) {
                $c2pa_check_downloads = c2pa_check_officer_add_download_row(
                    $c2pa_check_downloads,
                    $row,
                    $c2pa_check_setting,
                    $c2pa_check_profile
                );
            }
        }
        return $marked;
    },
    static function (callable $page, bool $known) use (&$c2pa_check_kinds, $c2pa_check_profile): ?array {
        $c2pa_check_kinds = [];
        return c2pa_check_report_stream(
            $page,
            1000,
            0,
            static function (array $item) use (&$c2pa_check_kinds): void {
                $c2pa_check_kinds = c2pa_check_officer_add_kinds($c2pa_check_kinds, $item['places']);
            },
            $c2pa_check_profile
        );
    }
);
$c2pa_check_reviewed = $c2pa_check_report === null || !$c2pa_check_known ? null
    : ['to_review' => $c2pa_check_report['to_review'], 'reviewed' => $c2pa_check_report['reviewed']];
$c2pa_check_names = $c2pa_check_reviewed === null ? null : c2pa_check_report_query(
    static fn (): array => c2pa_check_officer_names(array_keys($c2pa_check_reviewers))
);
// AC4: the resources not yet checked count as well; AC7: unknown when anything could not be read
$c2pa_check_unchecked = $c2pa_check_reviewed === null ? null : c2pa_check_officer_unchecked_rows($c2pa_check_ref);
if ($c2pa_check_unchecked === null) {
    $c2pa_check_downloads = null;
} else {
    foreach ($c2pa_check_unchecked as $c2pa_check_row) {
        $c2pa_check_downloads = c2pa_check_officer_add_download_row(
            $c2pa_check_downloads,
            $c2pa_check_row,
            $c2pa_check_setting,
            $c2pa_check_profile
        );
    }
}

// SPEC-031 AC6, AC7: as the report reads them
$c2pa_check_key = c2pa_check_link_key($GLOBALS['scramble_key'] ?? null);
$c2pa_check_same = $c2pa_check_key === null ? null : c2pa_check_report_query(
    static fn (): array => c2pa_check_link_scope_summary(
        c2pa_check_link_scope_shares($c2pa_check_ref, $c2pa_check_key['id']),
        c2pa_check_link_scope_largest($c2pa_check_ref, $c2pa_check_key['id'])
    )
);

$c2pa_check_base = is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/';
$c2pa_check_css_key = $GLOBALS['css_reload_key'] ?? '';
$c2pa_check_yaml_path = dirname(__DIR__) . '/c2pa_check.yaml';
$c2pa_check_yaml = is_file($c2pa_check_yaml_path) ? file_get_contents($c2pa_check_yaml_path) : false;
echo '<div class="BasicsBox c2pa-check-officer">' . $c2pa_check_title
    . c2pa_check_render_officer_print(
        $c2pa_check_base,
        is_scalar($c2pa_check_css_key) ? (string) $c2pa_check_css_key : ''
    )
    . c2pa_check_render_officer_heading([
        'made_at' => date('Y-m-d H:i'),
        'collection' => $c2pa_check_collection,
        'plugin' => c2pa_check_officer_plugin_version($c2pa_check_yaml),
        'verifier' => c2pa_check_installed_verifier_version(
            ['checks' => [c2pa_check_verifier(dirname(__DIR__) . '/vendor')]]
        ),
        'profile' => $c2pa_check_profile,
    ], $c2pa_check_lang)
    . c2pa_check_render_officer_checked(c2pa_check_report_scope($c2pa_check_ref), $c2pa_check_lang)
    . c2pa_check_render_officer_personal(
        $c2pa_check_report === null ? null
            : ['kinds' => $c2pa_check_kinds, 'levels' => $c2pa_check_report['levels'],
                'map' => $c2pa_check_report['map']],
        $c2pa_check_profile,
        $c2pa_check_lang
    )
    . c2pa_check_render_officer_reviewed(
        $c2pa_check_reviewed,
        $c2pa_check_reviewed === null ? null
            : c2pa_check_officer_reviewers($c2pa_check_reviewers, $c2pa_check_names),
        $c2pa_check_lang
    )
    . c2pa_check_render_officer_downloads($c2pa_check_setting, $c2pa_check_downloads, $c2pa_check_lang)
    . c2pa_check_render_officer_same(
        $c2pa_check_key !== null,
        $c2pa_check_same,
        $c2pa_check_ref !== null,
        $c2pa_check_lang
    )
    . c2pa_check_render_officer_limits($c2pa_check_lang)
    . '</div>';
include __DIR__ . '/../../../include/footer.php';
