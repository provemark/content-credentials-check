<?php

declare(strict_types=1);

// SPEC-034: who may read what was found, and who may review. The one place
// where this is decided. Permission "a" itself is asked for only where
// nobody else may: the setup page, and the exception to the download setting.

/**
 * Whether this visitor may read what was found: the panel's part on personal
 * data, the reports, the searches. Never through a share link: that has the
 * permissions of whoever made it.
 */
function c2pa_check_may_read(): bool
{
    return c2pa_check_may_review() || (($GLOBALS['k'] ?? '') === '' && checkperm('c2pa_report'));
}

/**
 * Whether this visitor may mark resources as reviewed, take marks away and
 * see the values.
 */
function c2pa_check_may_review(): bool
{
    return ($GLOBALS['k'] ?? '') === '' && (checkperm('a') || checkperm('c2pa_review'));
}
