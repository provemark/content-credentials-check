<?php

// Signatures of the ResourceSpace functions the plugin calls, for static
// analysis only. Never loaded at runtime. Taken from ResourceSpace release
// 11.0 r30336; keep in step with the source when a new call is added.

/**
 * include/general_functions.php line 2523.
 *
 * @param string|null $checked_path
 * @return string|false Shell-escaped command for the utility (escapeshellarg()
 *                      of its path, possibly followed by options), or false
 */
function get_utility_path(string $utilityname, &$checked_path = null): string|false
{
}

/**
 * include/user_functions.php line 2760.
 *
 * @param string $perm
 */
function checkperm($perm): bool
{
}

/**
 * include/render_functions.php line 6129.
 */
function escape(string $unsafe): string
{
}

/**
 * include/plugin_functions.php line 1452.
 *
 * @param string $plugin_name
 */
function plugin_activate_for_setup($plugin_name): void
{
}
