# Patient prefill, type upgrades, choice fields, field formats, field completion: plan

**Status (2026-11-11):** P1, P4, P5 and P6 built; **P2 and P3 not to be built** (the doctor's decision, 2026-11-11). See
"Decisions" and "Built" at the end. **Scope:** the new-document page, the composer, the type editor
and the engine (`web/render.php`). Read `docs/plans/type-editor-ui.md` and `docs/plans/composer-ui.md` first:
everything here follows their invariants (the form's textarea is the only source of truth in the type
editor; the composer's payload is checked by `bin/check_payload.php`; the PDF is the only preview).

The doctor's six requests (2026-11-11), in the order they will be built:

| # | Request | Phase |
|---|---------|-------|
| 1 | New document from ZPMS: fill the age (from ZPMS, else from the AMKA) and the gender | P1 |
| 5 | A new field that no text uses yet should still show and be fillable | P2 |
| 2 | A draft whose type has a newer version can be moved to that version | P3 |
| 6 | Ctrl-Space lists the fields, filtered by what is already typed | P4 |
| 3 | New field types: radio choice, checkbox choice | P5 |
| 4 | How a field prints (joining, case, …): a master format on the field, overrides where it is used | P6 |

P5 and P6 are one feature in two steps: P5 must already store values in a shape P6 can format.

---

## P1. Age and gender on a new document (request 1)

### What happens today (checked 2026-11-11)

- ZPMS already sends `dob` and `gender` (`GET /api/v1/patients/{guid}`, live), and
  `patient_snapshot_from_zpms()` already computes the age at the document date.
- **The age box is left empty on purpose** when there is a date of birth (`document_new.zetem`: value `''`,
  placeholder "from date of birth"); the age is computed only when the draft is created. So it *looks*
  as if nothing came from ZPMS.
- **Gender:** the code fills it when ZPMS has it, but ZPMS has a gender for only **9 of 220 patients**
  (211 are NULL). That is a data gap in ZPMS, not a MedScribe bug.
- **AMKA:** 170 patients have a valid 11-digit AMKA; in 139 of them the first six digits equal the date of
  birth as DDMMYY. The AMKA is not used for anything today.
- **Bad dates in ZPMS:** 3 patients have a date of birth before 1901 (the earliest is `0196-05-07`), which
  `patient_age_at()` accepts and turns into an age of 1830.

### Changes

1. **Show the computed age** in the age box (editable), and recompute it when the document date changes,
   unless the user has typed an age of their own (then it stays).
2. **Age from the AMKA** when there is no usable date of birth: `patient_dob_from_amka()` in
   `web/patient.php` (pure, unit-tested) reads DDMMYY, picks the century that gives an age of 0–110 at the
   document date, and checks that the date exists. It is used for ZPMS patients without a date of birth
   **and for patients typed by hand** (age filled when the AMKA box loses focus, if the age box is empty).
   The box then shows a hint: "from the AMKA".
3. **Sanity check on the date of birth:** a date that gives an age over 120 or in the future is ignored (as
   if absent; the AMKA rule then applies), and logged with `error_log()` without the patient's name.
4. **Gender:** filled from ZPMS when ZPMS has it. When it does not, the radio stays empty and the existing
   gender check ("{Ο|Η} needs a gender") asks for it. *Not* guessed from the AMKA: the AMKA does not reliably
   encode gender. **Suggest to the doctor:** fill `pgender` in ZPMS (outside MedScribe).
5. The same rules apply in the composer's patient box (`?ui=classic` and the new one) when the date or the
   AMKA changes.

**Tests:** `tests/static/patient_test.php` (AMKA dates, centuries, 29 Feb, invalid days, ages > 120,
`0196-05-07`), `bin/check_m2.php` (a mock patient with no dob but an AMKA), `bin/check_payload.php`.

---

## P2. A field that no text uses yet (request 5)

### Why it "did not appear"

A field that no text prints has no chip in any sentence, and in the **Write view** (the default) the
Values list is folded ("3 of 5 filled ▾"). So an unused field is only inside that folded list; once a
sentence used it, its chip appeared in the text and it looked "normal". A second cause can look the same:
**a draft keeps the type version it was created with**, so a field added in a later version never shows
on older drafts (this is what P3 solves). Today: drafts 1 and 2 (`vevaiosi-mri`) are on v1 while v2 is
released.

*To confirm with the doctor:* which page and which document it was (to rule out the second cause).

### Changes

- **Composer, Write view:** fields that no *active* text uses are shown **open** under the sentences, as an
  "Other values" group (label, box), never folded away. Fields used in the text stay where they are (chips
  + the folded list). The payload does not change (same inputs, only placement).
- **Type editor:** adding a field is allowed with no use, as now; the "unused" marker becomes informational
  (grey, not amber) with the hint "shown on the form under Other values; prints nowhere until a text uses
  it". The lint in `types_lint()` stays a note, never a refusal.
- The type editor's Form preview shows the same group, so the doctor sees it before releasing.

---

## P3. Moving a draft to the type's newer version (request 2)

### Rules

- Offered only when the document is **draft** or **review** (no DocArc code yet) and a newer **released**
  version of its type exists. Not for `code_reserved` and later: the final PDF is built from the version
  the document has.
- Doctor and secretary may do it (both edit drafts); it takes the `busy_until` lock like a save.
- **In place, not a copy:** same document, same id, same patient. The old inputs and version are kept
  (`documents.upgraded_from` = the previous `typedef_version_id`, `documents.inputs_before_upgrade` JSON),
  so **"Undo the upgrade"** is possible until the next save, and the audit records `doc_type_upgraded`
  (from vN to vM; no patient data).
- The latest preview build is dropped (it no longer matches).

### What the user sees

A strip in the composer: "A newer version of this type exists (v8, 2026-11-07: *the change note*).
[What would change] [Use v8]". "What would change" opens a page built from `web/type_diff.php`
(the review page's diff, between the two versions) **plus this document's impact**:

- fields removed that have a value (the value is lost, shown);
- new required fields (empty, the check will ask);
- blocks the user edited locally whose type text changed (the local text is kept; shown side by side);
- blocks, choice groups, sections or topics that no longer exist (their choice or free text is shown and
  dropped; free text of a removed section is offered for copying);
- medication rows of a removed or renamed table;
- a field whose type changed (e.g. text → checkbox, P5): the old value is kept only if it is one of the
  new options.

### Engine

`render_migrate_inputs(array $old, array $new, array $inputs): array` → `[$inputs, $report]` in
`web/render.php` (pure, no DB), matched by id like `type_diff.php`. Case features stay on when the
feature still exists (their operations are re-applied on the new version through `render_feature_add()`),
otherwise they are removed with `render_feature_remove()` on the *old* version first.
Unit tests in `tests/static/render_test.php`, with every pair of consecutive released versions of every
type (a migration must never produce an input the new version rejects), plus `bin/check_web.php`
(strip shown, upgrade, undo, refused for `code_reserved`).

Schema: two columns in `web/classes/yaml/documents.yaml` (`upgraded_from` int null,
`inputs_before_upgrade` longtext null), applied with `fw/bin/update.sh`. No `post-update.sh` step.

---

## P4. Ctrl-Space: field completion (request 6)

- One small module, `web/js/field_complete.js`, used by **every place where block markup is typed**: the
  type editor's chip editor (`type_chips.js`, Content tab and Case rules), the JSON tab's text box, and the
  composer's sentence editor and free-text boxes (Write and Form views).
- **Ctrl-Space** (and **typing `@`**) opens a list under the caret: the type's fields and the built-ins
  (patient, age, AMKA, clinic, date), each as *label* + `@key` + type. The letters already typed before the
  caret (after an `@`, or the current word) filter the list, matching key **or** label, without accents and
  case (`Ημερ` finds «Ημερομηνία χειρουργείου»), prefix matches first.
- ↑/↓ move, Enter or Tab insert (a chip in the chip editor, `@key` in plain text; the typed letters are
  replaced), Esc closes, typing on keeps filtering. In the type editor the last item is "+ New field…" (the
  Fields tab's dialog, then inserted).
- macOS uses Ctrl-Space to switch input language; the `@` trigger covers that case.
- Tests: `bin/check_chips_dom.js` (Chromium): open, filter by Greek label, insert, the text round-trips byte
  for byte; `tests/js/` unit test for the matcher.

---

## P5. Radio and checkbox fields (request 3)

### Type definition

```json
"fields": {
  "symptoms": {
    "type": "checkbox",
    "label": "Συμπτώματα",
    "options": [
      {"id": "pain", "label": "Πόνος"},
      {"id": "numb", "label": "Μούδιασμα", "text": "αιμωδίες"},
      {"id": "weak", "label": "Αδυναμία"}
    ],
    "default": ["pain"]
  },
  "side": {"type": "radio", "label": "Πλευρά", "options": [{"id": "r", "label": "Δεξιά"}, {"id": "l", "label": "Αριστερή"}]}
}
```

- `label` is what the form shows; `text` (optional, block markup: `{Ο|Η}` works) is what prints, else the
  label. **Values are stored as option ids** (`"r"`, `["pain","weak"]`), so changing a label or the printed
  text never breaks a document, and the P3 migration can tell what still exists.
- **Typing the options quickly:** the Fields tab has an "Options" box that accepts one per line **or** a
  list separated by `;`, `|` or `·` (e.g. `Πόνος; Μούδιασμα; Αδυναμία`); ids are made from the labels
  (Greek transliterated) and stay fixed once made. Then each option can be edited, reordered, removed.
- Composer: radios / checkboxes in the Values (and the chip in the sentence opens them). Radio has a
  "none" choice unless `required`.
- Engine: `render_values()` resolves ids → printed texts; unknown ids (old documents) are dropped with a
  check message. Validation (`render_validate_type()`): unique option ids, non-empty labels, defaults
  among the options.
- Everything that knows field types follows: `types_sample_inputs()`, `doc_inputs_from_post()` (only known
  ids accepted), `sentences.php`, `type_diff.php` (option added/removed/relabelled), the content pool
  (values are not tokenized back for choice fields: exact-copy tokenizing works on free values only),
  `bin/export_types.php`, `bin/rename_fields.php`, case-rule `set` on a choice field (value must be an
  option id).

---

## P6. How a field prints: master format and overrides (request 4)

### Format options

| Option | For | Meaning | Default |
|---|---|---|---|
| `sep` | checkbox | between items | `", "` |
| `last` | checkbox | before the last item | same as `sep` (e.g. `" και "`) |
| `case` | all text | `as-is`, `lower`, `upper`, `first` (capital first letter) | `as-is` |
| `before` / `after` | all | printed around the value only when it is not empty | `""` |
| `empty` | all | printed when empty (instead of `[Label]` + the "missing" check) | — |
| `fmt` | date | the date format (today's `datefmt`) | `d/m/Y` |

A field holds its **master format** (`"format": {"sep": " · ", "last": " και "}`; the existing `datefmt`
stays valid and means `format.fmt`).

### Override where it is used

In block markup: **`@symptoms{sep=", " last=" ή "}`**, `@op_date{fmt=long}`, `@name{case=upper}`.
Checked 2026-11-11: no current type text has `@name{` right after a token, so the syntax is free.

**Precedence, one rule everywhere:** usage override > field master format (and the field's `datefmt`)
> block's `datefmt` > engine default. (Changed while building: the plan first put the block before the field,
but a field's `datefmt` already won over a block's, and documents must print byte for byte as before.)
Each option is resolved on its own (an override of `last` keeps the field's `sep`).

### Making it robust

- **One parser, two languages:** the token rule changes in `render_tokenize()` (PHP) and in
  `type_tree.js` (JS) together; a shared fixture file (`tests/fixtures/tokens.json`: text → tokens) is run by
  both test suites so they cannot drift.
- **Validated at save:** unknown option names, an option that does not fit the field type (`sep` on a
  date), a bad date pattern, an unclosed `{` → a refusal with "Go to source", like unknown fields today.
- **Renames carry the override:** `@old{…}` → `@new{…}` in the tree editor and `bin/rename_fields.php`.
- **Chips:** a chip with an override shows a small mark; its tooltip shows `@key{…}` and the result
  ("Πόνος, Μούδιασμα και Αδυναμία"). Right-click / the chip's menu: "Format here…" (a small form with the
  field's master values greyed as defaults; "Reset to the field's format" removes the override).
- The Fields tab: "Format" group with a live example from the sample values.
- `type_diff.php` reports master-format and override changes as their own items; the P3 migration needs
  nothing (formats live in the type, not the document).
- **G3 regression:** every existing type must render byte-identical PDFs before and after P6
  (`bin/check_m1.php`), since no current text uses the new syntax and the defaults equal today's output.

---

## Order, size and checks

| Phase | Size | Gate |
|---|---|---|
| P1 | small | patient tests, check_m2, payload test |
| P2 | small | payload test, screenshots of the Write view |
| P3 | medium | migration unit tests over all released versions, check_web |
| P4 | small–medium | chips DOM test |
| P5 | medium | render tests, payload test, check_m1 unchanged |
| P6 | medium–large | token fixture in PHP + JS, check_m1 byte-identical, chips round trip |

After each phase: `bin/run_tests.sh`, the user guides (`docs/composer.md`, `docs/type-editor.md`) and
`CLAUDE.md` updated, one commit per phase.

## Open questions for the doctor

1. **P2:** where did the new field not appear: the composer's Write view, or a draft made before the field
   was added?
2. **P3:** may the secretary move a draft to a new version, or only the doctor?
3. **P5:** should a checkbox field also be able to print as a bulleted list (one item per line) inside list
   sections, or only inline as text?
4. **P6:** is `@field{sep=", " last=" και "}` acceptable as the written form (the chip menu writes it for
   you), and should the default `last` for Greek types be `" και "` rather than `", "`?

---

## Decisions (the doctor, 2026-11-11)

- Build P1, P4, P5, P6. **Do not build P2 or P3.** Q1 skipped.
- Q2: yes (the secretary could move a draft to a new version; moot while P3 is not built).
- Q3: yes: a checkbox field can print as a bulleted list (`style=list`).
- Q4: yes: `@field{sep=", " last=" και "}` is the written form; the default `last` is `" και "` in Greek types
  (`" and "` in English ones).

## Built (2026-11-11)

- **P1:** `web/patient.php` (`patient_amka_valid()` Luhn, `patient_dob_from_amka()`, `patient_dob_plausible()`,
  `patient_age_auto()`; impossible ZPMS dates of birth dropped in `patient_clean_zpms_row()`), `web/js/patient_age.js`
  (same rules, on every page: any form with `patient[age]`; fills only an empty or still-automatic age, never on page
  load), the new-document page shows the computed age. Tests: `tests/static/patient_test.php`,
  `tests/static/patient_age_js_test.php` (PHP and JS give the same answer on 360 cases).
- **P4:** `web/js/field_complete.js` (matcher, query rule, list, `attachTextarea()`), used by the chip editor
  (`type_chips.js`), the JSON tab and the composer's free-text and sentence boxes. "+ New field…" in the list was not
  built. Tests: `tests/js/field_complete_test.js`, `bin/check_chips_dom.js`.
- **P5:** field types `radio` / `checkbox` with `options` (engine, validation, composer form, Write-view value box,
  type editor Fields tab with quick paste, sample inputs, case-rule `set` with a list, lint for unknown option ids,
  the pool leaves choice values alone).
- **P6:** `format` on a field, `@name{…}` overrides (`render_parse_fmt()`, `render_field_fmt()`,
  `render_token_formatted()`), the chip's "Format here" box, the Fields tab's Format group with an example. Shared
  fixture `tests/fixtures/tokens.json` (PHP: `tests/static/tokens_test.php`; JS: `tests/js/tokens_test.js`).
  Fields with no format and no override take the old code path, so existing documents print byte for byte the same
  (`bin/check_m1.php`).
- Found on the way: a text piece beginning with `@` that is not a token (e.g. `@@h`) was read as a token by
  `render_tokenize()`; fixed.
