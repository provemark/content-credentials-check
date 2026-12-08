<?php

// Signatures of the ResourceSpace functions the plugin calls, for static
// analysis only. Never loaded at runtime. Taken from ResourceSpace release
// 11.0 r30336; keep in step with the source when a new call is added.

/**
 * include/general_functions.php line 2523.
 *
 * @param string|null $checked_path
 * @return string|false Full path to the utility, or false
 */
function get_utility_path(string $utilityname, &$checked_path = null): string|false
{
}
