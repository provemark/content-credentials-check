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
        'file_name' => 'low',
        'identity' => 'high',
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
        'file_name' => 'medium',
        'identity' => 'high',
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
