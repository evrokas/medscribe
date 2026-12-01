#!/usr/bin/env php
<?php
/**
 * Titles never end a page (kit \TitleKeep, base release B6+): each case puts one kind of title at the foot of page 1
 * with too little room for it and 3 lines of what follows, and requires the title to start page 2.
 *
 *   php bin/check_breaks.php
 *
 * The filler is a \vspace that leaves `room` lines on page 1, measured from where it stands, so the cases do not
 * depend on the letterhead's size. About 1 minute (one XeLaTeX job per case).
 */
require_once(__DIR__ . '/lib/cli_boot.php');
require_once(__DIR__ . '/../web/render.php');

$fail = 0;
function check(string $label, bool $ok, string $info = ''): void {
    global $fail;
    if (!$ok) $fail++;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . ($ok || $info === '' ? '' : "  ($info)") . "\n";
}

// a raw LaTeX block that fills page 1 up to `room` lines before its foot
$filler = fn(float $room) => ['id' => 'fill', 'format' => 'latex', 'default' => true,
    'text' => '\\par\\vspace*{\\dimexpr\\pagegoal-\\pagetotal-' . $room . '\\baselineskip\\relax}'];
$text = 'Κείμενο που ακολουθεί τον τίτλο, αρκετά μακρύ ώστε να πιάνει μια ολόκληρη γραμμή στη σελίδα της επιστολής.';
$lines = fn(int $n) => implode(' ', array_fill(0, $n * 2, $text));
$items = fn(int $n) => array_map(fn($i) => ['id' => "i$i", 'text' => "Οδηγία $i. $text", 'default' => true], range(1, $n));

$cases = [
    'a section title' => ['Τίτλος ενότητας', 3.5, [
        ['id' => 'f', 'layout' => 'paragraphs', 'blocks' => [$filler(3.5)]],
        ['id' => 's', 'layout' => 'paragraphs', 'heading' => 'Τίτλος ενότητας', 'blocks' => [['id' => 'b', 'text' => $lines(4), 'default' => true]]]]],
    'a list title ("…:" line before a bullet list)' => ['Τίτλος λίστας:', 2.5, [
        ['id' => 'f', 'layout' => 'paragraphs', 'blocks' => [$filler(2.5)]],
        ['id' => 'p', 'layout' => 'paragraphs', 'blocks' => [['id' => 'b', 'text' => '**Τίτλος λίστας:**', 'default' => true]]],
        ['id' => 'l', 'layout' => 'itemize', 'blocks' => $items(5)]]],
    'a list intro' => ['Εισαγωγή λίστας:', 2.5, [
        ['id' => 'f', 'layout' => 'paragraphs', 'blocks' => [$filler(2.5)]],
        ['id' => 'l', 'layout' => 'itemize', 'intro' => '**Εισαγωγή λίστας:**', 'blocks' => $items(5)]]],
    'a topic title' => ['Τίτλος θέματος', 2.5, [
        ['id' => 'f', 'layout' => 'paragraphs', 'blocks' => [$filler(2.5)]],
        ['id' => 't', 'layout' => 'topics', 'topics' => [['id' => 'tp', 'title' => 'Τίτλος θέματος', 'blocks' => $items(5)]]]]],
    'a "…:" line before the emergency box' => ['Επικοινωνήστε άμεσα εάν:', 5, [
        ['id' => 'f', 'layout' => 'paragraphs', 'blocks' => [$filler(5)]],
        ['id' => 'p', 'layout' => 'paragraphs', 'blocks' => [['id' => 'b', 'text' => '**Επικοινωνήστε άμεσα εάν:**', 'default' => true]]],
        ['id' => 'u', 'layout' => 'urgentbox', 'blocks' => $items(6)]]],
];

$files = base_release_files((int)base_release_current()['id']);
$tmp = sys_get_temp_dir() . '/ms-breaks-' . getmypid() . '.pdf';
foreach ($cases as $label => [$title, $room, $sections]) {
    $type = ['name' => 'breaks', 'lang' => 'gr', 'fields' => [], 'title' => 'Δοκιμή', 'sections' => $sections];
    [$tex] = render_document($type, ['patient' => ['name' => 'Δοκιμή'], 'settings' => ['clinic' => 'Mandra', 'date' => '2026-01-01', 'title' => 'Δοκιμή']]);
    $r = compile_job($files, ['document.tex' => $tex], 'document.tex', 1767225600);
    if (!$r['ok']) { check("$label: compiles", false, substr((string)($r['log_tail'] ?? ''), -300)); continue; }
    file_put_contents($tmp, $r['pdf']);
    $page = fn(int $p) => (string)shell_exec("pdftotext -f $p -l $p " . escapeshellarg($tmp) . ' -');
    $norm = fn(string $s) => str_replace('∆', 'Δ', $s);   // pdftotext reads Δ as the increment sign
    $on1 = str_contains($norm($page(1)), $title); $on2 = str_contains($norm($page(2)), $title);
    check("$label moves to the next page when $room lines are left", !$on1 && $on2, $on1 ? 'still on page 1' : 'not found on page 2');
}
@unlink($tmp);
echo $fail ? "$fail check(s) failed\n" : "Page break checks passed\n";
exit($fail ? 1 : 0);
