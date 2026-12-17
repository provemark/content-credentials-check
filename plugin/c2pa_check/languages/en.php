<?php

// Every string the plugin shows, in English: SPEC-001 (setup page) and
// SPEC-004 (panel on the resource page).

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
$lang['c2pa_check_check_tables'] = 'Database tables';

$lang['c2pa_check_reason_ok'] = 'OK';
$lang['c2pa_check_reason_too_old'] = 'Too old';
$lang['c2pa_check_reason_missing'] = 'Missing';
$lang['c2pa_check_reason_mismatch'] = 'Version does not match the version Composer installed';
$lang['c2pa_check_reason_elsewhere'] = 'Loaded from outside the plugin';
$lang['c2pa_check_reason_not_loadable'] = 'Could not be loaded';
$lang['c2pa_check_reason_not_attempted'] = 'Not attempted';
$lang['c2pa_check_reason_not_found'] = 'Not found';
$lang['c2pa_check_reason_not_working'] = 'Does not run';
$lang['c2pa_check_reason_tables_incomplete'] = 'A table or column is missing and could not be added';

// SPEC-004: panel on the resource page. Status sentences as approved.
$lang['c2pa_check_panel_title'] = 'Content Credentials';
$lang['c2pa_check_status_trusted'] = 'Content Credentials verified; the signer is on a trust list.';
$lang['c2pa_check_status_valid'] = 'Content Credentials intact: the file has not changed since it was signed. '
    . 'The signer is not checked against a trust list.';
$lang['c2pa_check_status_invalid'] = 'Content Credentials present but they do not verify: '
    . 'the file or its credentials changed after signing, or are damaged.';
// SPEC-013
$lang['c2pa_check_status_expired'] = 'Content Credentials present: the file has not changed since it was signed, '
    . 'but the signer certificate has expired.';
$lang['c2pa_check_timestamp_untrusted'] = 'The file carries a time-stamp of %s (UTC) showing when it was signed. '
    . 'The time-stamp authority is not on a trust list, so the plugin cannot confirm that the certificate '
    . 'was valid then.';
$lang['c2pa_check_timestamp_untrusted_undated'] = 'The file carries a time-stamp showing when it was signed. '
    . 'The time-stamp authority is not on a trust list, so the plugin cannot confirm that the certificate '
    . 'was valid then.';
$lang['c2pa_check_timestamp_none'] = 'The file carries no time-stamp, so when it was signed cannot be confirmed.';
$lang['c2pa_check_status_none'] = 'This file has no Content Credentials.';
$lang['c2pa_check_status_unsupported'] = 'This file format is not checked for Content Credentials.';
$lang['c2pa_check_status_error'] = 'The Content Credentials could not be checked.';
$lang['c2pa_check_status_not_checked'] = 'Not checked. The file was uploaded before the plugin was active.';

$lang['c2pa_check_panel_checked'] = 'Checked';
$lang['c2pa_check_panel_verifier'] = 'Verifier';
$lang['c2pa_check_panel_format'] = 'Format';
$lang['c2pa_check_panel_sha256'] = 'SHA-256 of the checked file';
$lang['c2pa_check_panel_reason'] = 'Reason';

// Failure codes (C2PA 2.4 section 15) with a sentence; others show the code only.
$lang['c2pa_check_code_assertion.dataHash.mismatch'] = 'The file content changed after it was signed.';
$lang['c2pa_check_code_assertion.hashedURI.mismatch'] = 'A part of the Content Credentials changed after signing.';
$lang['c2pa_check_code_claimSignature.mismatch'] = 'The signature does not match what was signed.';
$lang['c2pa_check_code_signingCredential.untrusted'] = 'The signer is not on a trust list.';
$lang['c2pa_check_code_signingCredential.expired'] = 'The signer certificate is not valid at the time it was '
    . "checked: today's date, unless a trusted time-stamp shows when the file was signed.";
$lang['c2pa_check_code_general.error'] = 'The verifier could not read the file.';

// SPEC-003: personal data, in the panel for administrators.
$lang['c2pa_check_privacy_title'] = 'Personal data';
$lang['c2pa_check_privacy_reader_note'] = 'Shown only to those with permission for it. Kinds of data and where '
    . 'they are; no values.';
$lang['c2pa_check_privacy_none'] = 'No personal data found in the places checked.';
$lang['c2pa_check_privacy_error'] = 'The file could not be checked for personal data.';
$lang['c2pa_check_category_location'] = 'GPS location';
$lang['c2pa_check_category_place'] = 'Place name, address or coordinates'; // SPEC-017
$lang['c2pa_check_category_device_serial'] = 'Camera or lens serial number';
$lang['c2pa_check_category_person_name'] = 'Name of a person';
$lang['c2pa_check_category_depicted_person'] = 'Name of a person in the picture'; // SPEC-017
$lang['c2pa_check_category_contact'] = 'Contact details';
$lang['c2pa_check_category_rights'] = "Rights or credit holder (often a person's name)";
$lang['c2pa_check_category_maker_note'] = "Camera maker's data (may hold serial numbers or names)";
$lang['c2pa_check_category_embedded_image'] = 'Embedded image (may show the picture before it was cropped or edited)';
$lang['c2pa_check_category_file_name'] = "Name of an earlier file (may contain a person's name)";
$lang['c2pa_check_category_identity'] = 'Identity assertion';
$lang['c2pa_check_where_file'] = 'in the file metadata';
$lang['c2pa_check_where_manifest'] = 'in the Content Credentials';
$lang['c2pa_check_where_ingredient_manifest'] = 'in the Content Credentials of an ingredient';
$lang['c2pa_check_privacy_warning'] = 'Removing metadata on download does not remove this: '
    . 'it is part of the Content Credentials, and removing it there breaks them.';

// SPEC-005: downloads, on the setup page.
$lang['c2pa_check_downloads_title'] = 'Downloads and Content Credentials';
$lang['c2pa_check_downloads_unchanged'] = 'With these settings, downloads of originals leave the files unchanged, '
    . 'so their Content Credentials stay intact.';
$lang['c2pa_check_downloads_can_break'] = 'With these settings, downloads of originals can break Content Credentials:';
$lang['c2pa_check_downloads_unknown'] = 'The download settings could not be checked.';
$lang['c2pa_check_downloads_cause_strip'] = 'Downloads remove existing metadata. That breaks the Content Credentials '
    . 'and leaves personal data in the manifest. Turn off $exiftool_remove_existing to keep the credentials intact.';
$lang['c2pa_check_downloads_cause_write_optional'] = 'Users can choose to write metadata on download, and some mapped '
    . 'fields are writable. Set those fields to read-only, or set $force_exiftool_write_metadata = true with '
    . '$exiftool_write_option = false.';
$lang['c2pa_check_downloads_cause_write_forced'] = 'Every download writes metadata, and some mapped fields are '
    . 'writable. Set those fields to read-only, or set $exiftool_write_option = false.';
$lang['c2pa_check_downloads_no_process'] = 'Metadata is not written to files whose extension is listed in '
    . '$exiftool_no_process. Previews never carry Content Credentials.';

// SPEC-005: map position, in the panel for administrators.
$lang['c2pa_check_map_warning'] = 'The GPS location in this file has been copied to the resource\'s map position, '
    . 'which everyone who can see this resource can see. Removing metadata on download does not remove it. '
    . 'Clear the map position of this resource, or set $disable_geocoding for the whole installation.';

// SPEC-006: scan of the existing library and the report
$lang['c2pa_check_scan_title'] = 'Existing resources';
$lang['c2pa_check_scan_not_checked'] = '%n resources are not yet checked.';
$lang['c2pa_check_scan_not_checked_one'] = '1 resource is not yet checked.';
$lang['c2pa_check_scan_all_checked'] = 'All resources are checked.';
$lang['c2pa_check_scan_unknown'] = 'The number of resources not yet checked could not be read.';
$lang['c2pa_check_scan_cron'] = 'Resources that were there before the plugin are checked when ResourceSpace\'s '
    . 'cron job runs; if this number does not go down, the cron job is not running:';
$lang['c2pa_check_scan_report_link'] = 'Open the report';
$lang['c2pa_check_report_title'] = 'Content Credentials report';
$lang['c2pa_check_report_scope_unreadable'] = 'The number of resources could not be read.';
$lang['c2pa_check_report_rows_unreadable'] = 'The stored results could not be read; the report below is empty.';
$lang['c2pa_check_report_in_scope'] = 'Resources';
$lang['c2pa_check_report_checked'] = 'Checked';
$lang['c2pa_check_report_not_checked'] = 'Not yet checked';
$lang['c2pa_check_report_without_file'] = 'Without a file';
$lang['c2pa_check_report_verdicts'] = 'Content Credentials';
$lang['c2pa_check_report_verdict_trusted'] = 'Verified, signer on a trust list';
$lang['c2pa_check_report_verdict_valid'] = 'Intact';
$lang['c2pa_check_report_verdict_invalid'] = 'Do not verify';
$lang['c2pa_check_report_verdict_expired'] = 'Certificate expired';
$lang['c2pa_check_report_verdict_none'] = 'None';
$lang['c2pa_check_report_verdict_unsupported'] = 'Format not checked';
$lang['c2pa_check_report_verdict_error'] = 'Could not be checked';
$lang['c2pa_check_report_personal_data'] = 'Personal data (resources)';
$lang['c2pa_check_report_in_file'] = 'In the file metadata';
$lang['c2pa_check_report_in_credentials'] = 'In the Content Credentials';
$lang['c2pa_check_report_map'] = 'GPS location copied to the map position';
$lang['c2pa_check_report_list_title'] = 'Resources that need attention';
$lang['c2pa_check_report_shown'] = 'Showing %shown of %total.';
$lang['c2pa_check_report_csv'] = 'Download the full list as CSV';
$lang['c2pa_check_report_nothing'] = 'No resource needs attention.';
$lang['c2pa_check_report_col_resource'] = 'Resource';
$lang['c2pa_check_report_col_verdict'] = 'Content Credentials';
$lang['c2pa_check_report_col_map'] = 'Map position copied';
$lang['c2pa_check_report_col_checked_at'] = 'Checked at';
$lang['c2pa_check_report_yes'] = 'yes';
$lang['c2pa_check_report_no'] = 'no';

// SPEC-005 AC9: the short line on the resource page
$lang['c2pa_check_download_line'] = 'Downloads of the original can break these Content Credentials; '
    . 'see the plugin\'s setup page.';
$lang['c2pa_check_download_line_unknown'] = 'Whether downloads of the original can break these Content '
    . 'Credentials could not be worked out; see the plugin\'s setup page.';
$lang['c2pa_check_download_line_link'] = 'Open the setup page';

// SPEC-007: ExifTool did not answer within the time limit
$lang['c2pa_check_reason_timed_out'] = 'Did not answer in time';

// SPEC-009: resources checked with another verifier version.
$lang['c2pa_check_scan_outdated'] = '%n resources were checked with another verifier version; '
    . 'the cron job checks them again.';
$lang['c2pa_check_scan_outdated_unknown'] = 'The number of resources checked with another verifier version '
    . 'could not be read.';

// SPEC-011: resources read with another ExifTool version.
$lang['c2pa_check_scan_exiftool_outdated'] = 'The metadata of %n resources was read with another ExifTool version; '
    . 'the cron job reads it again.';
$lang['c2pa_check_scan_exiftool_outdated_unknown'] = 'The number of resources read with another ExifTool version '
    . 'could not be read.';

// SPEC-016: the signer, for administrators.
$lang['c2pa_check_panel_signer'] = 'Signed by (according to the certificate)';
$lang['c2pa_check_panel_signer_note'] = "This name has not been confirmed. It may be a person's name.";
$lang['c2pa_check_panel_signer_trusted'] = 'A certificate authority on your trust list vouches for this name. '
    . "It may be a person's name.";

// SPEC-019: levels and advice, for administrators. Wording as approved.
$lang['c2pa_check_level_high'] = 'High';
$lang['c2pa_check_level_medium'] = 'Medium';
$lang['c2pa_check_level_low'] = 'Low';
$lang['c2pa_check_level_note'] = 'The level says what to look at first. It is not a legal assessment.';
$lang['c2pa_check_removing_breaks'] = 'This file has Content Credentials. Removing personal data '
    . 'from it makes them invalid.';
$lang['c2pa_check_advice_location'] = 'Check whether this position may be public, for instance '
    . 'whether it is somebody\'s home.';
$lang['c2pa_check_advice_place'] = 'Check whether this place or address may be public.';
$lang['c2pa_check_advice_device_serial'] = 'This can link photos to one camera, and so to the maker.';
$lang['c2pa_check_advice_person_name'] = 'Check whether this person may be named.';
$lang['c2pa_check_advice_depicted_person'] = 'Check whether the person in the picture may be named.';
$lang['c2pa_check_advice_contact'] = 'Check whether these contact details are meant for the public.';
$lang['c2pa_check_advice_rights'] = 'Usually meant to be shown. Check whether it names a private person.';
$lang['c2pa_check_advice_maker_note'] = 'The plugin cannot read all of this. Look at the file with a '
    . 'metadata program.';
$lang['c2pa_check_advice_embedded_image'] = 'Compare it with the photo: it can show what was cropped away.';
$lang['c2pa_check_advice_file_name'] = 'Check whether the name gives away a person or a subject.';
$lang['c2pa_check_advice_identity'] = 'Check whether the signer may be known by name.';
$lang['c2pa_check_report_col_level'] = 'Level';
$lang['c2pa_check_report_levels'] = 'Levels (resources)';
$lang['c2pa_check_report_all'] = 'All';
$lang['c2pa_check_report_nothing_level'] = 'No resource has this level.';

// SPEC-019: the choice of the profile, on the setup page. Wording as approved.
$lang['c2pa_check_profile'] = 'Profile';
$lang['c2pa_check_profile_general'] = 'General';
$lang['c2pa_check_profile_source'] = 'Source protection';

// SPEC-020: the report of one collection. Wording as approved.
$lang['c2pa_check_collection'] = 'Collection';
$lang['c2pa_check_collection_library'] = 'Report of the whole library';
$lang['c2pa_check_collection_unavailable'] = 'This collection does not exist, or you may not open it.';
$lang['c2pa_check_collection_not_checked_one'] = '1 resource in this collection has not been checked yet. '
    . 'This report says nothing about it.';
$lang['c2pa_check_collection_not_checked'] = '%n resources in this collection have not been checked yet. '
    . 'This report says nothing about them.';
$lang['c2pa_check_collection_empty'] = 'This collection holds no resources itself.';

// SPEC-021: data after the end of the image. Wording as approved.
$lang['c2pa_check_category_after_image'] = 'Data after the image (may be a video or another file)';
$lang['c2pa_check_advice_after_image'] = 'Check what this is; the picture does not show it.';
$lang['c2pa_check_where_in_file'] = 'in the file'; // amendment 1

// SPEC-022: a resource marked as reviewed. Wording as approved.
$lang['c2pa_check_review_mark'] = 'Mark as reviewed';
$lang['c2pa_check_review_done'] = 'Reviewed by %u on %d.';
$lang['c2pa_check_review_done_many'] = 'Reviewed by %u on %d, together with %n others.';
$lang['c2pa_check_review_done_one'] = 'Reviewed by %u on %d, together with 1 other.';
$lang['c2pa_check_review_remove'] = 'Take the mark away';
$lang['c2pa_check_review_again'] = 'Reviewed before, but something new has been found since. Needs review again.';
$lang['c2pa_check_review_changed'] = 'This resource has changed since the page was shown. Look at it again.';
$lang['c2pa_check_review_former_user'] = 'a former user';
$lang['c2pa_check_review_open'] = 'To review';
$lang['c2pa_check_review_reviewed'] = 'Reviewed';
$lang['c2pa_check_review_all'] = 'All';
$lang['c2pa_check_review_unknown'] = 'It cannot be read which resources have been reviewed. All are shown.';

// SPEC-023: the values of one resource. Wording as approved.
$lang['c2pa_check_values_present'] = 'Present; not shown here.';
$lang['c2pa_check_values_more'] = 'There are more; the first 100 are shown.';
$lang['c2pa_check_values_button'] = 'Show the values';
$lang['c2pa_check_values_title'] = 'Personal data in this file';
$lang['c2pa_check_values_note'] = 'Read from the file just now. Nothing on this page is kept.';
$lang['c2pa_check_values_changed'] = 'The file has changed since the last check.';
$lang['c2pa_check_values_incomplete'] = 'The values could not all be read.';
$lang['c2pa_check_values_none'] = 'No personal data was found in this file.';
$lang['c2pa_check_values_back'] = 'Back to the resource';

// SPEC-024: searches in ResourceSpace. Wording as approved.
$lang['c2pa_check_search_link'] = 'Show in ResourceSpace';
$lang['c2pa_check_search_note'] = 'Archived resources, and others that a normal search leaves out, are not shown.';
$lang['c2pa_check_search_personal'] = 'Personal data: %s';
$lang['c2pa_check_search_credentials'] = 'Content Credentials: %s';

// SPEC-025: unchanged downloads, on the setup page. Wording as approved.
$lang['c2pa_check_unchanged'] = 'Download files with Content Credentials unchanged';
$lang['c2pa_check_unchanged_on'] = 'Files with intact Content Credentials are downloaded unchanged. '
    . 'ResourceSpace writes or removes no metadata in them.';
$lang['c2pa_check_unchanged_note'] = 'Note: ResourceSpace is set to remove metadata on download. With this option '
    . 'on, it does not do so for these files, so their personal data, such as a GPS location, stays in.';

// SPEC-026: warning about or blocking downloads. Wording as approved.
$lang['c2pa_check_guard'] = 'Downloads of files with personal data of level High that have not been reviewed';
$lang['c2pa_check_guard_off'] = 'Off';
$lang['c2pa_check_guard_warn'] = 'Warn';
$lang['c2pa_check_guard_block'] = 'Block';
$lang['c2pa_check_guard_clean'] = 'Clean'; // SPEC-027 AC1
$lang['c2pa_check_guard_user'] = 'This file may contain personal data. Check what is in it before you share it.';
$lang['c2pa_check_guard_admin'] = 'This file contains personal data of level High and has not been reviewed.';
$lang['c2pa_check_guard_not_checked'] = 'This file has not been checked for personal data yet.';
$lang['c2pa_check_guard_blocked'] = 'This file cannot be downloaded until it has been reviewed.';
// SPEC-027 AC7: the resource page and the setup page.
$lang['c2pa_check_guard_copy'] = 'This file is downloaded as a copy without personal data in its metadata and '
    . 'without Content Credentials.';
$lang['c2pa_check_guard_clean_does'] = 'With Clean, JPEG, PNG, WebP and TIFF files of one page are downloaded as '
    . 'a copy without metadata and without Content Credentials; other files are blocked, and so is a file whose '
    . 'copy does not pass the plugin\'s check. Personal data in the image itself stays.';
// SPEC-026 amendment 1: the page of a collection's download.
$lang['c2pa_check_guard_left_out'] = 'Files left out until they have been reviewed: %n.';
// SPEC-027 AC5: the page of a collection's download.
$lang['c2pa_check_guard_cleaned'] = 'Files downloaded as a copy without personal data in their metadata: %n.';
// SPEC-026 AC9: the setup page.
$lang['c2pa_check_guard_gaps'] = 'These ways to a file are not stopped: the file\'s address in the filestore, the API '
    . 'when $hide_real_filepath is off, alternative files in a collection, IIIF, and other plugins. Only the web '
    . 'server can close the first.';
$lang['c2pa_check_downloads_unchanged_first'] = 'Files with intact Content Credentials are downloaded unchanged '
    . '(see below). What follows applies to the other files.';

// SPEC-028: earlier signers and action texts. Wording as approved.
$lang['c2pa_check_category_earlier_signer'] = 'Name of an earlier signer (can be a person)';
$lang['c2pa_check_advice_earlier_signer'] = 'Check whether this name may be passed on.';
$lang['c2pa_check_category_action_text'] = 'Text in a recorded action (may contain a name)';
$lang['c2pa_check_advice_action_text'] = 'Check the text on the values page.';

// SPEC-029: the setup page's section on signing (AC2).
$lang['c2pa_check_signing_title'] = 'Signing cleaned copies';
$lang['c2pa_check_signing_ok'] = 'Signing works.';
$lang['c2pa_check_signing_not_working'] = 'Signing does not work:';
$lang['c2pa_check_signing_version'] = 'c2patool';
$lang['c2pa_check_signing_organization'] = 'Organisation in the certificate';
$lang['c2pa_check_signing_name'] = 'Name in the certificate';
$lang['c2pa_check_signing_until'] = 'Certificate valid until';
$lang['c2pa_check_signing_note'] = 'Everyone who receives a signed copy sees this organisation and name.';
$lang['c2pa_check_signing_reason_not_configured'] = 'Signing is not set up. The server administrator can set it up in '
    . 'ResourceSpace\'s configuration file.';
$lang['c2pa_check_signing_reason_incomplete'] = 'not all three paths are set in the configuration file (c2patool, '
    . 'certificate chain, key).';
$lang['c2pa_check_signing_reason_tool_not_working'] = 'c2patool was not found or does not work.';
$lang['c2pa_check_signing_reason_tool_timed_out'] = 'c2patool did not answer in time.';
$lang['c2pa_check_signing_reason_tool_too_old'] = 'c2patool is older than version 0.29.0.';
$lang['c2pa_check_signing_reason_chain_unreadable'] = 'the certificate chain cannot be read.';
$lang['c2pa_check_signing_reason_certificate_expired'] = 'the certificate has expired.';
$lang['c2pa_check_signing_reason_certificate_not_yet_valid'] = 'the certificate is not valid yet.';
$lang['c2pa_check_signing_reason_certificate_purpose'] = 'the certificate is not meant for signing Content '
    . 'Credentials.';
$lang['c2pa_check_signing_reason_key_in_web_folder'] = 'the key is inside ResourceSpace\'s web folder.';
$lang['c2pa_check_signing_reason_key_unreadable'] = 'the key cannot be read by ResourceSpace.';
$lang['c2pa_check_signing_reason_key_readable_by_all'] = 'every user of the server can read the key.';
$lang['c2pa_check_signing_reason_key_type'] = 'the certificate\'s key type cannot be used for Content Credentials.';
$lang['c2pa_check_signing_reason_test_signature'] = 'a test signature failed; check that the key belongs to the '
    . 'certificate.';

// SPEC-029 AC1: the choice clean and sign.
$lang['c2pa_check_guard_clean_sign'] = 'Clean and sign';
$lang['c2pa_check_guard_clean_sign_unavailable'] = 'Clean and sign can be chosen only while signing works:';
$lang['c2pa_check_guard_clean_sign_broken'] = 'Signing no longer works, so files to review are blocked:';

// SPEC-029 AC8: the resource page and the setup page with clean and sign.
$lang['c2pa_check_guard_signed'] = 'This file is downloaded as a copy without personal data in its metadata, with '
    . 'Content Credentials of %s.';
$lang['c2pa_check_guard_clean_sign_does'] = 'With Clean and sign, files are cleaned as with Clean and then signed '
    . 'with the certificate below. The copy does not refer to the original. With a test or self-made certificate, '
    . 'everyone who checks the file sees an unknown signer.';

// SPEC-030 AC8: the resource page, the panel and the setup page with the link to the original.
$lang['c2pa_check_guard_linked'] = 'This file is downloaded as a copy without personal data in its metadata, with '
    . 'Content Credentials of %s, linked to the original. The names of earlier signers and earlier titles stay '
    . 'visible.';
$lang['c2pa_check_link_panel_linked'] = 'Downloads by users get a copy linked to the original.';
$lang['c2pa_check_link_panel_unlinked'] = 'Downloads by users get a copy without the link:';
$lang['c2pa_check_link_reason_no_credentials'] = 'the original has no Content Credentials.';
$lang['c2pa_check_link_reason_not_valid'] = 'the original\'s Content Credentials are not valid.';
$lang['c2pa_check_link_reason_action_text'] = 'the text of an earlier action cannot be removed.';

// SPEC-031: resources that share a serial number or a signer certificate
$lang['c2pa_check_same_serial'] = 'Shares a serial number of camera or lens with %d other resources.';
$lang['c2pa_check_same_serial_one'] = 'Shares a serial number of camera or lens with 1 other resource.';
$lang['c2pa_check_same_certificate'] = 'Shares a signer\'s certificate with %d other resources.';
$lang['c2pa_check_same_certificate_one'] = 'Shares a signer\'s certificate with 1 other resource.';
$lang['c2pa_check_same_organization'] = 'Organisation in the certificate: %s.';
$lang['c2pa_check_same_organizations'] = 'Organisations in the certificates: %s.';
$lang['c2pa_check_same_show'] = 'Show these resources';
$lang['c2pa_check_search_same'] = 'Resources that share a serial number or certificate with resource %s';
$lang['c2pa_check_report_same'] = 'Shared serial numbers and certificates';
$lang['c2pa_check_report_same_collection'] = 'Resources that share a serial number or a signer certificate with '
    . 'another resource in this collection.';
$lang['c2pa_check_report_same_library'] = 'Resources that share a serial number or a signer certificate with '
    . 'another resource in the library.';
$lang['c2pa_check_report_same_resources'] = 'Resources';
$lang['c2pa_check_report_same_largest'] = 'Largest group';
$lang['c2pa_check_report_same_serial'] = 'Serial number of camera or lens';
$lang['c2pa_check_report_same_certificate'] = 'Signer certificate';
$lang['c2pa_check_report_same_unreadable'] = 'Which resources share a serial number or certificate could not be read.';
// SPEC-032: the report for the privacy officer
$lang['c2pa_check_officer_title'] = 'Report for the privacy officer';
$lang['c2pa_check_officer_intro'] = 'This page brings together what the plugin knows about personal data in the '
    . 'files, on the date below. It shows numbers and kinds, never a value.';
$lang['c2pa_check_officer_made_at'] = 'Made on';
$lang['c2pa_check_officer_scope'] = 'Scope';
$lang['c2pa_check_officer_library'] = 'The library';
$lang['c2pa_check_officer_collection'] = 'Collection: %s';
$lang['c2pa_check_officer_plugin'] = 'Version of the plugin';
$lang['c2pa_check_officer_verifier'] = 'Version of the verifier';
$lang['c2pa_check_officer_profile'] = 'Profile';
$lang['c2pa_check_officer_unknown'] = 'unknown';
$lang['c2pa_check_officer_checked'] = 'Checked';
$lang['c2pa_check_officer_checked_note'] = 'Every file is checked when it is uploaded. Files that were there before '
    . 'the plugin are checked by ResourceSpace\'s cron job; until then, nothing is known about them.';
$lang['c2pa_check_officer_personal'] = 'Personal data';
$lang['c2pa_check_officer_personal_note'] = 'How many resources hold each kind of personal data, in the file or in '
    . 'its Content Credentials, with the level that the chosen profile gives it. The level says what to look at '
    . 'first; it is the plugin\'s own choice, not a legal assessment.';
$lang['c2pa_check_officer_level'] = 'Level';
$lang['c2pa_check_officer_levels'] = 'Resources by their highest level';
$lang['c2pa_check_officer_map'] = 'GPS location copied to the map position, which every viewer of the resource can '
    . 'see:';
$lang['c2pa_check_officer_unreadable'] = 'The stored results could not be read.';
$lang['c2pa_check_officer_reviewed_note'] = 'Resources with personal data, or whose Content Credentials do '
    . 'not verify, are reviewed when someone with permission to '
    . 'do so has marked them so. A mark no longer counts when the file, '
    . 'or what was found in it, has changed since.';
$lang['c2pa_check_officer_who'] = 'Who reviewed';
$lang['c2pa_check_officer_reviewer'] = 'Reviewer';
$lang['c2pa_check_officer_together'] = 'Together with others';
$lang['c2pa_check_officer_first'] = 'First';
$lang['c2pa_check_officer_last'] = 'Last';
$lang['c2pa_check_officer_removed_user'] = 'a removed user';
$lang['c2pa_check_officer_nameless_user'] = 'a user without a name';
$lang['c2pa_check_officer_nobody'] = 'Nobody has reviewed a resource here yet.';
$lang['c2pa_check_officer_marks_unreadable'] = 'The marks could not be read.';
$lang['c2pa_check_officer_who_unreadable'] = 'Who reviewed could not be read.';
$lang['c2pa_check_officer_downloads'] = 'Downloads';
$lang['c2pa_check_officer_downloads_note'] = 'What a user\'s download of the original would give today, for the '
    . 'resources that the download setting acts on. Administrators always get the original. This is not a record '
    . 'of what was downloaded: the plugin keeps none.';
$lang['c2pa_check_officer_on'] = 'On';
$lang['c2pa_check_officer_off'] = 'Off';
$lang['c2pa_check_officer_signing_broken'] = 'Signing does not work now, so every one of these downloads is '
    . 'blocked.';
$lang['c2pa_check_officer_guard_to_review'] = 'Level High, not reviewed';
$lang['c2pa_check_officer_guard_not_checked'] = 'Not checked, or the check failed';
$lang['c2pa_check_officer_forms'] = 'What a user\'s download gives';
$lang['c2pa_check_officer_form_original'] = 'The original, as it is';
$lang['c2pa_check_officer_form_warned'] = 'The original, after a warning';
$lang['c2pa_check_officer_form_blocked'] = 'Nothing: blocked';
$lang['c2pa_check_officer_form_cleaned'] = 'A copy without personal data in its metadata';
$lang['c2pa_check_officer_form_signed'] = 'A copy without personal data, signed by the organisation';
$lang['c2pa_check_officer_form_linked'] = 'A copy without personal data, signed and linked to the original';
$lang['c2pa_check_officer_form_blocked_format'] = 'Nothing: the format cannot be cleaned';
$lang['c2pa_check_officer_copy_note'] = 'A copy is made and checked at the download itself; when that fails, '
    . 'nothing is sent.';
$lang['c2pa_check_officer_limits'] = 'What this report does not say';
$lang['c2pa_check_officer_limit_date'] = 'It shows the state on the date above, not what was downloaded before.';
$lang['c2pa_check_officer_limit_values'] = 'It shows which kinds of personal data were found, never the values '
    . 'themselves.';
$lang['c2pa_check_officer_limit_levels'] = 'The levels are the plugin\'s own choice, not a legal assessment.';
$lang['c2pa_check_setup_same_off'] = 'Comparing serial numbers and certificates across files is off: ResourceSpace '
    . 'has no secret key of its own ($scramble_key is empty or still the default). Set one in ResourceSpace\'s '
    . 'configuration file to turn it on.';
$lang['c2pa_check_guard_clean_sign_linked_does'] = 'With Clean and sign, files are cleaned as with Clean and then '
    . 'signed with the certificate below. With a test or self-made certificate, everyone who checks the file sees '
    . 'an unknown signer.';

// SPEC-030 AC1: the link to the original.
$lang['c2pa_check_link'] = 'Link to the original';
$lang['c2pa_check_link_does'] = 'With Link to the original, a signed copy refers to the original\'s Content '
    . 'Credentials, with everything removed that can be removed. Everyone who receives it can still read the '
    . 'organisation and name of each earlier signer and each earlier title. Files in which the plugin finds '
    . 'anything else get a copy without the link.';

// SPEC-033: reviewing several resources together.
$lang['c2pa_check_many_title'] = 'Review together';
$lang['c2pa_check_many_note'] = 'Resources with the same kinds of data, at most 100 at a time. '
    . 'Look at each before you tick it.';
$lang['c2pa_check_many_tick_all'] = 'Tick all on this page';
$lang['c2pa_check_many_mark'] = 'Mark the ticked resources as reviewed';
$lang['c2pa_check_many_download'] = 'After this, users can download these originals as they are, '
    . 'with the data in them.';
$lang['c2pa_check_many_marked'] = '%n marked as reviewed.';
$lang['c2pa_check_many_refused'] = '%n not marked, because they have changed since the page was shown:';
$lang['c2pa_check_many_nothing'] = 'Nothing was ticked.';
$lang['c2pa_check_many_undo'] = 'Take these marks away';
$lang['c2pa_check_many_undone'] = '%n marks taken away.';
$lang['c2pa_check_many_next'] = 'Next 100';
$lang['c2pa_check_many_groups'] = 'All groups';
$lang['c2pa_check_many_left_out'] = '%n not shown, because you may not open them.';
$lang['c2pa_check_many_no_preview'] = 'No preview';
$lang['c2pa_check_many_empty'] = 'There is nothing to review in this group any more.';

// SPEC-034: the permissions of a user group.
$lang['c2pa_check_permissions_title'] = 'Content Credentials and personal data';
$lang['c2pa_check_permission_report'] = 'Can read the reports on personal data, also about resources that they may '
    . 'not open (numbers and kinds, never values)';
$lang['c2pa_check_permission_review'] = 'Can also review resources and see the values in the files they have full '
    . 'access to';

// SPEC-035: the setup page's section on trust lists (AC1, AC2, AC12).
$lang['c2pa_check_trust_title'] = 'Trust lists';
$lang['c2pa_check_trust_does'] = 'A trust list says which certificate authorities you accept. "Trusted" means that '
    . 'one of them vouches for the signer, not that the picture is true.';
$lang['c2pa_check_trust_none'] = 'There is no trust list. Signers are not checked.';
$lang['c2pa_check_trust_unreadable'] = 'The trust lists cannot be read.';
$lang['c2pa_check_trust_signers'] = 'For signers';
$lang['c2pa_check_trust_timestamps'] = 'For time-stamps';
$lang['c2pa_check_trust_kind'] = 'Use';
$lang['c2pa_check_trust_form'] = 'Form';
$lang['c2pa_check_trust_certificates'] = 'Authorities';
$lang['c2pa_check_trust_issued'] = 'Date of the list';
$lang['c2pa_check_trust_added'] = 'Added';
$lang['c2pa_check_trust_sha256'] = 'SHA-256';
$lang['c2pa_check_trust_file'] = 'Trust list (JSON or PEM)';
$lang['c2pa_check_trust_add'] = 'Add list';
$lang['c2pa_check_trust_remove'] = 'Remove';
$lang['c2pa_check_trust_old'] = 'This list was added more than 90 days ago and may be out of date. Add the new '
    . 'version, then remove this one.';
$lang['c2pa_check_trust_outcome_added'] = 'The list has been added.';
$lang['c2pa_check_trust_outcome_removed'] = 'The list has been removed.';
$lang['c2pa_check_trust_outcome_size'] = 'The file is empty or larger than 1 MB.';
$lang['c2pa_check_trust_outcome_list'] = 'This is not a trust list that the plugin can read (JSON or PEM).';
$lang['c2pa_check_trust_outcome_certificate'] = 'There is no usable certificate in this list.';
$lang['c2pa_check_trust_outcome_many'] = 'There are more than 256 certificates in this list.';
$lang['c2pa_check_trust_outcome_key'] = 'This file holds a private key. It has not been kept. Use certificates only.';
$lang['c2pa_check_trust_outcome_there'] = 'This list is already there for this use.';
$lang['c2pa_check_trust_outcome_failed'] = 'That did not work. Nothing has changed.';
// AC7, AC11
$lang['c2pa_check_scan_trust_outdated'] = 'Still to be checked again with the '
    . 'current trust lists: %n.';
$lang['c2pa_check_scan_trust_outdated_unknown'] = 'The number of resources still to be checked again '
    . 'with the current trust lists could not be read.';
$lang['c2pa_check_trust_unusable'] = 'The trust lists cannot be used. Files are checked without a list. '
    . 'Remove the lists and add them again.';
// AC8, AC10
$lang['c2pa_check_status_valid_unlisted'] = 'Content Credentials intact: the file has not changed since it was signed. '
    . 'The signer is not on a trust list of this organisation; that does not mean that something is wrong.';
$lang['c2pa_check_link_reason_expired'] = 'the certificate of the original has expired. Recipients without your '
    . 'trust list would see the original as expired.';

// SPEC-001 amendment 6: the file as a whole is not as signed, its parts are
$lang['c2pa_check_status_trusted_parts'] =
    'Content Credentials verified for the parts in this file; the signer is on a trust list. The file as '
    . 'a whole is not as it was signed, but each part in it is. Usually this means that an optional part, '
    . 'such as extra image data, was removed.';
$lang['c2pa_check_status_valid_parts'] =
    'Content Credentials intact for the parts in this file. The file as a whole is not as it was signed, '
    . 'but each part in it is. Usually this means that an optional part, such as extra image data, was '
    . 'removed. The signer is not checked against a trust list.';
$lang['c2pa_check_status_valid_unlisted_parts'] =
    'Content Credentials intact for the parts in this file. The file as a whole is not as it was signed, '
    . 'but each part in it is. Usually this means that an optional part, such as extra image data, was '
    . 'removed. The signer is not on a trust list of this organisation; that does not mean that something '
    . 'is wrong.';
$lang['c2pa_check_status_expired_parts'] =
    'Content Credentials present for the parts in this file, but the signer certificate has expired. The '
    . 'file as a whole is not as it was signed, but each part in it is. Usually this means that an optional '
    . 'part, such as extra image data, was removed.';
