<?php

declare(strict_types=1);

// SPEC-033: the page "Review together": the resources to review in the
// library or one collection, in groups with the same kinds of data.
// Administrators only.

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
require_once __DIR__ . '/../include/levels.php';
require_once __DIR__ . '/../include/setup_page.php';
require_once __DIR__ . '/../include/report.php';
require_once __DIR__ . '/../include/report_data.php';
require_once __DIR__ . '/../include/review_many.php';
require_once __DIR__ . '/../include/review_many_data.php';

$c2pa_check_lang = c2pa_check_lang_strings($GLOBALS['lang'] ?? []);

if (!checkperm('a')) {
    exit(escape($c2pa_check_lang['error-permissiondenied'] ?? 'Permission denied.'));
}

// AC5: ?collection=<number>, from the address only, as SPEC-020 reads it;
// one that is not there is never the library instead
$c2pa_check_asked = array_key_exists('collection', $_GET);
$c2pa_check_collection = $c2pa_check_asked ? c2pa_check_report_collection($_GET['collection']) : null;
$c2pa_check_ref = $c2pa_check_collection['ref'] ?? null;

include __DIR__ . '/../../../include/header.php';
echo '<div class="BasicsBox c2pa-check-many"><h1>'
    . escape($c2pa_check_lang['c2pa_check_many_title'] ?? 'c2pa_check_many_title') . '</h1>';
if ($c2pa_check_asked && $c2pa_check_collection === null) {
    echo '<p>' . escape($c2pa_check_lang['c2pa_check_collection_unavailable'] ?? '') . '</p>';
} else {
    echo ($c2pa_check_collection === null ? '' : '<p data-c2pa-collection="' . $c2pa_check_collection['ref'] . '">'
            . escape($c2pa_check_lang['c2pa_check_collection'] ?? '') . ': <bdi>'
            . escape($c2pa_check_collection['name']) . '</bdi> (' . $c2pa_check_collection['ref'] . ')</p>')
        . c2pa_check_render_review_groups(
            c2pa_check_review_many_groups(
                $c2pa_check_ref,
                c2pa_check_profile($GLOBALS['c2pa_check_profile'] ?? null)
            ),
            $c2pa_check_lang
        );
}
echo '</div>';
include __DIR__ . '/../../../include/footer.php';
