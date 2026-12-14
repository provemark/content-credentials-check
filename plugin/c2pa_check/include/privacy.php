<?php

declare(strict_types=1);

/**
 * SPEC-003: which kinds of personal data a file carries, and where.
 *
 * A finding is {category, where, item}. All three come from the fixed lists
 * below, never from the file: no value, manifest label or name is ever kept,
 * so nothing from the file can reach the database or the panel. SPEC-023: the
 * functions named ..._found() also give the values, for the page that an
 * administrator asks for; c2pa_check_without_values() takes them off.
 *
 * @phpstan-type Finding array{category: string, where: string, item: string}
 */

/**
 * File metadata, by ExifTool family-1 group and tag name (`group:Name`).
 * Order is the order of the findings. The groups in which ExifTool decodes
 * the manifest itself (JUMBF, JSON, CBOR, Jpeg2000) have no entry: the
 * manifest is read from the verifier's report instead.
 *
 * SPEC-014 adds items that are not one tag (see c2pa_check_file_present()):
 * `MakerNotes` is any tag in family-0 group MakerNotes, `MakerNotes:<name>`
 * a tag of that name in it, whatever the maker, and `MPF:image` any image
 * after the first in the Multi-Picture Format groups.
 *
 * @return array<string, list<string>>
 */
function c2pa_check_file_rules(): array
{
    return [
        'location' => ['GPS:GPSLatitude', 'GPS:GPSLongitude', 'XMP-exif:GPSLatitude', 'XMP-exif:GPSLongitude'],
        // SPEC-017. The IPTC coordinates are not `location`: ResourceSpace does not make them the map position.
        'place' => [
            'IPTC:Sub-location', 'IPTC:City', 'XMP-iptcCore:Location', 'XMP-photoshop:City',
            'XMP-iptcExt:LocationCreatedLocationName', 'XMP-iptcExt:LocationCreatedSublocation',
            'XMP-iptcExt:LocationCreatedCity',
            'XMP-iptcExt:LocationCreatedGPSLatitude', 'XMP-iptcExt:LocationCreatedGPSLongitude',
            'XMP-iptcExt:LocationShownLocationName', 'XMP-iptcExt:LocationShownSublocation',
            'XMP-iptcExt:LocationShownCity',
            'XMP-iptcExt:LocationShownGPSLatitude', 'XMP-iptcExt:LocationShownGPSLongitude',
        ],
        'device_serial' => [
            'ExifIFD:SerialNumber', 'ExifIFD:LensSerialNumber',
            'XMP-exifEX:SerialNumber', 'XMP-exifEX:LensSerialNumber',
            'XMP-aux:SerialNumber', 'XMP-aux:LensSerialNumber',
            'MakerNotes:SerialNumber', 'MakerNotes:InternalSerialNumber', 'MakerNotes:LensSerialNumber', // SPEC-014
        ],
        'person_name' => [
            'IFD0:Artist', 'XMP-dc:Creator', 'IPTC:By-line',
            'ExifIFD:OwnerName', 'XMP-exifEX:OwnerName', 'XMP-aux:OwnerName',
            'MakerNotes:OwnerName', // SPEC-014
        ],
        'depicted_person' => [ // SPEC-017; the last two: a named area in the picture, often a face
            'XMP-iptcExt:PersonInImage', 'XMP-iptcExt:PersonInImageName',
            'XMP-mwg-rs:RegionName', 'XMP-MP:RegionPersonDisplayName',
        ],
        'contact' => [
            'XMP-iptcCore:CreatorWorkEmail', 'XMP-iptcCore:CreatorWorkTelephone', 'XMP-iptcCore:CreatorAddress',
            'XMP-iptcCore:CreatorWorkURL', // SPEC-003 amendment 1
        ],
        'rights' => [ // SPEC-003 amendment 1
            'IFD0:Copyright', 'IPTC:CopyrightNotice', 'IPTC:Credit', 'XMP-dc:Rights', 'XMP-photoshop:Credit',
            'XMP-xmpRights:Owner', // SPEC-017
        ],
        'maker_note' => ['MakerNotes', 'XMP-GCamera:HdrPlusMakernote'], // SPEC-014
        'embedded_image' => [ // SPEC-014
            'IFD1:ThumbnailImage', 'Photoshop:PhotoshopThumbnail',
            'MakerNotes:PreviewImage', 'MakerNotes:ThumbnailImage', 'MakerNotes:JpgFromRaw', 'MakerNotes:OtherImage',
            'MPF:image',
        ],
    ];
}

/**
 * SPEC-003 amendment 1: the version of the rules, stored with every privacy
 * row. 3: SPEC-014 (maker notes, embedded images). 4: SPEC-015 (earlier
 * versions in the credentials). 5: SPEC-017 (people in the picture, rights
 * owners, places by name). 6: SPEC-021 (data after the image). 7: SPEC-028
 * (earlier signers, action texts). 8: SPEC-031 (fingerprints of serial
 * numbers and signer certificates).
 */
const C2PA_CHECK_PRIVACY_RULES = 8;

/**
 * SPEC-003 amendment 1: the namespaces whose keys count in stds.exif and the
 * metadata assertions, by the plugin's own prefix. URIs are compared without
 * regard to ASCII case.
 *
 * @return array<string, list<string>>
 */
function c2pa_check_manifest_namespaces(): array
{
    return [
        'exif' => ['http://ns.adobe.com/exif/1.0/'],
        'exifEX' => ['http://cipa.jp/exif/1.0/', 'http://cipa.jp/exif/1.0/exifEX', 'http://cipa.jp/exif/2.32/'],
        'aux' => ['http://ns.adobe.com/exif/1.0/aux/'],
        'tiff' => ['http://ns.adobe.com/tiff/1.0/'],
        'dc' => ['http://purl.org/dc/elements/1.1/'],
        'photoshop' => ['http://ns.adobe.com/photoshop/1.0/'],
        'Iptc4xmpCore' => ['http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/'],
        'Iptc4xmpExt' => ['http://iptc.org/std/Iptc4xmpExt/2008-02-29/'], // SPEC-017
        'xmpRights' => ['http://ns.adobe.com/xap/1.0/rights/'], // SPEC-017
    ];
}

/**
 * Keys of stds.exif and the metadata assertions: [category, prefix, name],
 * in the order of the findings. A name is compared without regard to ASCII
 * case when its prefix is bound in @context, literally (prefix:name)
 * otherwise.
 *
 * @return list<array{string, string, string}>
 */
function c2pa_check_manifest_keys(): array
{
    return [
        ['location', 'exif', 'GPSLatitude'],
        ['location', 'exif', 'GPSLongitude'],
        ['place', 'Iptc4xmpCore', 'Location'], // SPEC-017, as the other places
        ['place', 'photoshop', 'City'],
        ['place', 'Iptc4xmpExt', 'LocationCreated'],
        ['place', 'Iptc4xmpExt', 'LocationShown'],
        ['device_serial', 'exifEX', 'BodySerialNumber'],
        ['device_serial', 'exifEX', 'LensSerialNumber'],
        ['device_serial', 'aux', 'SerialNumber'],
        ['device_serial', 'aux', 'LensSerialNumber'],
        ['person_name', 'tiff', 'Artist'],
        ['person_name', 'dc', 'creator'],
        ['person_name', 'exifEX', 'CameraOwnerName'],
        ['depicted_person', 'Iptc4xmpExt', 'PersonInImage'], // SPEC-017
        ['depicted_person', 'Iptc4xmpExt', 'PersonInImageWDetails'], // SPEC-017
        ['rights', 'dc', 'rights'],
        ['rights', 'photoshop', 'Credit'],
        ['rights', 'xmpRights', 'Owner'], // SPEC-017
        ['contact', 'Iptc4xmpCore', 'CreatorContactInfo'],
    ];
}

/**
 * Keys of stds.schema-org.CreativeWork: [category, key], compared without
 * regard to ASCII case.
 *
 * @return list<array{string, string}>
 */
function c2pa_check_creative_work_keys(): array
{
    return [
        ['person_name', 'author'],
        ['rights', 'copyrightHolder'],
        ['rights', 'copyrightNotice'],
    ];
}

/**
 * The plugin's name for an assertion it reads, from its label without the
 * instance suffix: stds.exif, stds.schema-org.CreativeWork, cawg.identity
 * (labels starting with it), c2pa.metadata, cawg.metadata, entity.metadata
 * (any other label ending in .metadata or .metadata.ingredient); null for
 * any other assertion. The label itself is never returned.
 */
function c2pa_check_assertion_group(string $base): ?string
{
    if (in_array($base, ['stds.exif', 'stds.schema-org.CreativeWork'], true)) {
        return $base;
    }
    if (str_starts_with($base, 'cawg.identity')) {
        return 'cawg.identity';
    }
    if (preg_match('/^[^.]+(?:\.[^.]+)*\.metadata(?:\.ingredient)?$/D', $base) !== 1) {
        return null;
    }
    $metadata = (string) preg_replace('/\.ingredient$/D', '', $base);
    return in_array($metadata, ['c2pa.metadata', 'cawg.metadata'], true) ? $metadata : 'entity.metadata';
}

/**
 * The plugin's prefix:name for each key of a stds.exif or metadata
 * assertion that is in c2pa_check_manifest_keys() and has a value, with the
 * values.
 *
 * @param array<mixed> $data
 * @return array<string, list<mixed>>
 */
function c2pa_check_namespaced_keys(array $data): array
{
    $context = $data['@context'] ?? null;
    $bound = is_array($context) && !array_is_list($context) ? $context : [];
    $namespaces = c2pa_check_manifest_namespaces();
    $found = [];
    foreach ($data as $key => $value) {
        if (!is_string($key) || !c2pa_check_has_value($value)) {
            continue;
        }
        $parts = explode(':', $key, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            continue;
        }
        [$prefix, $name] = $parts;
        $uri = $bound[$prefix] ?? null;
        foreach (c2pa_check_manifest_keys() as [, $plugin, $listed]) {
            $match = is_string($uri)
                ? strcasecmp($name, $listed) === 0 && array_filter(
                    $namespaces[$plugin],
                    static fn (string $known): bool => strcasecmp($known, $uri) === 0
                ) !== []
                : !array_key_exists($prefix, $bound) && $key === $plugin . ':' . $listed;
            if ($match) {
                $found[$plugin . ':' . $listed][] = $value;
            }
        }
    }
    return $found;
}

/** A value that is present: not null, not blank, not an empty list. */
function c2pa_check_has_value(mixed $value): bool
{
    return match (true) {
        is_string($value) => trim($value) !== '',
        is_array($value) => $value !== [],
        default => $value !== null && $value !== false,
    };
}

/**
 * SPEC-014: an ExifTool key as [family 0, family 1, name]. `-G0:1` writes
 * `family0:family1:Name`, or `family1:Name` when both groups have the same
 * name; `-G1` writes `family1:Name`, read the same way. Null for any other
 * shape.
 *
 * @return array{string, string, string}|null
 */
function c2pa_check_split_tag(string $key): ?array
{
    $parts = explode(':', $key);
    if (count($parts) === 2) {
        array_unshift($parts, $parts[0]);
    }
    if (count($parts) !== 3 || in_array('', $parts, true)) {
        return null;
    }
    return [$parts[0], $parts[1], $parts[2]];
}

/**
 * SPEC-014: the items of c2pa_check_file_rules() that have a value in one
 * file's tags, with those values. An item is a fixed string, without the
 * maker's group name.
 *
 * @param array<mixed> $tags
 * @return array<string, list<mixed>>
 */
function c2pa_check_file_present(array $tags): array
{
    $present = [];
    foreach ($tags as $key => $value) {
        $split = c2pa_check_split_tag((string) $key);
        if ($split === null || !c2pa_check_has_value($value)) {
            continue;
        }
        [$family0, $group, $name] = $split;
        $items = [$group . ':' . $name => true];
        if ($family0 === 'MakerNotes') {
            $items['MakerNotes'] = true;
            $items['MakerNotes:' . $name] = true;
        }
        if (strcasecmp($group . ':' . $name, 'XMP-GCamera:HdrPlusMakernote') === 0) {
            $items['XMP-GCamera:HdrPlusMakernote'] = true;
        }
        // the first MPF image is the primary image itself
        if (
            $family0 === 'MPF' && preg_match('/^MPImage([0-9]+)$/D', $group, $m) === 1 && (int) $m[1] >= 2
            && ($name === 'PreviewImage' || preg_match('/^MPImage[0-9]+$/D', $name) === 1)
        ) {
            $items['MPF:image'] = true;
        }
        foreach (array_keys($items) as $item) {
            $present[$item][] = $value;
        }
    }
    return $present;
}

/**
 * The findings without the values: what is stored.
 *
 * @param list<array{category: string, where: string, item: string, values: list<mixed>}> $found
 * @return list<array{category: string, where: string, item: string}>
 */
function c2pa_check_without_values(array $found): array
{
    return array_map(static fn (array $entry): array => [
        'category' => $entry['category'], 'where' => $entry['where'], 'item' => $entry['item'],
    ], $found);
}

/**
 * Findings in ExifTool's `-j -G0:1 -a` output for one file.
 *
 * @param array<mixed> $exiftoolJson
 * @return list<array{category: string, where: string, item: string}>
 */
function c2pa_check_file_findings(array $exiftoolJson): array
{
    return c2pa_check_without_values(c2pa_check_file_found($exiftoolJson));
}

/**
 * SPEC-023: the findings in ExifTool's output, each with its values.
 *
 * @param array<mixed> $exiftoolJson
 * @return list<array{category: string, where: string, item: string, values: list<mixed>}>
 */
function c2pa_check_file_found(array $exiftoolJson): array
{
    $tags = $exiftoolJson[0] ?? null;
    if (!is_array($tags)) {
        return [];
    }
    $present = c2pa_check_file_present($tags);
    // SPEC-023 AC9: EXIF keeps north or south, and east or west, in a tag of its own
    foreach (['GPS:GPSLatitude', 'GPS:GPSLongitude'] as $item) {
        $direction = $present[$item . 'Ref'][0] ?? null;
        if (isset($present[$item]) && is_string($direction)) {
            $present[$item] = array_map(
                static fn (mixed $value): mixed => is_scalar($value) ? $value . ' ' . $direction : $value,
                $present[$item]
            );
        }
    }
    $findings = [];
    foreach (c2pa_check_file_rules() as $category => $items) {
        foreach ($items as $item) {
            if (isset($present[$item])) {
                $findings[] = [
                    'category' => $category, 'where' => 'file', 'item' => $item, 'values' => $present[$item],
                ];
            }
        }
    }
    return $findings;
}

/**
 * Findings in the manifests of a verifier report (`toArray()`): the active
 * manifest first, then the others (`ingredient_manifest`). An assertion
 * label's instance suffix (`__1`) is ignored. Duplicates are dropped.
 * SPEC-028: $signers, by manifest label, as c2pa_check_signers() gives them;
 * $redacted, the redacted assertions' URIs, as c2pa_check_redacted() gives them.
 *
 * @param array<mixed> $report
 * @param array<mixed> $signers
 * @param list<string> $redacted
 * @return list<array{category: string, where: string, item: string}>
 */
function c2pa_check_manifest_findings(array $report, array $signers = [], array $redacted = []): array
{
    return c2pa_check_without_values(c2pa_check_manifest_found($report, $signers, $redacted));
}

/**
 * SPEC-023: the findings in the manifests of a verifier report, each with
 * its values: those of all earlier versions together. SPEC-028: $signers and
 * $redacted as for c2pa_check_manifest_findings().
 *
 * @param array<mixed> $report
 * @param array<mixed> $signers
 * @param list<string> $redacted
 * @return list<array{category: string, where: string, item: string, values: list<mixed>}>
 */
function c2pa_check_manifest_found(array $report, array $signers = [], array $redacted = []): array
{
    $manifests = $report['manifests'] ?? null;
    if (!is_array($manifests)) {
        return [];
    }
    $active = $report['active_manifest'] ?? null;
    if (is_string($active) && isset($manifests[$active])) {
        $manifests = [$active => $manifests[$active]] + $manifests;
    }

    $findings = [];
    foreach ($manifests as $label => $manifest) {
        $where = (is_string($active) && (string) $label === $active) ? 'manifest' : 'ingredient_manifest';
        if (!is_array($manifest)) {
            continue;
        }
        // the plugin's items found in this manifest
        $items = c2pa_check_earlier_versions($manifest, $where === 'manifest', $redacted);
        // SPEC-028: the signer of an earlier version; the active signer is SPEC-016's
        $signer = $signers[(string) $label] ?? null;
        if ($where === 'ingredient_manifest' && is_array($signer)) {
            foreach (['organization', 'name'] as $part) {
                if (is_string($signer[$part] ?? null) && $signer[$part] !== '') {
                    $items['signer.' . $part][] = $signer[$part];
                }
            }
        }
        $assertions = $manifest['assertions'] ?? null;
        foreach (is_array($assertions) ? $assertions : [] as $assertion) {
            if (!is_array($assertion) || !is_string($assertion['label'] ?? null)) {
                continue;
            }
            $base = (string) preg_replace('/__\d+$/D', '', $assertion['label']);
            $group = c2pa_check_assertion_group($base);
            $data = $assertion['data'] ?? null;
            // SPEC-028: an action's description, free text, in any manifest; not read for names
            if (in_array($base, ['c2pa.actions', 'c2pa.actions.v2'], true) && is_array($data)) {
                foreach (is_array($data['actions'] ?? null) ? $data['actions'] : [] as $action) {
                    $text = is_array($action) ? ($action['description'] ?? null) : null;
                    if (is_string($text) && trim($text) !== '') {
                        $items['action.description'][] = $text;
                    }
                }
            }
            if ($group === 'cawg.identity') {
                $items['cawg.identity'][] = true;
            } elseif ($group === 'stds.schema-org.CreativeWork' && is_array($data)) {
                foreach ($data as $key => $value) {
                    foreach (c2pa_check_creative_work_keys() as [, $listed]) {
                        if (is_string($key) && strcasecmp($key, $listed) === 0 && c2pa_check_has_value($value)) {
                            $items[$group . '/' . $listed][] = $value;
                        }
                    }
                }
            } elseif ($group !== null && is_array($data)) {
                foreach (c2pa_check_namespaced_keys($data) as $key => $values) {
                    $items[$group . '/' . $key] = [...$items[$group . '/' . $key] ?? [], ...$values];
                }
            }
        }

        // in a fixed order: stds.exif, the metadata assertions, CreativeWork, identity
        $order = [];
        foreach (['stds.exif', 'c2pa.metadata', 'cawg.metadata', 'entity.metadata'] as $group) {
            foreach (c2pa_check_manifest_keys() as [$category, $prefix, $name]) {
                $order[] = [$category, $group . '/' . $prefix . ':' . $name];
            }
        }
        foreach (c2pa_check_creative_work_keys() as [$category, $key]) {
            $order[] = [$category, 'stds.schema-org.CreativeWork/' . $key];
        }
        $order[] = ['identity', 'cawg.identity'];
        // SPEC-015: earlier versions
        $order[] = ['file_name', 'ingredient.title'];
        $order[] = ['file_name', 'claim.title'];
        $order[] = ['embedded_image', 'ingredient.thumbnail'];
        $order[] = ['embedded_image', 'claim.thumbnail'];
        // SPEC-028
        $order[] = ['earlier_signer', 'signer.organization'];
        $order[] = ['earlier_signer', 'signer.name'];
        $order[] = ['action_text', 'action.description'];
        foreach ($order as [$category, $item]) {
            if (isset($items[$item])) {
                $finding = $findings["$where $item"]
                    ?? ['category' => $category, 'where' => $where, 'item' => $item, 'values' => []];
                array_push($finding['values'], ...$items[$item]);
                $findings["$where $item"] = $finding;
            }
        }
    }
    return array_values($findings);
}

/**
 * SPEC-015: what one manifest of the report keeps of earlier versions, as
 * the plugin's items: its ingredients' titles and thumbnails, and, for a
 * manifest other than the active one, its own title and claim thumbnail.
 * The active manifest's own title and thumbnail show the file itself and
 * are not counted. SPEC-028: a thumbnail whose assertion is in $redacted is
 * gone and not counted either.
 *
 * @param array<mixed> $manifest
 * @param list<string> $redacted the redacted assertions' absolute URIs
 * @return array<string, list<mixed>> per item: the titles; true for a thumbnail
 */
function c2pa_check_earlier_versions(array $manifest, bool $isActive, array $redacted = []): array
{
    $isTitle = static fn (mixed $title): bool => is_string($title) && trim($title) !== '';
    $isThumbnail = static fn (mixed $thumbnail): bool => isset($thumbnail)
        && !(is_array($thumbnail) && in_array($thumbnail['identifier'] ?? null, $redacted, true));
    $titles = [];
    $thumbnails = [];
    $ingredients = $manifest['ingredients'] ?? null;
    foreach (is_array($ingredients) ? $ingredients : [] as $ingredient) {
        if (!is_array($ingredient)) {
            continue;
        }
        if ($isTitle($ingredient['title'] ?? null)) {
            $titles[] = $ingredient['title'];
        }
        if ($isThumbnail($ingredient['thumbnail'] ?? null)) {
            $thumbnails[] = true;
        }
    }
    $items = array_filter(['ingredient.title' => $titles, 'ingredient.thumbnail' => $thumbnails]);
    if (!$isActive && $isTitle($manifest['title'] ?? null)) {
        $items['claim.title'] = [$manifest['title']];
    }
    if (!$isActive && $isThumbnail($manifest['thumbnail'] ?? null)) {
        $items['claim.thumbnail'] = [true];
    }
    return $items;
}

/**
 * Runs ExifTool on $path (`-j -G0:1 -a`, SPEC-014; the path as one argument after
 * `--`) within a time limit (SPEC-007: 30 seconds by default) and returns
 * its JSON; null when it fails or its output is not ExifTool's JSON;
 * 'timeout' when it did not finish in time. $command is the escaped command
 * from get_utility_path().
 *
 * @return list<mixed>|'timeout'|null
 */
function c2pa_check_run_exiftool(string $command, string $path, ?int $seconds = null): array|string|null
{
    require_once __DIR__ . '/process.php';
    $result = c2pa_check_run_limited(
        $command . ' -j -G0:1 -a -- ' . escapeshellarg($path),
        $seconds ?? c2pa_check_exiftool_timeout()
    );
    if ($result['status'] === 'timeout') {
        return 'timeout';
    }
    if ($result['status'] !== 'ok') {
        return null;
    }
    $json = json_decode($result['output'], true);
    return is_array($json) && array_is_list($json) && is_array($json[0] ?? null) ? $json : null;
}

/**
 * SPEC-003 decision logic: scan the stored original and store one row,
 * with every dependency passed in (as SPEC-002's
 * c2pa_check_verify_resource()).
 *
 * @param callable(): array{operational: bool, ...} $environment the SPEC-001 check; the value of
 *     its exiftool entry is the version stored
 * @param callable(int): (string|false)                     $originalPath
 * @param callable(string): (array<mixed>|string|null)      $exiftool          ExifTool's JSON; null on failure;
 *     'timeout' when it did not finish in time (SPEC-007)
 * @param list<array{category: string, where: string, item: string}>|null $manifestFindings null: no report
 * @param callable(int, array<string, string|int|null>): void $store
 * @param callable(): string|null                           $now
 * @param (callable(int, array<mixed>): string)|null $storeLinks SPEC-031: stores
 *     the fingerprints of the values and gives the key's id ('' without a key); null: they are not
 *     stored by this scan (SPEC-011), and $linkKey is kept
 * @param list<array{kind: string, value: string}> $manifestLinks SPEC-031: the values in the manifests
 * @param string|null $linkKey SPEC-031: the stored key's id, kept when $storeLinks is null
 */
function c2pa_check_scan_resource(
    int $ref,
    callable $environment,
    callable $originalPath,
    callable $exiftool,
    ?array $manifestFindings,
    callable $store,
    ?callable $now = null,
    ?callable $storeLinks = null,
    array $manifestLinks = [],
    ?string $linkKey = null,
): void {
    $now ??= static fn (): string => date('Y-m-d H:i:s');

    $env = $environment();
    if ($env['operational'] !== true) {
        return;
    }
    $version = null;
    foreach (is_array($env['checks'] ?? null) ? $env['checks'] : [] as $check) {
        if (is_array($check) && ($check['id'] ?? null) === 'exiftool' && is_string($check['value'] ?? null)) {
            $version = $check['value'];
        }
    }

    $row = [
        'status' => 'error',
        'findings' => null,
        'manifest_scanned' => $manifestFindings === null ? 0 : 1,
        'error' => null,
        'exiftool_version' => $version,
        'scanned_at' => $now(),
        'rules_version' => C2PA_CHECK_PRIVACY_RULES,
        'link_key' => $linkKey,
    ];
    // SPEC-031 AC1, AC8: the fingerprints first, then the row with the key's id; a failure
    // leaves the id null, for cron to try again, and costs nothing else
    /** @param list<array{kind: string, value: string}> $values */
    $links = static function (array $values) use ($ref, $storeLinks, &$row): void {
        if ($storeLinks === null) {
            return;
        }
        try {
            $row['link_key'] = $storeLinks($ref, $values);
        } catch (Throwable) {
            $row['link_key'] = null;
        }
    };

    $path = $originalPath($ref);
    if (!is_string($path) || $path === '' || !is_file($path)) {
        $links([]);
        $store($ref, array_replace($row, ['error' => 'file_missing']));
        return;
    }

    try {
        $json = $exiftool($path);
    } catch (Throwable) {
        $json = null;
    }
    if ($json === 'timeout') { // SPEC-007 AC2
        $links($manifestLinks);
        $store($ref, array_replace($row, ['error' => 'exiftool_timeout']));
        return;
    }
    if (!is_array($json)) {
        $links($manifestLinks);
        $store($ref, array_replace($row, ['error' => 'exiftool_failed']));
        return;
    }

    $fileFound = c2pa_check_file_found($json);
    $findings = c2pa_check_without_values($fileFound);
    try { // SPEC-021: without this one, the other findings stay
        require_once __DIR__ . '/after_image.php';
        if (c2pa_check_file_after_image($path, $json)) {
            $findings[] = ['category' => 'after_image', 'where' => 'file', 'item' => 'after_image'];
        }
    } catch (Throwable) {
    }
    array_push($findings, ...($manifestFindings ?? []));
    require_once __DIR__ . '/linkability.php';
    $links([...$manifestLinks, ...c2pa_check_link_values($fileFound)]);
    $store($ref, array_replace($row, [
        'status' => 'done',
        'findings' => json_encode($findings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
    ]));
}

/**
 * The installed ExifTool version as the environment check found it
 * (SPEC-001 AC7), or null when that check did not pass or has no version
 * (SPEC-011).
 *
 * @param array<mixed> $environment the result of c2pa_check_environment()
 */
function c2pa_check_installed_exiftool_version(array $environment): ?string
{
    $checks = is_array($environment['checks'] ?? null) ? $environment['checks'] : [];
    foreach ($checks as $check) {
        if (!is_array($check) || ($check['id'] ?? null) !== 'exiftool') {
            continue;
        }
        $value = $check['value'] ?? null;
        return ($check['ok'] ?? null) === true && is_string($value) && $value !== '' ? $value : null;
    }
    return null;
}

/**
 * The manifest findings of a stored privacy row (SPEC-011): the entries
 * whose place is a manifest, in their stored order. Null when the row has
 * nothing that can be taken over: no row, status other than "done", or
 * findings that are not a JSON list of entries with a string category,
 * a known place and a string item.
 *
 * @param array<mixed>|null $stored
 * @return list<array{category: string, where: string, item: string}>|null
 */
function c2pa_check_stored_manifest_findings(?array $stored): ?array
{
    if ($stored === null || ($stored['status'] ?? null) !== 'done' || !is_string($stored['findings'] ?? null)) {
        return null;
    }
    $entries = json_decode($stored['findings'], true);
    if (!is_array($entries) || !array_is_list($entries)) {
        return null;
    }
    $manifest = [];
    foreach ($entries as $entry) {
        if (
            !is_array($entry)
            || !is_string($entry['category'] ?? null)
            || !is_string($entry['item'] ?? null)
            || !in_array($entry['where'] ?? null, ['file', 'manifest', 'ingredient_manifest'], true)
        ) {
            return null;
        }
        if ($entry['where'] !== 'file') {
            $manifest[] = ['category' => $entry['category'], 'where' => $entry['where'], 'item' => $entry['item']];
        }
    }
    return $manifest;
}

/**
 * SPEC-011: read the file again with ExifTool and rewrite the privacy row,
 * keeping the stored manifest findings (and whether a manifest was
 * scanned). False, with nothing run or written, when the stored row has
 * nothing to take over: the caller then runs the whole check.
 *
 * @param callable(): array{operational: bool, ...}   $environment
 * @param callable(int): (string|false)               $originalPath
 * @param callable(string): (array<mixed>|string|null) $exiftool
 * @param callable(int): (array<mixed>|null)          $storedRow   the stored privacy row
 * @param callable(int, array<string, string|int|null>): void $store
 * @param callable(): string|null                     $now
 */
function c2pa_check_rescan_file(
    int $ref,
    callable $environment,
    callable $originalPath,
    callable $exiftool,
    callable $storedRow,
    callable $store,
    ?callable $now = null,
): bool {
    $stored = $storedRow($ref);
    $manifest = c2pa_check_stored_manifest_findings($stored);
    // SPEC-003 amendment 1: manifest findings of older rules are not taken over
    $rules = is_array($stored) ? ($stored['rules_version'] ?? null) : null;
    if ($manifest === null || !is_numeric($rules) || (int) $rules !== C2PA_CHECK_PRIVACY_RULES) {
        return false;
    }
    $scanned = is_numeric($stored['manifest_scanned'] ?? null) && (int) $stored['manifest_scanned'] === 1;
    // SPEC-031: the manifests are not read here, so the fingerprints stay as they are
    $linkKey = is_string($stored['link_key'] ?? null) ? $stored['link_key'] : null;
    c2pa_check_scan_resource(
        $ref,
        $environment,
        $originalPath,
        $exiftool,
        $scanned ? $manifest : null,
        $store,
        $now,
        null,
        [],
        $linkKey
    );
    return true;
}
