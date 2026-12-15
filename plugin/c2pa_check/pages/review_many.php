<?php

declare(strict_types=1);

// SPEC-033: the page "Review together": the resources to review in the
// library or one collection, in groups with the same kinds of data, and the
// resources of one group with a box for each. A GET shows; a POST marks the
// ticked ones or undoes the last go, and sends the administrator back, so
// that loading the page again does not send the form again. Administrators
// only; ResourceSpace refuses a POST without its CSRF token
// (include/authenticate.php).

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
require_once __DIR__ . '/../include/levels.php';
require_once __DIR__ . '/../include/setup_page.php';
require_once __DIR__ . '/../include/report.php';
require_once __DIR__ . '/../include/report_data.php';
require_once __DIR__ . '/../include/guard.php';
require_once __DIR__ . '/../include/review_many.php';
require_once __DIR__ . '/../include/review_many_data.php';
require_once __DIR__ . '/../include/permissions.php';

$c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);
$c2pa_check_denied = escape($c2pa_check_lang['error-permissiondenied'] ?? 'Permission denied.');

if (!c2pa_check_may_review()) {
    exit($c2pa_check_denied);
}

if (($_SERVER['REQUEST_METHOD'] ?? null) === 'POST') {
    $c2pa_check_plugins = $GLOBALS['plugins'] ?? [];
    $c2pa_check_result = c2pa_check_review_many_query($_POST) === null ? null : c2pa_check_review_many_post(
        is_array($c2pa_check_plugins) && in_array('c2pa_check', $c2pa_check_plugins, true),
        'POST',
        $_POST,
        $GLOBALS['userref'] ?? null
    );
    if ($c2pa_check_result === null) {
        exit($c2pa_check_denied);
    }
    redirect('plugins/c2pa_check/pages/review_many.php?'
        . c2pa_check_review_many_query($_POST, $c2pa_check_result));
}

// AC5: ?collection=<number>, from the address only, as SPEC-020 reads it;
// one that is not there is never the library instead
$c2pa_check_asked = array_key_exists('collection', $_GET);
$c2pa_check_collection = $c2pa_check_asked ? c2pa_check_report_collection($_GET['collection']) : null;
$c2pa_check_ref = $c2pa_check_collection['ref'] ?? null;

$c2pa_check_base = is_string($GLOBALS['baseurl_short'] ?? null) ? $GLOBALS['baseurl_short'] : '/';
$c2pa_check_page = $c2pa_check_base . 'plugins/c2pa_check/pages/review_many.php';
$c2pa_check_library = $c2pa_check_page . ($c2pa_check_ref === null ? '' : '?collection=' . $c2pa_check_ref);
$c2pa_check_profile = c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null);

include __DIR__ . '/../../../include/header.php';
echo '<div class="BasicsBox c2pa-check-many"><h1>'
    . escape($c2pa_check_lang['c2pa_check_many_title'] ?? 'c2pa_check_many_title') . '</h1>';
if ($c2pa_check_asked && $c2pa_check_collection === null) {
    echo '<p>' . escape($c2pa_check_lang['c2pa_check_collection_unavailable'] ?? '') . '</p></div>';
    include __DIR__ . '/../../../include/footer.php';
    exit();
}
if ($c2pa_check_collection !== null) {
    echo '<p data-c2pa-collection="' . $c2pa_check_collection['ref'] . '">'
        . escape($c2pa_check_lang['c2pa_check_collection'] ?? '') . ': <bdi>'
        . escape($c2pa_check_collection['name']) . '</bdi> (' . $c2pa_check_collection['ref'] . ')</p>';
}

$c2pa_check_group = $_GET['group'] ?? null;
$c2pa_check_view = null;
if ($c2pa_check_group !== null) {
    $c2pa_check_after = $_GET['after'] ?? '0';
    $c2pa_check_after = is_string($c2pa_check_after) && preg_match('/\A[0-9]{1,10}\z/', $c2pa_check_after) === 1
        ? (int) $c2pa_check_after : 0;
    $c2pa_check_group = is_string($c2pa_check_group) && preg_match('/\A[0-9a-f]{16}\z/', $c2pa_check_group) === 1
        ? $c2pa_check_group : '';
    ob_start();
    generateFormToken('c2pa_check_review_many');
    $c2pa_check_token = (string) ob_get_clean();
    if ($c2pa_check_group !== '') {
        $c2pa_check_view = c2pa_check_review_many_group(
            $c2pa_check_ref,
            $c2pa_check_profile,
            $c2pa_check_group,
            $c2pa_check_after
        );
        echo c2pa_check_render_review_many_message(
            c2pa_check_review_many_message($_GET, $GLOBALS['userref'] ?? null),
            ($c2pa_check_ref === null ? [] : ['collection' => (string) $c2pa_check_ref])
                + ['group' => $c2pa_check_group, 'after' => (string) $c2pa_check_after],
            $c2pa_check_page,
            $c2pa_check_token,
            $c2pa_check_lang
        );
    }
}
if (is_array($c2pa_check_view)) {
    echo '<p><a href="' . escape($c2pa_check_library) . '">'
        . escape($c2pa_check_lang['c2pa_check_many_groups'] ?? '') . '</a></p>'
        . c2pa_check_render_review_many(
            $c2pa_check_view,
            ['collection' => $c2pa_check_ref, 'after' => $c2pa_check_after,
                'mode' => c2pa_check_guard_mode($GLOBALS['c2pa_check_guard'] ?? null)],
            ['page' => $c2pa_check_page, 'view' => $c2pa_check_base . 'pages/view.php?ref='],
            $c2pa_check_token,
            $c2pa_check_lang
        );
} else {
    // the groups; after the last one of a group has been marked too
    if ($c2pa_check_group !== null && $c2pa_check_view === null) {
        echo '<p data-c2pa-many="empty">' . escape($c2pa_check_lang['c2pa_check_many_empty'] ?? '') . '</p>';
    }
    echo c2pa_check_render_review_groups(
        $c2pa_check_view === false ? null : c2pa_check_review_many_groups($c2pa_check_ref, $c2pa_check_profile),
        $c2pa_check_lang,
        $c2pa_check_library . ($c2pa_check_ref === null ? '?' : '&') . 'group='
    );
}
echo '</div>';
include __DIR__ . '/../../../include/footer.php';
