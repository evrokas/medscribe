<?php
// The engine's token rule and format parser against tests/fixtures/tokens.json (the editors are checked against the same
// file by tests/js/tokens_test.js, run from here).
require_once __DIR__ . '/../../web/render.php';
$fx = json_decode(file_get_contents(__DIR__ . '/../fixtures/tokens.json'), true);
$fail = 0; $n = 0;
foreach ($fx['tokens'] as $c) {
    $n++;
    $got = [];
    foreach (render_tokenize($c['text']) as $t) if ($t['t'] === 'token') $got[] = [$t['v'], $t['fmt'] ?? ''];
    if ($got !== $c['want']) { $fail++; echo "FAIL  tokens of " . $c['text'] . ': ' . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n"; }
}
foreach ($fx['formats'] as $c) {
    $n++;
    [$o, $e] = render_parse_fmt($c['fmt']);
    if ($c['ok'] ? ($e || $o !== $c['opts']) : !$e) { $fail++; echo "FAIL  format " . $c['fmt'] . ': ' . json_encode([$o, $e], JSON_UNESCAPED_UNICODE) . "\n"; }
}
passthru('node ' . escapeshellarg(__DIR__ . '/../js/tokens_test.js') . ' 2>&1', $rc);
if ($fail) echo "$fail of $n token tests FAILED\n";
exit($fail || $rc ? 1 : 0);
