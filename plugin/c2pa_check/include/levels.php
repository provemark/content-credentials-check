<?php

declare(strict_types=1);

// SPEC-019: how soon a finding deserves attention. The levels are this
// plugin's own choice, not a legal assessment. They are worked out when a
// page is shown and never stored. Pure: no ResourceSpace function is called.

// From high to low.
const C2PA_CHECK_LEVELS = ['high', 'medium', 'low'];

// The level of each category (C2PA_CHECK_REPORT_CATEGORIES) per profile.
const C2PA_CHECK_PROFILES = [
    'general' => [
        'location' => 'high',
        'place' => 'medium',
        'device_serial' => 'medium',
        'person_name' => 'medium',
        'depicted_person' => 'high',
        'contact' => 'high',
        'rights' => 'low',
        'maker_note' => 'low',
        'embedded_image' => 'medium',
        'after_image' => 'medium', // SPEC-021
        'file_name' => 'low',
        'identity' => 'high',
        'earlier_signer' => 'medium', // SPEC-028
        'action_text' => 'low', // SPEC-028
    ],
    'source' => [
        'location' => 'high',
        'place' => 'high',
        'device_serial' => 'high',
        'person_name' => 'high',
        'depicted_person' => 'high',
        'contact' => 'high',
        'rights' => 'medium',
        'maker_note' => 'high',
        'embedded_image' => 'medium',
        'after_image' => 'high', // SPEC-021
        'file_name' => 'medium',
        'identity' => 'high',
        'earlier_signer' => 'high', // SPEC-028
        'action_text' => 'medium', // SPEC-028
    ],
];

/**
 * The level of one category; null for a category the plugin does not know.
 * An unknown profile is read as "general".
 */
function c2pa_check_category_level(string $profile, string $category): ?string
{
    $levels = C2PA_CHECK_PROFILES[$profile] ?? C2PA_CHECK_PROFILES['general'];
    return $levels[$category] ?? null;
}

/**
 * Every category, from high to low in $profile; within a level in the order above.
 *
 * @return list<string>
 */
function c2pa_check_categories_by_level(string $profile): array
{
    $categories = array_keys(C2PA_CHECK_PROFILES['general']);
    $rank = static fn (string $category): int =>
        (int) array_search(c2pa_check_category_level($profile, $category), C2PA_CHECK_LEVELS, true);
    usort($categories, static fn (string $a, string $b): int => $rank($a) <=> $rank($b)); // usort() is stable
    return $categories;
}

/**
 * The highest level of the categories; null when there is none.
 *
 * @param array<string> $categories
 */
function c2pa_check_level(string $profile, array $categories): ?string
{
    $found = array_map(
        static fn (string $category): ?string => c2pa_check_category_level($profile, $category),
        $categories
    );
    foreach (C2PA_CHECK_LEVELS as $level) {
        if (in_array($level, $found, true)) {
            return $level;
        }
    }
    return null;
}

/**
 * The profile to use, from the plugin's setting; General when it is not one
 * of the profiles, for instance because it was never saved.
 */
function c2pa_check_profile(mixed $setting): string
{
    return is_string($setting) && isset(C2PA_CHECK_PROFILES[$setting]) ? $setting : 'general';
}

/**
 * AC10: the profile that a request to the setup page asks to save; null when
 * there is nothing to save. The caller has made sure that the user is an
 * administrator, and ResourceSpace that a POST holds its CSRF token.
 */
function c2pa_check_profile_to_save(bool $active, mixed $method, mixed $posted): ?string
{
    return $active && $method === 'POST' && is_string($posted) && isset(C2PA_CHECK_PROFILES[$posted])
        ? $posted : null;
}

/**
 * SPEC-025 AC1, SPEC-026 AC1: the plugin's settings after a request to the
 * setup page, all of them, because ResourceSpace saves them as one; null
 * when there is nothing to save. $profile, $unchanged, $guard and $link are
 * the settings now. SPEC-030 AC1: the link to the original is saved only
 * with clean and sign while signing works; otherwise it is kept.
 *
 * @param array<mixed> $posted
 * @return array{c2pa_check_profile: string, c2pa_check_unchanged: string, c2pa_check_guard: string,
 *     c2pa_check_link: string}|null
 */
function c2pa_check_settings_to_save(
    bool $active,
    mixed $method,
    array $posted,
    mixed $profile,
    mixed $unchanged,
    mixed $guard = null,
    bool $canSign = false,
    mixed $link = null,
): ?array {
    require_once __DIR__ . '/guard.php';

    $post = $active && $method === 'POST';
    $newProfile = c2pa_check_profile_to_save($active, $method, $posted['c2pa_check_profile'] ?? null);
    $asked = $posted['c2pa_check_unchanged'] ?? null;
    $newUnchanged = $post && in_array($asked, ['on', 'off'], true) ? $asked : null;
    $asked = $posted['c2pa_check_guard'] ?? null;
    // SPEC-029 AC1: clean and sign only while signing works
    $choices = $canSign ? ['off', 'warn', 'block', 'clean', 'clean_sign'] : ['off', 'warn', 'block', 'clean'];
    $newGuard = $post && in_array($asked, $choices, true) ? $asked : null;
    $asked = $posted['c2pa_check_link'] ?? null;
    $linkable = $canSign && ($newGuard ?? c2pa_check_guard_mode($guard)) === 'clean_sign';
    $newLink = $post && $linkable && in_array($asked, ['on', 'off'], true) ? $asked : null;
    if ($newProfile === null && $newUnchanged === null && $newGuard === null && $newLink === null) {
        return null;
    }
    return [
        'c2pa_check_profile' => $newProfile ?? c2pa_check_profile($profile),
        'c2pa_check_unchanged' => $newUnchanged ?? ($unchanged === 'on' ? 'on' : 'off'),
        'c2pa_check_guard' => $newGuard ?? c2pa_check_guard_mode($guard),
        'c2pa_check_link' => $newLink ?? ($link === 'on' ? 'on' : 'off'),
    ];
}

/**
 * SPEC-021 amendment 1: the language key of the place of a finding. Data
 * after the image are in the file, but not in its metadata.
 */
function c2pa_check_where_key(string $category, string $place): string
{
    return 'c2pa_check_where_' . ($category === 'after_image' ? 'in_file' : $place);
}
