# Spinal injury discharge letter (`exitirio-ssk`)

Status: **draft type**, imported 2026-11-30 as `typedef/exitirio-ssk` v1. Waiting for the doctor's review and release.

## Decided (the doctor, 2026-11-30)

- A separate document type, not a variant of an existing one.
- It is a **discharge letter for the patient**. There is no earlier report to copy from.
- **Grading:** every common scheme is offered, and the doctor keeps the ones that fit.
- **DocArc type:** the discharge letter type.
- **Language:** Greek first.

## Structure

The type is built on `enimerotiko` (Ενημερωτικό σημείωμα / εξιτήριο). Its sentences, placeholders and content-pool slots
are reused verbatim, so the doctor's past discharge texts are suggested here too.

| Part | Contents |
|---|---|
| Patient block (`\Info` rows, as the kit documents) | name, age, admission and discharge dates (on); injury date, mechanism, injury level (on); neurological level, AIS, Frankel, AO Spine type / N / M, TLICS, SLIC (off); surgery date, operation (off) |
| Ιστορικό | the enimerotiko opening (ΤΕΠ / first visit, a choice) + medical history |
| Κλινική εικόνα και απεικονιστικός έλεγχος | as enimerotiko |
| Πορεία, Παρούσα κατάσταση, Σχέδιο | free text with the enimerotiko hints |
| Transfer, medication (list or table), "attached" line | as enimerotiko |

Title options are Εξιτήριο (the default), Ενημερωτικό Σημείωμα and Ιατρική Έκθεση.

**Case chips:**

- **Χειρουργική αντιμετώπιση** turns on the surgery date and operation rows.
- **Κάκωση νωτιαίου μυελού** turns on the neurological level and AIS rows.

## Grading schemes offered

All are pick-one fields with the option printed in full, except where noted.

- **ASIA Impairment Scale (AIS):** A–E.
- **Frankel:** A–E.
- **AO Spine thoracolumbar morphology:** A0–A4, B1–B3, C. It also has the neurological modifier N0–N4 / NX and the case
  modifiers M1 / M2 (any number of these).
- **TLICS** (thoracolumbar) and **SLIC** (subaxial cervical): numbers, printed as "n/10".

The AO Spine *subaxial cervical* system (with its facet injury types) is not included. Add it if cervical injuries need
it. The printed short descriptions of the options were written by Claude from the standard definitions. **The doctor
checks or rewrites them** (clinical wording is the doctor's).

## Before release

1. Review the wording, especially the option descriptions, in the type editor (`/types/typedef/exitirio-ssk`).
2. Remove the grading schemes that are not wanted, and choose which rows start switched on.
3. Release it from the Review page.
4. Link it to DocArc's discharge letter type on `/types/links`.
5. Run `php bin/export_types.php exitirio-ssk` and commit `types/exitirio-ssk.json`.

Once it is released, add it to `bin/check_payload.php`'s run. That check only takes released types.
