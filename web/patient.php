<?php

/**
 * Patient data helpers (pure functions, unit-tested in tests/static/patient_test.php) and the
 * snapshot a document keeps (PLAN.md §9, D23): what was printed, with the ZPMS guid, never synced back.
 */

/** Whole years between a date of birth and a date (both YYYY-MM-DD); null when either is invalid or the order is wrong. */
function patient_age_at(?string $dobIso, ?string $atIso): ?int {
    $dob = $dobIso ? DateTime::createFromFormat('!Y-m-d', $dobIso) : false;
    $at = $atIso ? DateTime::createFromFormat('!Y-m-d', $atIso) : false;
    if (!$dob || !$at || $dob->format('Y-m-d') !== $dobIso || $at->format('Y-m-d') !== $atIso || $dob > $at) return null;
    return (int)$dob->diff($at)->y;
}

/** A Greek AMKA: 11 digits with a valid Luhn check digit. */
function patient_amka_valid(?string $amka): bool {
    if (!is_string($amka) || !preg_match('/^\d{11}$/', $amka)) return false;
    $sum = 0;
    foreach (str_split(strrev($amka)) as $i => $c) { $x = (int)$c; if ($i % 2) { $x *= 2; if ($x > 9) $x -= 9; } $sum += $x; }
    return $sum % 10 === 0;
}

/**
 * The date of birth an AMKA starts with (DDMMYY), at a date: the century that makes it not later than $atIso
 * (an age of 0-99 when born this century, else 19YY). Null for an invalid AMKA, a day that does not exist,
 * or an age over 120. Only a fallback: a date of birth from ZPMS always wins.
 */
function patient_dob_from_amka(?string $amka, ?string $atIso): ?string {
    if (!patient_amka_valid($amka) || !$atIso) return null;
    [$d, $m, $y] = [(int)substr($amka, 0, 2), (int)substr($amka, 2, 2), (int)substr($amka, 4, 2)];
    foreach ([2000 + $y, 1900 + $y] as $year) {
        if (!checkdate($m, $d, $year)) continue;
        $iso = sprintf('%04d-%02d-%02d', $year, $m, $d);
        $age = patient_age_at($iso, $atIso);
        if ($age !== null) return $age <= 120 ? $iso : null;
    }
    return null;
}

/** A date of birth that can be true at $atIso: valid, not in the future, an age of at most 120. */
function patient_dob_plausible(?string $dobIso, string $atIso): bool {
    $age = patient_age_at($dobIso, $atIso);
    return $age !== null && $age <= 120;
}

/**
 * The age to print at a date: from the date of birth, else from the AMKA. Returns [age as a string or '',
 * 'dob' | 'amka' | ''].
 */
function patient_age_auto(?string $dobIso, ?string $amka, string $atIso): array {
    if ($dobIso && patient_dob_plausible($dobIso, $atIso)) return [(string)patient_age_at($dobIso, $atIso), 'dob'];
    $fromAmka = patient_dob_from_amka($amka, $atIso);
    if ($fromAmka !== null) return [(string)patient_age_at($fromAmka, $atIso), 'amka'];
    return ['', ''];
}

/**
 * Check one patient row from ZPMS field by field; returns the clean row or null.
 * Accepts {guid, name, dob?, gender?, amka?}; anything malformed makes the whole row unusable,
 * and optional fields that are present but malformed are dropped to null (never trusted).
 */
function patient_clean_zpms_row($row, ?string $today = null): ?array {
    if (!is_array($row)) return null;
    $guid = $row['guid'] ?? null;
    $name = $row['name'] ?? null;
    if (!is_string($guid) || !preg_match('/^[0-9a-fA-F-]{36}$/', $guid)) return null;
    if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 255) return null;
    $dob = $row['dob'] ?? null;
    $gender = $row['gender'] ?? null;
    $amka = $row['amka'] ?? null;
    if (is_string($dob) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) && !patient_dob_plausible($dob, $today ?? date('Y-m-d'))) {
        error_log('[zpms-client] a date of birth that cannot be true was dropped');   // never the name
    }
    return [
        'guid'   => strtolower($guid),
        'name'   => trim($name),
        // a date of birth that cannot be true (ZPMS has a few, e.g. 0196-05-07) is dropped, as if absent
        'dob'    => (is_string($dob) && patient_dob_plausible($dob, $today ?? date('Y-m-d'))) ? $dob : null,
        'gender' => in_array($gender, ['M', 'F'], true) ? $gender : null,
        'amka'   => (is_string($amka) && preg_match('/^\d{11}$/', $amka)) ? $amka : null,
    ];
}

/**
 * The document's patient block from a ZPMS patient: what gets printed, age at the document date (from the date
 * of birth, else from the AMKA). `age_from` (dob|amka|'') is for the form's hint only; it is not stored.
 */
function patient_snapshot_from_zpms(array $p, string $docDateIso): array {
    [$age, $from] = patient_age_auto($p['dob'] ?? null, $p['amka'] ?? null, $docDateIso);
    return [
        'name'   => $p['name'],
        'gender' => $p['gender'] ?? '',
        'age'    => $age,
        'age_from' => $from,
        'amka'   => $p['amka'] ?? '',
        'guid'   => $p['guid'],
        'dob'    => $p['dob'] ?? '',
    ];
}
