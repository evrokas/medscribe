<?php

/**
 * Rendering engine (PLAN.md §7.1): a type definition + a document's inputs -> a complete,
 * standalone .tex in the kit's style. Pure functions, no database, no web request, so they
 * are unit-tested on their own (tests/static/render_test.php).
 *
 * TYPE DEFINITION (JSON, versioned in the store as `typedef/<name>`):
 *   name, label, lang (gr|en), paper (a4|a5), title, closing, stamp (yes|no), has_patient? (false = a practice document with no patient; "optional" = a patient may be given, the name is not required),
 *   fields: {id: {type: text|date|number|radio|checkbox, label, default?, placeholder?, required?, datefmt? (date fields: how the date prints
 *            everywhere it is used, also in a block with its own datefmt; without one: the block's datefmt, else d/m/Y),
 *            options? (radio / checkbox: [{id, label, text?}]; label = on the form, text = printed (only {m|f} markup), else the label;
 *                      the document stores the option id(s): radio "id", checkbox ["id", ...]; default likewise),
 *            format? {before, after, empty, case (as-is|lower|upper|first), sep, last, style (inline|list): checkbox only, fmt: date only}
 *                     how the field prints everywhere (render_field_fmt: usage > field format/datefmt > block datefmt > defaults)}}
 *   reviewed?: date  the doctor reviewed the wording (an imported type: its kit file is no longer the reference)
 *   titles?: [..]  closings?: [..]   alternatives offered for the title / closing (the first is the default)
 *   shared?: {name: sha256}          shared components this type uses, pinned by hash (see render_resolve_type)
 *   sections: [{id, slot, heading?, heading_level? (section|subsection), layout, optional?, default?, placeholder? (grey hint in the
 *               composer's free-text box, never printed), label? (the section's name in the composer when it has no heading),
 *               blocks: [...] | use: name + default_block (the blocks come from a shared component)}]
 *     layout: paragraphs | itemize | enumerate | description | patient-info | urgentbox | medtable
 *             (topics: an enumerated list of topics, each `{id, title, style: itemize|paragraph, blocks}`; a topic with no active block is left out;
 *              in a paragraph topic, consecutive blocks with `item: true` form a bullet list under the paragraph before them)
 *             (urgentbox: a block with a `label`, even "", prints as a heading line \\item[label] with no bullet)
 *             (medtable: rows from inputs.meds, chosen from a shared drug library: section `library` = component name;
 *              `intro` = markup printed above the table when it has rows)
 *     block:  {id, text, default (on/off), group? (choice group: at most one on), label?
 *              (description term / patient-info row label), format? markup|latex,
 *              datefmt? (date format inside this block, for every date in it: a PHP date() format such as d/m/Y, j/n/Y, d-m-Y, or "long" =
 *              20 Φεβρουαρίου 2026; for the dates in it that have no datefmt of their own)}
 *
 * BLOCK TEXT MARKUP (everything else is escaped, so text can never break the build):
 *   {Ο|Η}      gender variant: first = male, second = female, from the patient's gender
 *   @name      a field of the type, or a built-in: patient, age, amka, clinic, date
 *   @name{key=value ...}  the field with its own format here (the keys of `format`; a value with spaces in "double quotes",
 *              no " or braces inside), e.g. @symptoms{sep=", " last=" ή "}, @op_date{fmt=long}; braces right after a token
 *              holding an "=" are a format, any other braces are markup as usual
 *   {v:L4-5}   spine level, set with \V{...}        {br}  line break inside a table cell
 *   **bold**   *italic*   blank line = new paragraph, a single line break = a space
 *   \\<space> = a normal (not sentence-end) space;  to print a literal * or @ or { use a backslash
 *
 * DOCUMENT INPUTS (JSON in documents.inputs):
 *   patient {prefix?, name, age, amka, gender (M|F|''), guid?}
 *   settings {clinic, title, closing, stamp, paper, date (YYYY-MM-DD), code?}
 *   fields {id: value}                                   (radio: an option id; checkbox: a list of option ids)
 *   blocks {blockId: {on?: bool, text?: string}}          choices and local edits (D9)
 *   groups {groupId: blockId|''}                          the chosen block of a choice group
 *   sections {sectionId: {on: bool}}                      optional sections
 *   extra {sectionId: [{text}]}                           free text added to a section (in a list layout: one item per line)
 *   meds {sectionId: [{name, dose, freq, days, notes}]}   the rows of a medtable section (cells use the same markup; {br} = line break in a cell)
 */

const RENDER_CLINICS = ['Mandra', 'Peristeri', 'Bioclinic', 'Psychikou', 'Metropolitan', 'Dunant', 'Euroclinic', 'Marousi'];
const RENDER_LAYOUTS = ['paragraphs', 'itemize', 'enumerate', 'description', 'patient-info', 'urgentbox', 'medtable', 'topics'];

/**
 * Expand `use` sections with the blocks of their shared component (PLAN.md §4: shared components are
 * stored and versioned once). $load(sha256) returns the component's decoded JSON {name, blocks: [...]}.
 * Every block of a component is an alternative in one choice group named after the component; the one
 * named by the section's `default_block` (if any) is on by default.
 */
function render_resolve_type(array $type, callable $load): array {
    foreach ($type['sections'] as &$sec) {
        if (isset($sec['library'])) {
            $sha = $type['shared'][$sec['library']] ?? null;
            $comp = is_string($sha) ? $load($sha) : null;
            if (!is_array($comp) || !isset($comp['drugs'])) throw new RuntimeException('library ' . $sec['library'] . ' is missing');
            $sec['drugs'] = $comp['drugs'];
            continue;
        }
        if (!isset($sec['use'])) continue;
        $sha = $type['shared'][$sec['use']] ?? null;
        $comp = is_string($sha) ? $load($sha) : null;
        if (!is_array($comp) || !isset($comp['blocks'])) throw new RuntimeException('shared component ' . $sec['use'] . ' is missing');
        $blocks = [];
        foreach ($comp['blocks'] as $b) {
            $b['group'] = $comp['group'] ?? $sec['use'];
            $b['default'] = ($b['id'] === ($sec['default_block'] ?? null));
            $b['from'] = 'shared:' . $sec['use'];
            $blocks[] = $b;
        }
        $sec['blocks'] = $blocks;
    }
    unset($sec);
    return $type;
}

/**
 * CASE FEATURES (PLAN.md D17, §12.3). A type may define `features: {id: {label, ops: [...]}}`; the doctor adds a
 * feature to a document as a chip and its operations change the document's choices:
 *   {op: enable, block}   switch a block on (a block of a choice group becomes the group's choice)
 *   {op: disable, block}  switch a block off (a block of a choice group: the group's choice is cleared if it is this block)
 *   {op: set, field, value}   set a field
 *   {op: add, section, text}  add free text to a section (markup, @tokens allowed)
 * What each operation replaced is remembered in inputs.feature_undo[feature], so removing the chip puts the
 * document back exactly as it was (added free text is removed only while it is still as the chip added it). Chips stack: a later chip wins. The app proposes, the doctor edits: the
 * operations only set the same choices the doctor can set by hand, and never write clinical wording.
 */
function render_feature_add(array $type, array $inputs, string $feature): array {
    $def = $type['features'][$feature] ?? null;
    if (!$def || in_array($feature, $inputs['features'] ?? [], true)) return $inputs;
    $undo = [];
    $blockGroup = []; $groupDefault = [];
    foreach (render_expand_sections($type) as $sec) foreach (($sec['blocks'] ?? []) as $b) if (isset($b['group'])) {
        $blockGroup[$b['id']] = $b['group'];
        if (!empty($b['default'])) $groupDefault[$b['group']] = $b['id'];
    }
    foreach (($def['ops'] ?? []) as $op) {
        switch ($op['op'] ?? '') {
            case 'enable': case 'disable':
                $id = $op['block']; $on = $op['op'] === 'enable';
                if (isset($blockGroup[$id])) {
                    // a block of a choice group: enable makes it the choice; disable clears the choice, if it is this block
                    $g = $blockGroup[$id];
                    $chosen = array_key_exists($g, $inputs['groups'] ?? []) ? $inputs['groups'][$g] : ($groupDefault[$g] ?? '');
                    if (!$on && $chosen !== $id) break;
                    $undo[] = ['t' => 'group', 'k' => $g, 'had' => array_key_exists($g, $inputs['groups'] ?? []), 'v' => $inputs['groups'][$g] ?? null];
                    $inputs['groups'][$g] = $on ? $id : '';
                } else {
                    $undo[] = ['t' => 'block', 'k' => $id, 'had' => isset($inputs['blocks'][$id]['on']), 'v' => $inputs['blocks'][$id]['on'] ?? null];
                    $inputs['blocks'][$id]['on'] = $on;
                }
                break;
            case 'set':
                $undo[] = ['t' => 'field', 'k' => $op['field'], 'had' => array_key_exists($op['field'], $inputs['fields'] ?? []), 'v' => $inputs['fields'][$op['field']] ?? null];
                $inputs['fields'][$op['field']] = is_array($op['value'] ?? null) ? array_values(array_map('strval', $op['value'])) : (string)($op['value'] ?? '');   // a list for a checkbox field
                break;
            case 'add':
                $sec = $op['section']; $cur = $inputs['extra'][$sec][0]['text'] ?? '';
                $undo[] = ['t' => 'extra', 'k' => $sec, 'text' => $op['text']];
                $inputs['extra'][$sec] = [['text' => trim($cur . "\n\n" . $op['text'])]];
                break;
        }
    }
    $inputs['features'] = array_merge($inputs['features'] ?? [], [$feature]);
    $inputs['feature_undo'][$feature] = $undo;
    return $inputs;
}

/** Remove a feature chip and undo its operations (in reverse order). */
function render_feature_remove(array $type, array $inputs, string $feature): array {
    if (!in_array($feature, $inputs['features'] ?? [], true)) return $inputs;
    foreach (array_reverse($inputs['feature_undo'][$feature] ?? []) as $u) {
        switch ($u['t']) {
            case 'block': if ($u['had']) $inputs['blocks'][$u['k']]['on'] = $u['v']; else unset($inputs['blocks'][$u['k']]['on']); break;
            case 'group': if ($u['had']) $inputs['groups'][$u['k']] = $u['v']; else unset($inputs['groups'][$u['k']]); break;
            case 'field': if ($u['had']) $inputs['fields'][$u['k']] = $u['v']; else unset($inputs['fields'][$u['k']]); break;
            case 'extra':
                // remove the text this chip added, once (the last copy: it was appended); identical text the doctor typed
                // stays, and if the doctor edited the added text it is theirs now and stays too
                $t = $inputs['extra'][$u['k']][0]['text'] ?? '';
                $pos = $u['text'] === '' ? false : strrpos($t, $u['text']);
                if ($pos === false) break;
                $t = trim(preg_replace('/\n{3,}/', "\n\n", substr($t, 0, $pos) . substr($t, $pos + strlen($u['text']))));
                if ($t === '') unset($inputs['extra'][$u['k']]); else $inputs['extra'][$u['k']] = [['text' => $t]];
                break;
        }
    }
    $inputs['features'] = array_values(array_diff($inputs['features'], [$feature]));
    unset($inputs['feature_undo'][$feature]);
    foreach (($inputs['blocks'] ?? []) as $id => $v) if ($v === []) unset($inputs['blocks'][$id]);
    foreach (['blocks', 'groups', 'fields', 'extra', 'feature_undo', 'features'] as $k) if (isset($inputs[$k]) && $inputs[$k] === []) unset($inputs[$k]);
    return $inputs;
}

/** Escape plain text for LaTeX. */
function tex_escape(string $s): string {
    $map = ['\\' => '\\textbackslash{}', '&' => '\\&', '%' => '\\%', '$' => '\\$', '#' => '\\#', '_' => '\\_',
            '{' => '\\{', '}' => '\\}', '~' => '\\textasciitilde{}', '^' => '\\textasciicircum{}'];
    $s = str_replace("\0", '', $s);
    return strtr($s, $map);
}

function render_format_date(string $iso, string $fmt = 'd/m/Y'): string {
    $d = DateTime::createFromFormat('!Y-m-d', $iso);
    if (!$d || $d->format('Y-m-d') !== $iso) return '';
    if ($fmt === 'long') {   // "20 Φεβρουαρίου 2026" (Greek month in the genitive, as dates are written in a letter)
        $m = ['Ιανουαρίου', 'Φεβρουαρίου', 'Μαρτίου', 'Απριλίου', 'Μαΐου', 'Ιουνίου', 'Ιουλίου', 'Αυγούστου', 'Σεπτεμβρίου', 'Οκτωβρίου', 'Νοεμβρίου', 'Δεκεμβρίου'];
        return $d->format('j') . ' ' . $m[(int)$d->format('n') - 1] . ' ' . $d->format('Y');
    }
    return $d->format($fmt);
}

/** The field types a type may declare (radio: one option; checkbox: any number of options). */
const RENDER_FIELD_TYPES = ['text', 'date', 'number', 'radio', 'checkbox'];
const RENDER_BUILTINS = ['patient', 'age', 'amka', 'clinic', 'date'];

/**
 * Format options (a field's `format`, and a usage override @name{key=value ...}): option => the field types it fits
 * ('*' = every type; built-ins count as text, @date as a date).
 */
const RENDER_FMT_KEYS = ['before' => '*', 'after' => '*', 'empty' => '*', 'case' => '*',
                         'sep' => 'checkbox', 'last' => 'checkbox', 'style' => 'checkbox', 'fmt' => 'date'];
const RENDER_FMT_CASES = ['as-is', 'lower', 'upper', 'first'];
const RENDER_FMT_STYLES = ['inline', 'list'];

/**
 * Parse the inside of a usage override, `sep=", " last=" και " case=lower`: key=value pairs, a value in double quotes
 * (no " inside) or without spaces; pairs separated by spaces or ";". Returns [options, errors].
 */
function render_parse_fmt(string $s): array {
    $opts = []; $err = []; $pos = 0; $len = strlen($s);
    while ($pos < $len) {
        if (!preg_match('/\G[\s;]*([a-z]+)\s*=\s*(?:"([^"]*)"|([^\s";]*))[\s;]*/A', $s, $m, 0, $pos) || $m[0] === '') {
            $err[] = 'cannot read «' . substr($s, $pos) . '» (write key=value, a value with spaces in "double quotes")';
            break;
        }
        $opts[$m[1]] = isset($m[3]) && $m[3] !== '' ? $m[3] : $m[2];
        $pos += strlen($m[0]);
    }
    return [$opts, $err];
}

/** Problems of a set of format options for a field type ('' for a built-in token; 'date' for @date). */
function render_fmt_errors(array $opts, string $ftype): array {
    $err = [];
    foreach ($opts as $k => $v) {
        if (!array_key_exists($k, RENDER_FMT_KEYS)) { $err[] = "unknown format option «{$k}» (" . implode(', ', array_keys(RENDER_FMT_KEYS)) . ')'; continue; }
        if (!is_string($v)) { $err[] = "format option $k must be text"; continue; }
        $fits = RENDER_FMT_KEYS[$k];
        if ($fits !== '*' && $fits !== $ftype) $err[] = "format option «{$k}» is only for $fits fields";
        if ($k === 'case' && !in_array($v, RENDER_FMT_CASES, true)) $err[] = 'case must be ' . implode(', ', RENDER_FMT_CASES);
        if ($k === 'style' && !in_array($v, RENDER_FMT_STYLES, true)) $err[] = 'style must be ' . implode(' or ', RENDER_FMT_STYLES);
        if ($k === 'fmt' && trim($v) === '') $err[] = 'fmt must be a date format such as d/m/Y, or "long"';
    }
    return $err;
}

/**
 * The format a field prints with, one option at a time: the usage override > the field's `format` (and its older
 * `datefmt`) > the block's datefmt (dates) > the defaults (checkbox: ", " and, before the last item, " και " in a
 * Greek type, " and " in an English one).
 */
function render_field_fmt(array $field, array $usage, ?string $blockDatefmt, string $lang): array {
    $f = ['case' => 'as-is', 'style' => 'inline', 'sep' => ', ', 'last' => $lang === 'en' ? ' and ' : ' και ', 'before' => '', 'after' => '',
          'fmt' => $blockDatefmt ?? 'd/m/Y'];
    if (isset($field['datefmt']) && is_string($field['datefmt']) && $field['datefmt'] !== '') $f['fmt'] = $field['datefmt'];
    foreach ([is_array($field['format'] ?? null) ? $field['format'] : [], $usage] as $layer) {
        foreach ($layer as $k => $v) if (array_key_exists($k, RENDER_FMT_KEYS) && is_string($v)) $f[$k] = $v;
        // a separator given without `last` also ends the list (sep=" · " gives "a · b · c")
        if (isset($layer['sep']) && !isset($layer['last'])) $f['last'] = $layer['sep'];
    }
    return $f;
}

function render_apply_case(string $s, string $case): string {
    switch ($case) {
        case 'lower': return mb_strtolower($s);
        case 'upper': return mb_strtoupper($s);
        case 'first': return preg_replace_callback('/\p{L}/u', fn($m) => mb_strtoupper($m[0]), $s, 1);
    }
    return $s;
}

/** An option's printed text with its {m|f} gender pairs resolved (both forms "m/f" while the gender is unknown). */
function render_option_text(array $opt, string $gender): string {
    $t = (string)($opt['text'] ?? ($opt['label'] ?? ''));
    return preg_replace_callback('/(?<!\\\\)\{([^{}|]*)\|([^{}]*)\}/u', fn($m) => $gender === 'M' ? $m[1] : ($gender === 'F' ? $m[2] : $m[1] . '/' . $m[2]), $t);
}

/** The chosen options' texts, in the order of the options (unknown ids are left out). */
function render_choice_items(array $field, $raw, string $gender): array {
    $ids = is_array($raw) ? array_map('strval', $raw) : (((string)$raw) === '' ? [] : [(string)$raw]);
    $out = [];
    foreach (($field['options'] ?? []) as $o) if (is_array($o) && in_array((string)($o['id'] ?? ''), $ids, true)) $out[] = render_option_text($o, $gender);
    return $out;
}

/** Items joined: a, b και c. */
function render_join(array $items, string $sep, string $last): string {
    if (count($items) < 2) return implode('', $items);
    return implode($sep, array_slice($items, 0, -1)) . $last . end($items);
}

/** A field's value as plain text in its own (master) format, without before/after: what render_values() gives. */
function render_field_plain(array $field, $raw, string $gender, string $lang): string {
    $ft = $field['type'] ?? 'text';
    $f = render_field_fmt($field, [], null, $lang);
    if ($ft === 'radio' || $ft === 'checkbox') return render_apply_case(render_join(render_choice_items($field, $raw, $gender), $f['sep'], $f['last']), $f['case']);
    $v = trim(is_array($raw) ? '' : (string)$raw);
    if ($v === '' || $ft === 'date' || empty($field['format'])) return $v;   // a date stays ISO here (formatted where it prints)
    return render_apply_case($v, $f['case']);
}

/** The raw input of every field (a choice field: its option id(s)), and the document date as ISO under 'date'. */
function render_raw_values(array $type, array $inputs): array {
    $r = ['date' => (string)($inputs['settings']['date'] ?? '')];
    foreach (($type['fields'] ?? []) as $id => $f) $r[$id] = $inputs['fields'][$id] ?? ($f['default'] ?? '');
    return $r;
}

/**
 * One @token with a format (a field with a `format`, a choice field, or a usage override): LaTeX, and the issues.
 * Plain fields with no format never come here, so the documents made before formats existed print byte for byte the same.
 */
function render_token_formatted(string $name, array $usage, array &$ctx): string {
    $field = $ctx['fields'][$name] ?? [];
    $ft = $field['type'] ?? ($name === 'date' ? 'date' : 'text');
    $f = render_field_fmt($field, $usage, $ctx['datefmt'] ?? null, $ctx['lang'] ?? 'gr');
    $gender = (string)($ctx['gender'] ?? '');
    $raw = array_key_exists($name, $ctx['raw'] ?? []) ? $ctx['raw'][$name] : ($ctx['values'][$name] ?? '');
    $items = null;
    if ($ft === 'radio' || $ft === 'checkbox') {
        // lower / upper per item; first = the first letter of the whole value (of each item in a list)
        $items = render_choice_items($field, $raw, $gender);
        if ($f['case'] !== 'first' || $f['style'] === 'list') $items = array_map(fn($x) => render_apply_case($x, $f['case']), $items);
        $empty = !$items;
    } else {
        $v = trim(is_array($raw) ? '' : (string)$raw);
        if ($ft === 'date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $v = render_format_date($v, $f['fmt']);
        elseif ($ft === 'date' && $name === 'date') $v = (string)($ctx['values']['date'] ?? '');
        $v = render_apply_case($v, $f['case']);
        $empty = $v === '';
    }
    if ($empty) {
        if (array_key_exists('empty', $f)) return tex_escape($f['empty']);
        $ctx['issues']['missing'][$name] = true; render_issue_at($ctx, "missing:$name");
        return tex_escape('[' . ($field['label'] ?? $name) . ']');
    }
    if ($items !== null && $f['style'] === 'list' && empty($ctx['inline_only'])) {
        // a bulleted list (a checkbox field written with style=list): before / after are lines around it
        $list = "\\begin{itemize}\n" . implode("\n", array_map(fn($x) => '  \\item ' . render_item_guard(tex_escape($x)) . tex_escape($x), $items)) . "\n\\end{itemize}";
        return ($f['before'] !== '' ? tex_escape($f['before']) : '') . "\n" . $list . "\n" . ($f['after'] !== '' ? tex_escape($f['after']) : '');
    }
    $text = $items !== null ? render_apply_case(render_join($items, $f['sep'], $f['last']), $f['case'] === 'first' ? 'first' : 'as-is') : $v;
    return tex_escape($f['before'] . $text . $f['after']);
}

/** Built-in tokens and field values for a document, as plain (unescaped) strings. */
function render_values(array $type, array $inputs): array {
    $p = $inputs['patient'] ?? [];
    $s = $inputs['settings'] ?? [];
    $v = [
        'patient' => trim((string)($p['name'] ?? '')),
        'age'     => trim((string)($p['age'] ?? '')),
        'amka'    => trim((string)($p['amka'] ?? '')),
        'clinic'  => (string)($s['clinic'] ?? ''),
        'date'    => render_format_date((string)($s['date'] ?? '')),
    ];
    foreach (($type['fields'] ?? []) as $id => $f) {
        $val = $inputs['fields'][$id] ?? ($f['default'] ?? '');
        $v[$id] = in_array($f['type'] ?? 'text', ['radio', 'checkbox'], true) || !empty($f['format'])
                ? render_field_plain($f, $val, (string)($p['gender'] ?? ''), $type['lang'] ?? 'gr')
                : trim(is_array($val) ? '' : (string)$val);
    }
    return $v;
}

/** Split markup into tokens. Returns [['t' => kind, ...], ...]. */
function render_tokenize(string $text): array {
    $re = '/(\\\\[\\\\*@{}|]|\\\\ |\{br\}|\{v:[^{}]*\}|\{[^{}|]*\|[^{}]*\}|(?<![\w@])@[a-z][a-z0-9_]*(?:\{[^{}]*=[^{}]*\})?|\*\*|\*|\n\n+|\n)/u';
    $parts = preg_split($re, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    $out = [];
    foreach ($parts as $x) {
        if ($x === '**') $out[] = ['t' => 'bold'];
        elseif ($x === '*') $out[] = ['t' => 'italic'];
        elseif ($x[0] === "\n") $out[] = ['t' => strlen($x) > 1 ? 'par' : 'nl'];
        elseif ($x === '\\ ') $out[] = ['t' => 'cspace'];
        elseif ($x === '{br}') $out[] = ['t' => 'br'];
        elseif (preg_match('/^\\\\([\\\\*@{}|])$/', $x, $m)) $out[] = ['t' => 'text', 'v' => $m[1]];
        elseif (preg_match('/^\{v:([^{}]*)\}$/', $x, $m)) $out[] = ['t' => 'level', 'v' => $m[1]];
        elseif (preg_match('/^\{([^{}|]*)\|([^{}]*)\}$/', $x, $m)) $out[] = ['t' => 'gender', 'm' => $m[1], 'f' => $m[2]];
        elseif ($x[0] === '@' && preg_match('/^@[a-z][a-z0-9_]*(?:\{[^{}]*=[^{}]*\})?$/', $x)) {   // a captured token, never text such as "@@h"
            // @name, or @name{key=value ...}: the field with a format of its own here (render_parse_fmt)
            $b = strpos($x, '{');
            $out[] = $b === false ? ['t' => 'token', 'v' => substr($x, 1)] : ['t' => 'token', 'v' => substr($x, 1, $b - 1), 'fmt' => substr($x, $b + 1, -1)];
        }
        else $out[] = ['t' => 'text', 'v' => $x];
    }
    return $out;
}

/**
 * Markup -> LaTeX. $ctx: values (token => string), gender (M|F|''), datefmt, fields (type fields),
 * and is filled with 'issues' (unknown tokens, missing values, unresolved gender).
 */
/**
 * Where an issue was found (plan §6.1): $ctx['src'] is the block (or free text, or table) being rendered; the issues get
 * ['src'][issue key][src] = true, and render_checks() passes the first one on as the check's `src` (the editor's Go to source).
 */
function render_issue_at(array &$ctx, string $key): void {
    if (!empty($ctx['src'])) $ctx['issues']['src'][$key][$ctx['src']] = true;
}

function render_markup(string $text, array &$ctx): string {
    $out = ''; $bold = false; $ital = false;
    foreach (render_tokenize($text) as $tk) {
        switch ($tk['t']) {
            case 'text':   $out .= tex_escape($tk['v']); break;
            case 'level':  $out .= '\\V{' . tex_escape($tk['v']) . '}'; break;
            case 'bold':   $out .= $bold ? '}' : '\\textbf{'; $bold = !$bold; break;
            case 'italic': $out .= $ital ? '}' : '\\textit{'; $ital = !$ital; break;
            case 'par':    $out .= "\n\n"; break;
            case 'nl':     $out .= ' '; break;                 // a single line break inside a paragraph is a space
            case 'br':     $out .= '\\newline '; break;
            case 'cspace': $out .= '\\ '; break;              // \\  = a normal space after a full stop ("Νο.\\ 108")
            case 'gender':
                $g = $ctx['gender'] ?? '';
                if ($g === 'M') $out .= tex_escape($tk['m']);
                elseif ($g === 'F') $out .= tex_escape($tk['f']);
                else {
                    $ctx['issues']['gender'] = true; render_issue_at($ctx, 'gender');
                    // the composer's Write view marks both forms (web/sentences.php); never in a PDF or the type editor's preview
                    $out .= render_trace($ctx, 'gender:', tex_escape($tk['m'] . '/' . $tk['f']), !empty($ctx['mark_gender']));
                }
                break;
            case 'token':
                $name = $tk['v'];
                if (!array_key_exists($name, $ctx['values'])) { $ctx['issues']['unknown'][$name] = true; render_issue_at($ctx, "unknown:$name"); $out .= tex_escape('@' . $name); break; }
                $ftype = $ctx['fields'][$name]['type'] ?? ($name === 'date' ? 'date' : 'text');
                $usage = [];
                if (isset($tk['fmt'])) {
                    [$usage, $ferr] = render_parse_fmt($tk['fmt']);
                    $ferr = array_merge($ferr, render_fmt_errors($usage, in_array($ftype, ['date', 'checkbox'], true) ? $ftype : 'text'));
                    if ($ferr) { $ctx['issues']['badfmt'][$name] = implode('; ', $ferr); render_issue_at($ctx, "badfmt:$name"); $usage = []; }
                }
                if ($usage || in_array($ftype, ['radio', 'checkbox'], true) || !empty($ctx['fields'][$name]['format'])) {
                    $out .= render_trace($ctx, 'field:' . $name, render_token_formatted($name, $usage, $ctx), isset($ctx['fields'][$name]));
                    break;
                }
                $val = $ctx['values'][$name];
                if ($ftype === 'date' && $val !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                    $val = render_format_date($val, $ctx['fields'][$name]['datefmt'] ?? ($ctx['datefmt'] ?? 'd/m/Y'));   // field > block > d/m/Y
                }
                $piece = $val === '' ? tex_escape('[' . ($ctx['fields'][$name]['label'] ?? $name) . ']') : tex_escape($val);
                if ($val === '') { $ctx['issues']['missing'][$name] = true; render_issue_at($ctx, "missing:$name"); }
                $out .= render_trace($ctx, 'field:' . $name, $piece, isset($ctx['fields'][$name]));
                break;
        }
    }
    if ($ital) $out .= '}';
    if ($bold) $out .= '}';
    return $out;
}

/** Is this block on in this document? (local choice > choice group > default) */
function render_block_on(array $section, array $block, array $inputs): bool {
    $id = $block['id'];
    if (isset($block['group'])) {
        $g = $block['group'];
        if (isset($inputs['groups']) && array_key_exists($g, $inputs['groups'])) return $inputs['groups'][$g] === $id;
        return !empty($block['default']);
    }
    if (isset($inputs['blocks'][$id]) && array_key_exists('on', $inputs['blocks'][$id])) return (bool)$inputs['blocks'][$id]['on'];
    return !empty($block['default']);
}

function render_section_on(array $section, array $inputs): bool {
    if (isset($inputs['sections'][$section['id']]['on'])) return (bool)$inputs['sections'][$section['id']]['on'];
    return !isset($section['optional']) || !$section['optional'] || !empty($section['default']);
}

/** The block's text for this document: the local edit if there is one. */
function render_block_text(array $block, array $inputs): string {
    $e = $inputs['blocks'][$block['id']]['text'] ?? null;
    return is_string($e) ? $e : (string)$block['text'];
}

/** The rows of a medtable section as \DrugEntry lines ('' when there are none). */
function render_medtable(array $section, array $inputs, array &$ctx): string {
    $rows = [];
    foreach (($inputs['meds'][$section['id']] ?? []) as $r) {
        if (trim((string)($r['name'] ?? '')) === '') continue;
        $cells = [];
        foreach (['name', 'dose', 'freq', 'days', 'notes'] as $k) {
            $c = $ctx; $c['datefmt'] = null; $c['src'] = 'section:' . $section['id']; $c['inline_only'] = true;   // a table cell: no list inside
            $cells[] = '{' . render_markup(trim((string)($r[$k] ?? '')), $c) . '}';
            $ctx['issues'] = $c['issues'] ?? [];
        }
        $rows[] = '\\DrugEntry' . implode('', $cells);
    }
    $title = isset($section['title_page']) && $rows ? "\\newpage\n\\begin{center}\n\\LARGE\\textbf{" . tex_escape($section['title_page']) . "}\n\\end{center}\n\\vspace{0.5cm}\n\n" : '';
    // the intro keeps the header and the first rows with it (kit \TitleKeep, PLAN: titles never end a page)
    $intro = $rows && isset($section['intro']) && $section['intro'] !== '' ? "\\TitleKeep[5]\n" . render_markup($section['intro'], $ctx) . "\n\n" : '';
    return $rows ? $title . $intro . "\\begin{MedTable}\n" . implode("\n", $rows) . "\n\\end{MedTable}\n" : '';
}

/**
 * The sections as the composer shows them: a `topics` section becomes one pseudo-section per topic (its own slot,
 * blocks and free text), so editing, suggestions and the pool work per topic.
 */
function render_expand_sections(array $type): array {
    $out = [];
    foreach ($type['sections'] as $sec) {
        if (($sec['layout'] ?? '') !== 'topics') { $out[] = $sec; continue; }
        foreach ($sec['topics'] as $i => $tp) {
            $out[] = ['id' => $tp['id'], 'slot' => $tp['slot'] ?? ($sec['slot'] ?? $sec['id']) . '.' . $tp['id'], 'heading' => $tp['title'], 'layout' => ($tp['style'] ?? 'itemize') === 'paragraph' ? 'paragraphs' : 'itemize',
                      'blocks' => $tp['blocks'] ?? [], 'topic_of' => $sec['id'], 'group_heading' => $i === 0 ? ($sec['heading'] ?? '') : ''];
        }
    }
    return $out;
}

/** An enumerated list of topics (the postop letters): \item \textbf{Title} + bullets or a paragraph. */
function render_topics(array $section, array $inputs, array &$ctx): string {
    $items = [];
    foreach (($section['topics'] ?? []) as $tp) {
        $parts = [];
        foreach (($tp['blocks'] ?? []) as $b) {
            if (!render_block_on($section, $b, $inputs)) continue;
            $raw = render_block_text($b, $inputs);
            $c = $ctx; $c['datefmt'] = $b['datefmt'] ?? null; $c['src'] = 'block:' . $b['id'];
            $tex = (($b['format'] ?? 'markup') === 'latex' && !isset($inputs['blocks'][$b['id']]['text'])) ? $raw : render_markup($raw, $c);
            $ctx['issues'] = $c['issues'] ?? [];
            if (trim($tex) !== '') $parts[] = [render_trace($ctx, 'block:' . $b['id'], $tex), !empty($b['item'])];
        }
        foreach (($inputs['extra'][$tp['id']] ?? []) as $x) {
            foreach (preg_split('/\n+/', trim((string)($x['text'] ?? ''))) as $line) {
                $c = $ctx; $c['src'] = 'extra:' . $tp['id']; $t = render_markup($line, $c); $ctx['issues'] = $c['issues'] ?? [];
                if (trim($t) !== '') $parts[] = [render_trace($ctx, 'extra:' . $tp['id'], $t), false];
            }
        }
        if (!$parts) continue;
        $head = "  \\TitleKeep\n" . '  \\item \\textbf{' . render_trace($ctx, 'topic:' . $tp['id'], tex_escape($tp['title'])) . '}';
        if (($tp['style'] ?? 'itemize') === 'paragraph') {
            // paragraphs; consecutive `item` blocks form a bullet list under the paragraph before them
            $out = []; $list = [];
            $flush = function () use (&$out, &$list) {
                // a paragraph that heads the list keeps lines of it (not the topic's first paragraph: the title keeps that)
                if ($list && count($out) > 1) $out[count($out) - 1] = "\\TitleKeep\n    " . $out[count($out) - 1];
                if ($list) $out[] = "\\begin{itemize}\n" . implode("\n", array_map(fn($p) => '        \\item ' . render_item_guard($p) . $p, $list)) . "\n    \\end{itemize}";
                $list = [];
            };
            foreach ($parts as [$t, $isItem]) { if ($isItem) { $list[] = $t; continue; } $flush(); $out[] = $t; }
            $flush();
            $items[] = $head . "\n\n    " . implode("\n\n    ", $out);
        } else {
            $items[] = $head . "\n    \\begin{itemize}\n" . implode("\n", array_map(fn($p) => '      \\item ' . render_item_guard($p[0]) . $p[0], $parts)) . "\n    \\end{itemize}";
        }
    }
    if (!$items) return '';
    $head = isset($section['heading']) && $section['heading'] !== '' ? '\\section*{' . render_trace($ctx, 'section:' . $section['id'], tex_escape($section['heading'])) . "}\n" : '';
    return $head . '\\begin{enumerate}' . (string)($section['list_options'] ?? '') . "\n" . (($section['list_preamble'] ?? '') === '\\setlength{\\parskip}{6pt}' ? "\\setlength{\\parskip}{6pt}\n" : '') . implode("\n", $items) . "\n\\end{enumerate}\n";
}

/**
 * A paragraph that ends with ":" introduces what follows (a list, the emergency box, more text): it never ends a page.
 * The kit's \TitleKeep moves it to the next page unless 3 lines fit after it, and \nopagebreak ties it to the next
 * thing (an unbreakable box moves together with it).
 */
function render_keep_title(string $tex): string {
    return preg_match('/:[\s}]*$/u', $tex) ? "\\TitleKeep\n" . $tex . "\n\\nopagebreak" : $tex;
}

/** "{}" when an \item's text starts with "[" (LaTeX would read it as the item's optional label), else "". */
function render_item_guard(string $tex): string {
    return str_starts_with(ltrim($tex), '[') ? '{}' : '';
}

/**
 * Trace mode (render_document's opts['trace'], used only by the type editor's HTML preview, never for a PDF): wrap a
 * piece in \MSsrc{kind:id}{...} so the preview knows which field, block, section or topic it came from. Raw LaTeX that
 * opens lists or environments is left unwrapped (a group around it would not survive the HTML conversion).
 */
function render_trace(array $ctx, string $src, string $tex, bool $when = true): string {
    if (empty($ctx['trace']) || !$when) return $tex;
    if (preg_match('/\\\\(?:item|begin|end)\b|(?<!\\\\)&/', $tex)) return $tex;
    return '\\MSsrc{' . $src . '}{' . $tex . '}';
}

/** One section as LaTeX; '' when off or empty. */
function render_section(array $section, array $inputs, array &$ctx): string {
    if (!render_section_on($section, $inputs)) return '';
    $layout = $section['layout'] ?? 'paragraphs';
    if ($layout === 'medtable') return render_medtable($section, $inputs, $ctx);
    if ($layout === 'topics') return render_topics($section, $inputs, $ctx);
    $items = [];   // [label|null, latex]
    $blocks = $section['blocks'] ?? [];
    foreach ($blocks as $b) {
        if (!render_block_on($section, $b, $inputs)) continue;
        $c = $ctx; $c['datefmt'] = $b['datefmt'] ?? null; $c['src'] = 'block:' . $b['id'];
        if ($layout === 'patient-info') $c['inline_only'] = true;   // an \Info{}{} value: no list inside
        $raw = render_block_text($b, $inputs);
        $tex = (($b['format'] ?? 'markup') === 'latex' && !isset($inputs['blocks'][$b['id']]['text']))
             ? $raw : render_markup($raw, $c);
        $ctx['issues'] = $c['issues'] ?? [];
        $cl = $ctx; $cl['src'] = 'block:' . $b['id']; $cl['inline_only'] = true;   // a label: no list inside
        $label = isset($b['label']) ? render_markup($b['label'], $cl) : null;
        $ctx['issues'] = $cl['issues'] ?? [];
        if (trim($tex) === '') continue;
        $tex = render_trace($ctx, 'block:' . $b['id'], $tex);
        if ($label !== null && $label !== '') $label = render_trace($ctx, 'block:' . $b['id'], $label);
        // an inline block continues the previous paragraph of this section (consecutive source lines in the kit)
        if (!empty($b['inline']) && $layout === 'paragraphs' && $items) { $items[count($items) - 1][1] .= ' ' . $tex; continue; }
        $items[] = [$label, $tex, $b];
    }
    $isList = in_array($layout, ['itemize', 'enumerate', 'urgentbox'], true);
    foreach (($inputs['extra'][$section['id']] ?? []) as $x) {
        // paragraphs: one block of text; lists: one item per line
        $texts = $isList ? preg_split('/\n+/', trim((string)($x['text'] ?? ''))) : [(string)($x['text'] ?? '')];
        foreach ($texts as $one) {
            $c = $ctx; $c['datefmt'] = null; $c['src'] = 'extra:' . $section['id'];
            $tex = render_markup($one, $c);
            $ctx['issues'] = $c['issues'] ?? [];
            if (trim($tex) !== '') $items[] = [null, render_trace($ctx, 'extra:' . $section['id'], $tex), null];
        }
    }
    if (($ctx['has_patient'] ?? true) === false && $layout === 'patient-info') return '';   // practice documents have no patient
    if (!$items && $layout !== 'patient-info') return '';   // the patient block always prints the name

 $cmd = ($section['heading_level'] ?? 'section') === 'subsection' ? 'subsection' : 'section';
    $star = !empty($section['numbered']) ? '' : '*';
    $head = isset($section['heading']) && $section['heading'] !== '' ? "\\$cmd$star{" . render_trace($ctx, 'section:' . $section['id'], tex_escape($section['heading'])) . "}\n" : '';
    switch ($layout) {
        case 'paragraphs':
            return $head . implode("\n\n", array_map('render_keep_title', array_column($items, 1))) . "\n";
        case 'itemize': case 'enumerate':
            // "\item [" would read the bracket as an option: guard it with {}
            // a block may carry a trusted `bullet` (LaTeX, from the kit import) replacing the list marker
            $lines = array_map(fn($i) => '  \\item' . (isset($i[2]['bullet']) ? '[' . $i[2]['bullet'] . ']' : '') . ' ' . render_item_guard($i[1]) . $i[1], $items);
            $opt = (string)($section['list_options'] ?? '');
            $intro = isset($section['intro']) && $section['intro'] !== '' ? "\\TitleKeep\n" . render_markup($section['intro'], $ctx) . "\n\n" : '';
            $pre = ($section['list_preamble'] ?? '') === '\\setlength{\\parskip}{6pt}' ? "\\setlength{\\parskip}{6pt}\n" : '';
            return $head . $intro . "\\begin{{$layout}}$opt\n" . $pre . implode("\n", $lines) . "\n\\end{{$layout}}\n";
        case 'description':
            // a "]" inside the label would end the optional argument: brace the label then
            $lines = array_map(fn($i) => '  \\item[' . (str_contains((string)$i[0], ']') ? '{' . $i[0] . '}' : ($i[0] ?? '')) . '] ' . render_item_guard($i[1]) . $i[1], $items);
            return $head . "\\begin{description}\n" . implode("\n", $lines) . "\n\\end{description}\n";
        case 'patient-info':
            $lines = array_map(fn($i) => '  \\Info{' . ($i[0] ?? '') . '}{' . $i[1] . '}', $items);
            return $head . "\\begin{PatientInfo}\n" . implode("\n", $lines) . "\n\\end{PatientInfo}\n";
        case 'urgentbox':
            // a block with a `label` (even "") is a heading line inside the box: \item[label], no bullet
            $lines = array_map(fn($i) => $i[0] !== null ? '  \\item[' . $i[0] . '] ' . $i[1] : '  \\item ' . render_item_guard($i[1]) . $i[1], $items);
            $opt = isset($section['heading']) && $section['heading'] !== '' ? '[' . render_trace($ctx, 'section:' . $section['id'], tex_escape($section['heading'])) . ']' : '';
            return "\\begin{UrgentBox}$opt\n" . implode("\n", $lines) . "\n\\end{UrgentBox}\n";
    }
    throw new InvalidArgumentException("unsupported layout $layout");
}

/** Problems of one field definition: its type, options (radio/checkbox), default, datefmt and format. */
function render_validate_field(string $fid, array $f): array {
    $e = [];
    $ft = $f['type'] ?? 'text';
    if (!in_array($ft, RENDER_FIELD_TYPES, true)) { $e[] = "field $fid: type must be one of " . implode(', ', RENDER_FIELD_TYPES); return $e; }
    if (isset($f['datefmt'])) {
        if (!is_string($f['datefmt']) || $f['datefmt'] === '') $e[] = "field $fid: datefmt must be a date format such as d/m/Y, or \"long\"";
        elseif ($ft !== 'date') $e[] = "field $fid: datefmt is only for date fields (type \"date\")";
    }
    if (isset($f['format'])) {
        if (!is_array($f['format']) || array_is_list($f['format']) && $f['format'] !== []) $e[] = "field $fid: format must be an object of options";
        else foreach (render_fmt_errors($f['format'], in_array($ft, ['date', 'checkbox'], true) ? $ft : 'text') as $why) $e[] = "field $fid: $why";
    }
    $choice = in_array($ft, ['radio', 'checkbox'], true);
    if (!$choice) {
        if (isset($f['options'])) $e[] = "field $fid: options are only for radio and checkbox fields";
        if (isset($f['default']) && !is_string($f['default'])) $e[] = "field $fid: the default must be text";
        return $e;
    }
    $opts = $f['options'] ?? null;
    if (!is_array($opts) || !$opts || !array_is_list($opts)) { $e[] = "field $fid: a $ft field needs a list of options"; return $e; }
    $ids = [];
    foreach ($opts as $i => $o) {
        $n = $i + 1;
        if (!is_array($o) || !is_string($o['id'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9_]*$/', $o['id'])) { $e[] = "field $fid: option $n needs an id of a-z, 0-9 and _"; continue; }
        if (isset($ids[$o['id']])) $e[] = "field $fid: option id {$o['id']} is used twice";
        $ids[$o['id']] = 1;
        if (!is_string($o['label'] ?? null) || trim($o['label']) === '') $e[] = "field $fid: option {$o['id']} needs a label";
        if (isset($o['text']) && !is_string($o['text'])) $e[] = "field $fid: option {$o['id']}: text must be text";
        if (preg_match('/(?<![\\\\\w@])@[a-z]/u', (string)($o['text'] ?? $o['label'] ?? ''))) $e[] = "field $fid: option {$o['id']}: an option's text cannot hold @fields";
    }
    if (array_key_exists('default', $f)) {
        $d = $f['default'];
        if ($ft === 'radio' && !(is_string($d) && ($d === '' || isset($ids[$d])))) $e[] = "field $fid: the default must be one of the option ids";
        if ($ft === 'checkbox' && !(is_array($d) && array_is_list($d) && !array_filter($d, fn($x) => !is_string($x) || !isset($ids[$x])))) $e[] = "field $fid: the default must be a list of option ids";
    }
    return $e;
}

/** Validate a type definition; returns a list of problems (empty = fine). */
/** Must a document of this type name a patient? (has_patient: true/absent = yes; false = no patient; "optional" = may.) */
function render_patient_required(array $type): bool {
    return ($type['has_patient'] ?? true) === true;
}

function render_validate_type(array $t): array {
    $e = [];
    if (!in_array($t['has_patient'] ?? true, [true, false, 'optional'], true)) $e[] = 'has_patient must be true, false or "optional"';
    foreach (['name', 'lang', 'sections'] as $k) if (!isset($t[$k])) $e[] = "missing $k";
    if (!in_array($t['lang'] ?? '', ['gr', 'en'], true)) $e[] = 'lang must be gr or en';
    $seenS = []; $seenB = [];
    foreach (['titles', 'closings'] as $k) if (isset($t[$k]) && (!is_array($t[$k]) || array_filter($t[$k], fn($x) => !is_string($x)))) $e[] = "$k must be a list of strings";
    foreach (($t['fields'] ?? []) as $fid => $f) {
        $e = array_merge($e, render_validate_field((string)$fid, is_array($f) ? $f : []));
    }
    foreach (($t['sections'] ?? []) as $s) {
        if (empty($s['id'])) { $e[] = 'section without id'; continue; }
        if (isset($seenS[$s['id']])) $e[] = "duplicate section {$s['id']}";
        $seenS[$s['id']] = 1;
        if (!in_array($s['layout'] ?? 'paragraphs', RENDER_LAYOUTS, true)) $e[] = "section {$s['id']}: bad layout";
        if (!in_array($s['heading_level'] ?? 'section', ['section', 'subsection'], true)) $e[] = "section {$s['id']}: bad heading_level";
        if (isset($s['use']) && empty($s['blocks'])) $e[] = "section {$s['id']}: shared component {$s['use']} not resolved";
        if (($s['layout'] ?? '') === 'medtable' && isset($s['library']) && empty($s['drugs'])) $e[] = "section {$s['id']}: library {$s['library']} not resolved";
        $groupOn = [];
        $allBlocks = $s['blocks'] ?? [];
        foreach (($s['topics'] ?? []) as $tp) foreach (($tp['blocks'] ?? []) as $tb) $allBlocks[] = $tb;
        foreach ($allBlocks as $b) {
            if (empty($b['id']) || !isset($b['text'])) { $e[] = "section {$s['id']}: block without id/text"; continue; }
            if (isset($seenB[$b['id']])) $e[] = "duplicate block {$b['id']}";
            $seenB[$b['id']] = 1;
            if (isset($b['group']) && !empty($b['default'])) $groupOn[$b['group']] = ($groupOn[$b['group']] ?? 0) + 1;
            foreach (array_merge(render_tokenize($b['text']), isset($b['label']) && is_string($b['label']) ? render_tokenize($b['label']) : []) as $tk) {
                if ($tk['t'] !== 'token') continue;
                if (!in_array($tk['v'], RENDER_BUILTINS, true) && !isset($t['fields'][$tk['v']])) { $e[] = "block {$b['id']}: unknown token @{$tk['v']}"; continue; }
                if (!isset($tk['fmt'])) continue;
                $ft = $t['fields'][$tk['v']]['type'] ?? ($tk['v'] === 'date' ? 'date' : 'text');
                [$o, $pe] = render_parse_fmt($tk['fmt']);
                foreach (array_merge($pe, render_fmt_errors($o, in_array($ft, ['date', 'checkbox'], true) ? $ft : 'text')) as $why) $e[] = "block {$b['id']}: @{$tk['v']}{…}: $why";
            }
        }
        foreach ($groupOn as $g => $n) if ($n > 1) $e[] = "section {$s['id']}: choice group $g has $n defaults";
    }
    return $e;
}

/**
 * Checks shown in the preview (PLAN.md §7.3): returns [['level' => error|warn, 'msg' => ...]].
 * Issuing is blocked while any error remains (M3).
 */
function render_checks(array $type, array $inputs, array $issues): array {
    $c = [];
    $p = $inputs['patient'] ?? [];
    if (render_patient_required($type) && trim((string)($p['name'] ?? '')) === '') $c[] = ['level' => 'error', 'msg' => 'Patient name is empty'];
    $at = fn(string $k, ?string $else = null) => array_key_first($issues['src'][$k] ?? []) ?? $else;   // where it was found (§6.1)
    foreach (array_keys($issues['missing'] ?? []) as $n) {
        $c[] = ['level' => 'error', 'msg' => 'Missing value: ' . ($type['fields'][$n]['label'] ?? $n), 'src' => isset($type['fields'][$n]) ? "field:$n" : $at("missing:$n")];
    }
    foreach (array_keys($issues['unknown'] ?? []) as $n) $c[] = ['level' => 'error', 'msg' => "Unknown token @$n", 'src' => $at("unknown:$n")];
    foreach (($issues['badfmt'] ?? []) as $n => $why) $c[] = ['level' => 'error', 'msg' => "Format of @$n: $why", 'src' => $at("badfmt:$n")];
    if (!empty($issues['gender'])) $c[] = ['level' => 'error', 'msg' => 'The patient\'s gender is needed for the Greek text', 'src' => $at('gender')];
    if (empty($inputs['settings']['date'])) $c[] = ['level' => 'error', 'msg' => 'Document date is empty'];
    if (!in_array($inputs['settings']['clinic'] ?? '', RENDER_CLINICS, true)) $c[] = ['level' => 'error', 'msg' => 'Clinic is not set'];
    return $c;
}

/** The line a preview's .tex carries so the QR code is drawn as an empty frame (never in a final copy). */
const RENDER_QR_PLACEHOLDER = '\\AtBeginDocument{\\qrset{draft}}';

/**
 * The complete .tex for a document.
 * @param array $opts preview => bool (draft mark; the QR code drawn as an empty frame), trace => bool (HTML preview only)
 * @return array [tex, issues]
 */
function render_document(array $type, array $inputs, array $opts = []): array {
    $s = $inputs['settings'] ?? [];
    $p = $inputs['patient'] ?? [];
    $lang = $type['lang'] ?? 'gr';
    $ctx = ['values' => render_values($type, $inputs), 'raw' => render_raw_values($type, $inputs), 'lang' => $lang, 'gender' => (string)($p['gender'] ?? ''),
            'fields' => $type['fields'] ?? [], 'issues' => [], 'has_patient' => ($type['has_patient'] ?? true) !== false,
            'trace' => !empty($opts['trace'])];

    $body = [];
    foreach ($type['sections'] as $sec) {
        $t = render_section($sec, $inputs, $ctx);
        if ($t !== '') $body[] = $t;
    }

    $paper = $s['paper'] ?? ($type['paper'] ?? 'a4');
    $date = (string)($s['date'] ?? '');
    $code = !empty($opts['preview']) ? 'PREVIEW' : (string)($s['code'] ?? '');
    $prefix = ['M' => $lang === 'gr' ? 'Ο' : 'Mr', 'F' => $lang === 'gr' ? 'Η' : 'Ms'][$p['gender'] ?? ''] ?? '';
    $pc = fn(string $n, string $v) => '\\providecommand\\' . $n . '{' . $v . "}\n";

    $tex  = '\\documentclass[10pt,' . ($lang === 'gr' ? 'greek' : 'british') . "]{article}\n";
    $tex .= "\\usepackage[useregional]{datetime2}\n";
    $tex .= $pc('DocLang', $lang) . $pc('Clinic', (string)($s['clinic'] ?? ''));
    $tex .= $pc('DocCode', tex_escape($code));
    if (!empty($opts['preview'])) {
        $tex .= $pc('DocDraft', 'yes');
        // Previews draw an empty frame of the QR's size instead of computing the code in TeX (the main cost of a preview):
        // the qrcode package's own draft mode, set once the kit has loaded the package. The final copy (no 'preview') keeps
        // the real QR, byte-identical to the kit build. Guarded by tests/static/render_test.php and issue.php.
        $tex .= RENDER_QR_PLACEHOLDER . "\n";
    }
    if ($paper !== 'a4') $tex .= $pc('DocPaper', $paper);
    if ($prefix !== '') $tex .= $pc('PatientPrefix', $prefix);
    $tex .= $pc('PatientName', tex_escape((string)($p['name'] ?? '')));
    $tex .= $pc('PatientAge', tex_escape((string)($p['age'] ?? '')));
    $tex .= $pc('PatientAMKA', tex_escape((string)($p['amka'] ?? '')));   // always defined: imported LaTeX blocks may use it
    $tex .= $pc('DocDate', render_format_date($date) !== '' ? '\\DTMdate{' . $date . '}' : '');
    $tex .= $pc('DocTitle', tex_escape((string)($s['title'] ?? ($type['title'] ?? ''))));
    $tex .= $pc('DocClosing', tex_escape((string)($s['closing'] ?? ($type['closing'] ?? ''))));
    $tex .= $pc('DocStamp', ($s['stamp'] ?? ($type['stamp'] ?? 'no')) === 'yes' ? 'yes' : 'no');
    if (in_array($s['page_numbers'] ?? ($type['page_numbers'] ?? ''), ['all', 'yes', 'no'], true)) $tex .= $pc('DocPageNumbers', $s['page_numbers'] ?? $type['page_numbers']);
    if (!empty($type['recipient'])) $tex .= $pc('Recipient', tex_escape((string)($s['recipient'] ?? '')));
    if (!empty($s['revision'])) $tex .= $pc('DocRevision', tex_escape((string)$s['revision']));
    // letterheads before B6 have no \TitleKeep (titles kept with their text): there it does nothing
    $tex .= "\\input{evrtemplate}\n\\ifdefined\\TitleKeep\\else\\newcommand\\TitleKeep[1][]{}\\fi\n\n\\begin{document}\n\n" . implode("\n", $body) . "\n\\end{document}\n";
    return [$tex, $ctx['issues']];
}
