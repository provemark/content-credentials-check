<?php

// Signatures of the ResourceSpace functions the plugin calls, for static
// analysis only. Never loaded at runtime. Taken from ResourceSpace release
// 11.0 r30336; keep in step with the source when a new call is added.

/**
 * include/general_functions.php line 20: a user-submitted parameter from
 * POST, GET or a cookie, in that order; $default when absent or when it fails
 * $type_check (default: is_string).
 *
 * @param string $param
 * @param mixed  $default
 * @param bool   $force_numeric deprecated
 * @return mixed
 */
function getval($param, $default, $force_numeric = false, ?callable $type_check = null)
{
    return $default;
}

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
 * include/general_functions.php line 1991.
 *
 * @param bool   $asUrl
 * @param string $uniqid
 * @return string the temporary folder, without a slash at the end
 */
function get_temp_dir($asUrl = false, $uniqid = ''): string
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

/**
 * include/database_functions.php line 394.
 *
 * @param string            $sql
 * @param array<int, mixed> $parameters type, value, type, value, ... (i, d, s, b)
 * @param string            $cache
 * @param int               $fetchrows
 * @param bool              $dbstruct
 * @param int               $logthis
 * @param bool              $reconnect
 * @param mixed             $fetch_specific_columns
 * @return array<mixed>
 */
function ps_query(
    $sql,
    array $parameters = array(),
    $cache = "",
    $fetchrows = -1,
    $dbstruct = true,
    $logthis = 2,
    $reconnect = true,
    $fetch_specific_columns = false
): array {
}

/**
 * include/database_functions.php. Adds the tables and columns of the files
 * in $path that are missing; a failing query goes to errorhandler().
 *
 * @param string $path
 * @param bool   $verbose
 * @return false|void
 */
function CheckDBStruct($path, $verbose = false)
{
}

/**
 * include/database_functions.php line 358.
 *
 * @param string $name
 * @return bool
 */
function db_rollback_transaction($name)
{
}

/**
 * include/resource_functions.php line 35.
 */
function get_resource_path(
    int $ref,
    bool $getfilepath,
    ?string $size = '',
    bool $generate = true,
    ?string $extension = 'jpg',
    bool $scramble = true,
    int $page = 1,
    bool $watermarked = false,
    ?string $file_modified = '',
    int $alternative = -1,
    bool $includemodified = true
): string {
}

/**
 * include/resource_functions.php line 7729.
 *
 * @param int|string|null $resource
 * @param int|string      $field
 * @return string|array<mixed>
 */
function get_data_by_field($resource, $field, bool $flatten = true)
{
}

/**
 * include/plugin_functions.php line 320: saves the settings of a plugin.
 *
 * @param string               $plugin_name
 * @param array<string, mixed> $config
 * @return bool
 */
function set_plugin_config($plugin_name, $config)
{
}

/**
 * include/general_functions.php line 3267: prints the hidden field with the
 * CSRF token.
 *
 * @param string $form_id
 */
function generateFormToken($form_id): void
{
}

/**
 * include/collections_functions.php: whether this user may open a collection.
 *
 * @param int $collection
 * @return bool
 */
function collection_readable($collection)
{
}

/**
 * include/collections_functions.php.
 *
 * @param int  $ref
 * @param bool $usecache
 * @return array<string, mixed>|false
 */
function get_collection($ref, $usecache = false)
{
}

/**
 * include/language_functions.php: the text in the user's language, from
 * "~en:Text~nl:Tekst"; any other text as it is.
 *
 * @param string $text
 * @return string
 */
function i18n_get_translated($text)
{
}

/**
 * include/language_functions.php: the name of a collection as ResourceSpace
 * shows it, escaped for HTML.
 *
 * @param array<string, mixed>|string|null $mixedcollection
 * @param string $index
 * @return string
 */
function i18n_get_collection_name($mixedcollection, $index = "name")
{
}

/** include/render_functions.php: a row with a permission and its box, on the page of a user group. */
function DrawOption(
    string $permission,
    string $description,
    bool $reverse = false,
    bool $reload = false,
    bool $disabled = false
): void {
}

/** include/definitions.php: the group "Advanced" in a menu with actions. */
const ACTIONGROUP_ADVANCED = 6;

/**
 * include/resource_functions.php: 0 full, 1 restricted, 2 none, 99 no such resource.
 *
 * @param int|array<string, mixed> $resource
 * @return int|string|bool
 */
function get_resource_access($resource)
{
}

/** include/general_functions.php: sends the browser to a page of this ResourceSpace, and exits. */
function redirect(string $url): never
{
}

/** include/database_functions.php: a query with its parameters. */
final class PreparedStatementQuery // phpcs:ignore PSR1.Classes.ClassDeclaration.MissingNamespace
{
    /** @var string */
    public $sql;

    /** @var list<int|string|null> type, value, type, value, ... */
    public $parameters;

    /** @param list<int|string|null> $parameters */
    public function __construct(string $sql = '', array $parameters = [])
    {
    }
}
