<?php
// The age rules of web/patient.php and web/js/patient_age.js must agree: PHP computes, node compares (tests/js/patient_age_test.js).
require_once __DIR__ . '/../../web/patient.php';
function luhn_complete(string $ten): string { for ($c = 0; $c <= 9; $c++) if (patient_amka_valid($ten . $c)) return $ten . $c; return ''; }
$cases = [];
$dobs = [null, '', '1980-03-15', '2024-02-29', '0196-05-07', '2030-01-01', '1980-02-31', '1905-06-01'];
$amkas = ['', '123', '15038012341', luhn_complete('1503801234'), luhn_complete('0101101234'), luhn_complete('0102261234'),
          luhn_complete('2902001234'), luhn_complete('2902011234'), luhn_complete('3112991234'), luhn_complete('0101001234')];
$ats = ['2026-01-15', '2026-03-15', '2025-02-28', '2125-01-01', ''];
foreach ($dobs as $d) foreach ($amkas as $a) foreach ($ats as $t) {
    if ($t === '') continue;
    $cases[] = ['dob' => $d, 'amka' => $a, 'at' => $t, 'want' => patient_age_auto($d, $a, $t)];
}
passthru('node ' . escapeshellarg(__DIR__ . '/../js/patient_age_test.js') . ' ' . escapeshellarg(json_encode($cases)) . ' 2>&1', $rc);
exit($rc);
