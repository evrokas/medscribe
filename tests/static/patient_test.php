<?php
// Unit tests of web/patient.php (pure functions). Run by tests/run_all.php.
require_once __DIR__ . '/../../web/patient.php';
$fail = 0; $n = 0;
function eq($got, $want, string $label): void {
    global $fail, $n; $n++;
    if ($got !== $want) { $fail++; echo "FAIL  $label\n      got:  " . var_export($got, true) . "\n      want: " . var_export($want, true) . "\n"; }
}
// age at the document date, not today
eq(patient_age_at('1980-03-15', '2026-03-14'), 45, 'the day before the birthday');
eq(patient_age_at('1980-03-15', '2026-03-15'), 46, 'on the birthday');
eq(patient_age_at('2024-02-29', '2025-02-28'), 0, 'leap-day birth, before the 1st birthday');
eq(patient_age_at('2024-02-29', '2025-03-01'), 1, 'leap-day birth, after');
eq(patient_age_at('1980-03-15', '1979-01-01'), null, 'document before birth');
eq(patient_age_at('1980-02-31', '2026-01-01'), null, 'invalid date of birth');
eq(patient_age_at(null, '2026-01-01'), null, 'no date of birth');
eq(patient_age_at('1980-03-15', ''), null, 'no document date');

$g = 'AAAAAAAA-1111-4111-8111-AAAAAAAAAAAA';
eq(patient_clean_zpms_row(['guid' => $g, 'name' => ' Μαρία ', 'dob' => '1980-03-15', 'gender' => 'F', 'amka' => '22222222222']),
   ['guid' => strtolower($g), 'name' => 'Μαρία', 'dob' => '1980-03-15', 'gender' => 'F', 'amka' => '22222222222'], 'a good row is cleaned');
eq(patient_clean_zpms_row(['guid' => $g, 'name' => 'X', 'dob' => 'garbage', 'gender' => 'Z', 'amka' => '12']),
   ['guid' => strtolower($g), 'name' => 'X', 'dob' => null, 'gender' => null, 'amka' => null], 'malformed optional fields become null');
eq(patient_clean_zpms_row(['guid' => 'nope', 'name' => 'X']), null, 'bad guid rejected');
eq(patient_clean_zpms_row(['guid' => $g, 'name' => '']), null, 'empty name rejected');
eq(patient_clean_zpms_row(['guid' => $g, 'name' => ['x']]), null, 'non-string name rejected');
eq(patient_clean_zpms_row(['guid' => $g, 'name' => str_repeat('x', 300)]), null, 'overlong name rejected');
eq(patient_clean_zpms_row('str'), null, 'non-array rejected');

$p = patient_clean_zpms_row(['guid' => $g, 'name' => 'Μαρία', 'dob' => '1980-03-15', 'gender' => 'F', 'amka' => null]);
eq(patient_snapshot_from_zpms($p, '2026-01-15'), ['name' => 'Μαρία', 'gender' => 'F', 'age' => '45', 'age_from' => 'dob', 'amka' => '', 'guid' => strtolower($g), 'dob' => '1980-03-15'], 'snapshot with age at the document date');
$p['dob'] = null; $p['gender'] = null;
eq(patient_snapshot_from_zpms($p, '2026-01-15')['age'], '', 'no dob: age left empty');

// AMKA: Luhn check digit, date of birth from DDMMYY with the right century
function amka(string $ten): string {   // append the Luhn check digit
    for ($c = 0; $c <= 9; $c++) if (patient_amka_valid($ten . $c)) return $ten . $c;
    return '';
}
eq(patient_amka_valid(amka('1503801234')), true, 'Luhn digit accepted');
eq(patient_amka_valid(substr(amka('1503801234'), 0, 10) . ((int)substr(amka('1503801234'), 10) + 1) % 10), false, 'wrong check digit refused');
eq(patient_amka_valid('123'), false, 'short AMKA refused');
eq(patient_dob_from_amka(amka('1503801234'), '2026-01-15'), '1980-03-15', '80 -> 1980');
eq(patient_dob_from_amka(amka('0101101234'), '2026-01-15'), '2010-01-01', '10 -> 2010 (a child)');
eq(patient_dob_from_amka(amka('0101261234'), '2026-01-15'), '2026-01-01', 'born this year');
eq(patient_dob_from_amka(amka('0102261234'), '2026-01-15'), '1926-02-01', 'not yet born in 2026 -> 1926');
eq(patient_dob_from_amka(amka('2902001234'), '2026-01-15'), '2000-02-29', '29 Feb 2000 exists');
eq(patient_dob_from_amka(amka('2902011234'), '2026-01-15'), null, '29 Feb 2001 does not exist');
eq(patient_dob_from_amka(amka('3204801234'), '2026-01-15'), null, 'day 32');
eq(patient_dob_from_amka(amka('0101001234'), '2126-06-01'), null, 'age over 120');
eq(patient_age_auto('1980-03-15', amka('0101101234'), '2026-01-15'), ['45', 'dob'], 'the date of birth wins over the AMKA');
eq(patient_age_auto(null, amka('1503801234'), '2026-01-15'), ['45', 'amka'], 'no dob: age from the AMKA');
eq(patient_age_auto('0196-05-07', amka('1503801234'), '2026-01-15'), ['45', 'amka'], 'impossible dob: the AMKA is used');
eq(patient_age_auto('0196-05-07', '', '2026-01-15'), ['', ''], 'nothing usable: empty');
eq(patient_clean_zpms_row(['guid' => $g, 'name' => 'X', 'dob' => '0196-05-07'], '2026-01-15')['dob'], null, 'impossible dob from ZPMS dropped');
eq(patient_clean_zpms_row(['guid' => $g, 'name' => 'X', 'dob' => '2030-01-01'], '2026-01-15')['dob'], null, 'future dob from ZPMS dropped');
$p['amka'] = amka('1503801234');
eq(patient_snapshot_from_zpms($p, '2026-01-15')['age'] . '/' . patient_snapshot_from_zpms($p, '2026-01-15')['age_from'], '45/amka', 'ZPMS patient without dob: age from the AMKA');
echo $fail ? "$fail of $n patient tests FAILED\n" : '';
exit($fail ? 1 : 0);
