<?php

declare(strict_types=1);

// SPEC-035: trust lists, as an administrator uploads them. Reading one, and
// the section on the setup page. Pure, but for the verifier's classes, which
// must be loaded (c2pa_check_verifier()).

// AC2: the largest list, in bytes
const C2PA_CHECK_TRUST_BYTES = 1048576;

// AC2: the most certificates in a list; the verifier's own limit
const C2PA_CHECK_TRUST_CERTIFICATES = 256;

// AC12: after how many days a list is said to be old
const C2PA_CHECK_TRUST_DAYS = 90;

// What adding or removing a list can end in, each with a sentence c2pa_check_trust_outcome_...
const C2PA_CHECK_TRUST_OUTCOMES = [
    'added', 'removed', 'size', 'list', 'certificate', 'many', 'key', 'there', 'failed',
];

/**
 * AC1, AC2: what the verifier reads in a list for $kind: 'ok' with its form,
 * how many authorities in it can be used, and its own date and number; or
 * why it is refused. The verifier's own message is not passed on: it can
 * quote the file.
 *
 * @param 'signers'|'timestamps' $kind
 * @return array{outcome: 'ok'|'size'|'list'|'certificate'|'many'|'key', form: string, sha256: string,
 *     certificates: int, issued: string|null, sequence: int|null}
 */
function c2pa_check_trust_read(string $content, string $kind): array
{
    $read = [
        'outcome' => 'ok', 'form' => '', 'sha256' => hash('sha256', $content),
        'certificates' => 0, 'issued' => null, 'sequence' => null,
    ];
    if ($content === '' || strlen($content) > C2PA_CHECK_TRUST_BYTES) {
        return array_replace($read, ['outcome' => 'size']);
    }
    if (preg_match('/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----/', $content) === 1) {
        return array_replace($read, ['outcome' => 'key']);
    }
    if (!c2pa_check_trust_is_list($content)) {
        return array_replace($read, ['outcome' => 'list']);
    }
    try {
        $set = c2pa_check_trust_set($content, $kind, C2PA_CHECK_TRUST_CERTIFICATES);
    } catch (Throwable) {
        return array_replace($read, ['outcome' => c2pa_check_trust_is_long($content, $kind) ? 'many' : 'certificate']);
    }
    if ($set === null) {
        return array_replace($read, ['outcome' => 'certificate']);
    }
    return array_replace($read, [
        'form' => $set->identity->form ?? '',
        // an authority without any time in which it is trusted is in the list, and never used
        'certificates' => count($set->anchors)
            - count(array_filter($set->windows, static fn (?array $window): bool => $window === [])),
        'issued' => $set->identity->issueDateTime ?? null,
        'sequence' => $set->identity->sequenceNumber ?? null,
    ]);
}

/** Whether $content has the shape of a list: the programme's JSON, or PEM with a certificate. */
function c2pa_check_trust_is_list(string $content): bool
{
    $text = ltrim(str_starts_with($content, "\u{FEFF}") ? substr($content, 3) : $content);
    if (!str_starts_with($text, '{')) {
        return str_contains($text, '-----BEGIN CERTIFICATE-----');
    }
    $json = json_decode($text, true, 64);
    return is_array($json) && is_array($json['LoTE'] ?? null) && is_array($json['LoTE']['TrustedEntitiesList'] ?? null);
}

/**
 * The one entry the verifier makes of a list. Throws its TrustException.
 *
 * @param 'signers'|'timestamps' $kind
 */
function c2pa_check_trust_set(string $content, string $kind, int $max): ?Provemark\C2paVerifier\Trust\TrustAnchorSet
{
    $settings = $kind === 'signers'
        ? Provemark\C2paVerifier\Trust\TrustSettings::fromTrustLists($content, null, $max)
        : Provemark\C2paVerifier\Trust\TrustSettings::fromTrustLists(null, $content, $max);
    return $settings->anchorSets[0] ?? null;
}

/**
 * Whether a list that was refused is read when it may be longer.
 *
 * @param 'signers'|'timestamps' $kind
 */
function c2pa_check_trust_is_long(string $content, string $kind): bool
{
    try {
        // no list within the size has as many certificates as bytes
        return c2pa_check_trust_set($content, $kind, C2PA_CHECK_TRUST_BYTES) !== null;
    } catch (Throwable) {
        return false;
    }
}

/**
 * AC4, AC7, AC11: what the stored lists are to the verifier, and their
 * identity together: '' for none; otherwise "s" when one is for signers, "t"
 * when not, and a SHA-256 over the use and the SHA-256 of each, in whatever
 * order. Each list is read by itself, so that it keeps its own use and
 * dates. Null when one of them is not what was uploaded or is refused: then
 * none may be used.
 *
 * @param list<array<array-key, mixed>> $rows kind, sha256, content of c2pa_check_trust
 * @return array{settings: Provemark\C2paVerifier\Trust\TrustSettings|null, id: string}|null
 */
function c2pa_check_trust_settings(array $rows): ?array
{
    $sets = [];
    foreach ($rows as $row) {
        $kind = $row['kind'] ?? null;
        $content = is_string($row['content'] ?? null) ? base64_decode($row['content'], true) : false;
        if (
            ($kind !== 'signers' && $kind !== 'timestamps') || $content === false
            || hash('sha256', $content) !== ($row['sha256'] ?? null)
        ) {
            return null;
        }
        try {
            $set = c2pa_check_trust_set($content, $kind, C2PA_CHECK_TRUST_CERTIFICATES);
        } catch (Throwable) {
            return null;
        }
        if ($set === null) {
            return null;
        }
        $sets[$kind . ':' . $row['sha256']] = $set;
    }
    if ($sets === []) {
        return ['settings' => null, 'id' => ''];
    }
    ksort($sets); // signers before timestamps
    $names = implode("\n", array_keys($sets));
    return [
        'settings' => new Provemark\C2paVerifier\Trust\TrustSettings([], [], [], true, array_values($sets)),
        'id' => (str_starts_with($names, 'signers:') ? 's' : 't') . hash('sha256', $names),
    ];
}

/**
 * AC1, AC12: the section on the setup page: each list, a form to remove it,
 * and one to add another. $rows as c2pa_check_trust_rows() gives them; null:
 * they cannot be read. AC11: not $usable, then files are checked without.
 * $tokenHtml is the hidden field with ResourceSpace's
 * CSRF token; $outcome is what the address says about the last request.
 *
 * @param list<array<array-key, mixed>>|null $rows
 * @param array<string, string> $lang
 */
function c2pa_check_render_trust(
    ?array $rows,
    array $lang,
    string $action,
    string $tokenHtml,
    mixed $outcome,
    int $now,
    bool $usable = true,
): string {
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e($lang[$key] ?? $key);

    $html = '<h2>' . $t('c2pa_check_trust_title') . '</h2><p>' . $t('c2pa_check_trust_does') . '</p>';
    if (is_string($outcome) && in_array($outcome, C2PA_CHECK_TRUST_OUTCOMES, true)) {
        $html .= '<p role="status" data-c2pa-trust-outcome="' . $outcome . '">'
            . $t('c2pa_check_trust_outcome_' . $outcome) . '</p>';
    }
    if ($rows === null) {
        return $html . '<p data-c2pa-trust-unreadable><strong>' . $t('c2pa_check_trust_unreadable') . '</strong></p>';
    }

    if (!$usable) {
        $html .= '<p data-c2pa-trust-unusable><strong>' . $t('c2pa_check_trust_unusable') . '</strong></p>';
    }

    $form = '<form method="post" action="' . $e($action) . '"';
    if ($rows === []) {
        $html .= '<p data-c2pa-trust-none>' . $t('c2pa_check_trust_none') . '</p>';
    } else {
        $html .= '<div class="Listview"><table class="ListviewStyle"><tr class="ListviewTitleStyle">';
        foreach (['kind', 'form', 'certificates', 'issued', 'added', 'sha256'] as $column) {
            $html .= '<th>' . $t('c2pa_check_trust_' . $column) . '</th>';
        }
        $html .= '<th></th></tr>';
        foreach ($rows as $row) {
            $html .= c2pa_check_render_trust_row($row, $lang, $form, $tokenHtml, $now);
        }
        $html .= '</table></div>';
    }

    return $html . $form . ' enctype="multipart/form-data">' . $tokenHtml
        . '<input type="hidden" name="action" value="add">'
        . '<div class="Question"><label for="c2pa_check_trust_list">' . $t('c2pa_check_trust_file') . '</label>'
        . '<input type="file" id="c2pa_check_trust_list" name="trust_list" accept=".json,.pem,.crt,.cer" required>'
        . '<div class="clearerleft"></div></div>'
        . '<div class="Question"><label for="c2pa_check_trust_kind">' . $t('c2pa_check_trust_kind') . '</label>'
        . '<select class="stdwidth" id="c2pa_check_trust_kind" name="kind">'
        . '<option value="signers">' . $t('c2pa_check_trust_signers') . '</option>'
        . '<option value="timestamps">' . $t('c2pa_check_trust_timestamps') . '</option>'
        . '</select><div class="clearerleft"></div></div>'
        . '<div class="Question"><input type="submit" value="' . $t('c2pa_check_trust_add') . '">'
        . '<div class="clearerleft"></div></div></form>';
}

/**
 * One list in the section: a row, and when it is old, the sentence about
 * that in a row below it.
 *
 * @param array<array-key, mixed> $row
 * @param array<string, string> $lang
 */
function c2pa_check_render_trust_row(array $row, array $lang, string $form, string $tokenHtml, int $now): string
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $t = static fn (string $key): string => $e($lang[$key] ?? $key);
    $text = static fn (string $name): string => is_scalar($row[$name] ?? null) ? (string) $row[$name] : '';

    $issued = substr($text('issued'), 0, 10) . ($text('sequence') === '' ? '' : ' (' . $text('sequence') . ')');
    $who = $text('fullname') !== '' ? $text('fullname') : $text('username');
    $added = $e($text('added_at')) . '<br>' . ($who === '' ? $t('c2pa_check_officer_removed_user') : $e($who));
    $since = strtotime($text('added_at'));

    return '<tr data-c2pa-trust="' . $e($text('ref')) . '">'
        . '<td>' . $t('c2pa_check_trust_' . ($text('kind') === 'signers' ? 'signers' : 'timestamps')) . '</td>'
        . '<td>' . ($text('form') === 'lote' ? 'JSON' : 'PEM') . '</td>'
        . '<td>' . $e($text('certificates')) . '</td>'
        . '<td>' . $e(trim($issued)) . '</td>'
        . '<td>' . $added . '</td>'
        . '<td class="c2pa-check-trust-sha256">' . $e($text('sha256')) . '</td>'
        . '<td>' . $form . '>' . $tokenHtml . '<input type="hidden" name="action" value="remove">'
        . '<input type="hidden" name="list" value="' . $e($text('ref')) . '">'
        . '<input type="submit" value="' . $t('c2pa_check_trust_remove') . '"></form></td></tr>'
        . ($since !== false && $now - $since <= C2PA_CHECK_TRUST_DAYS * 86400 ? ''
            : '<tr data-c2pa-trust-old="' . $e($text('ref')) . '"><td colspan="7"><strong>'
                . $t('c2pa_check_trust_old') . '</strong></td></tr>');
}
