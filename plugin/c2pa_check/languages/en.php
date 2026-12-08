<?php

// SPEC-001: every string the plugin shows, in English.

$lang['c2pa_check_title'] = 'Content Credentials check';
$lang['c2pa_check_environment'] = 'Environment';
$lang['c2pa_check_intro'] = 'The plugin works only when every requirement below is met. '
    . 'It never changes a resource or a file.';
$lang['c2pa_check_operational'] = 'The plugin is operational.';
$lang['c2pa_check_not_operational'] = 'The plugin is not operational: '
    . 'it does nothing until every requirement below is met.';

$lang['c2pa_check_column_requirement'] = 'Requirement';
$lang['c2pa_check_column_result'] = 'Result';
$lang['c2pa_check_column_found'] = 'Found';

$lang['c2pa_check_check_php'] = 'PHP 8.3 or later';
$lang['c2pa_check_check_openssl'] = 'PHP extension openssl';
$lang['c2pa_check_check_mbstring'] = 'PHP extension mbstring';
$lang['c2pa_check_check_verifier'] = 'Bundled verifier (provemark/c2pa-verifier)';
$lang['c2pa_check_check_exiftool'] = 'ExifTool';

$lang['c2pa_check_reason_ok'] = 'OK';
$lang['c2pa_check_reason_too_old'] = 'Too old';
$lang['c2pa_check_reason_missing'] = 'Missing';
$lang['c2pa_check_reason_mismatch'] = 'Version does not match the version Composer installed';
$lang['c2pa_check_reason_elsewhere'] = 'Loaded from outside the plugin';
$lang['c2pa_check_reason_not_loadable'] = 'Could not be loaded';
$lang['c2pa_check_reason_not_attempted'] = 'Not attempted';
$lang['c2pa_check_reason_not_found'] = 'Not found';
$lang['c2pa_check_reason_not_working'] = 'Does not run';
