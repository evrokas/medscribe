// The field list's matcher and query rule (web/js/field_complete.js), with node.
const F = require('../../web/js/field_complete.js');
let fail = 0;
const eq = (got, want, l) => { if (JSON.stringify(got) !== JSON.stringify(want)) { fail++; console.log('FAIL  ' + l + ': ' + JSON.stringify(got)); } };
const items = [{key: 'op_date', label: 'Ημερομηνία χειρουργείου'}, {key: 'proc', label: 'Επέμβαση'}, {key: 'side', label: 'Πλευρά'},
               {key: 'patient', label: 'Patient name'}, {key: 'date', label: 'Document date'}, {key: 'dose', label: 'Δόση'}];
const keys = q => F.match(items, q).map(i => i.key);
eq(keys(''), ['op_date', 'proc', 'side', 'patient', 'date', 'dose'], 'no letters: all, in order');
eq(keys('ημερ'), ['op_date'], 'Greek label, no accents typed');
eq(keys('ΗΜΈΡ'), ['op_date'], 'case and accents ignored');
eq(keys('d'), ['date', 'dose', 'op_date', 'side'], 'key prefix first, then inside a key');
eq(keys('nam'), ['patient'], 'a word of the label');
eq(keys('χειρ'), ['op_date'], 'a later word of the label');
eq(keys('zz'), [], 'nothing');
eq(keys('πλευρα'), ['side'], 'final letters without tonos');
eq(F.queryAt('see @op'), {start: 4, q: 'op', at: true}, 'after @');
eq(F.queryAt('see @'), {start: 4, q: '', at: true}, 'just @');
eq(F.queryAt('see ημε'), {start: 4, q: 'ημε', at: false}, 'a word without @');
eq(F.queryAt('see '), {start: 4, q: '', at: false}, 'after a space');
eq(F.queryAt('mail a@b'), {start: 8, q: '', at: false}, 'an email address is not a field');
eq(F.queryAt(''), {start: 0, q: '', at: false}, 'empty');
eq(F.fold('Ημερομηνία Ϊ ς'), 'ημερομηνια ι σ', 'fold');
if (fail) { console.log(fail + ' field list test(s) failed'); process.exit(1); }
