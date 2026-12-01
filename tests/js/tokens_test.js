// The editors' token rule (type_tree.js anyTokenRe, the chips' split/join) and format parser (type_chips.js parseFmt)
// against tests/fixtures/tokens.json, the file the engine is tested with too (tests/static/tokens_test.php).
const path = require('path');
const T = require(path.join(__dirname, '../../web/js/type_tree.js'));
const C = require(path.join(__dirname, '../../web/js/type_chips.js'));
const fx = require(path.join(__dirname, '../fixtures/tokens.json'));
let fail = 0, n = 0;
const eq = (got, want, l) => { n++; if (JSON.stringify(got) !== JSON.stringify(want)) { fail++; console.log('FAIL  ' + l + ': ' + JSON.stringify(got)); } };
fx.tokens.forEach(c => {
  const re = T.anyTokenRe(), got = []; let m;
  while ((m = re.exec(c.text))) got.push([m[1], m[2] ? m[2].slice(1, -1) : '']);
  eq(got, c.want, 'tokens of ' + c.text);
  // the chips keep the override: split -> join gives the text back, and each chip has its format
  const known = {}; c.want.forEach(w => { known[w[0]] = w[0]; });
  const segs = C.split(c.text, known);
  eq(C.join(segs), c.text, 'chips round trip of ' + c.text);
  eq(segs.filter(s => s.t === 'chip').map(s => [s.id, s.fmt ? s.fmt.slice(1, -1) : '']), c.want, 'chip formats of ' + c.text);
});
fx.formats.forEach(c => {
  const r = C.parseFmt(c.fmt);
  if (c.ok) eq([r.opts, r.err], [c.opts, ''], 'format ' + c.fmt); else eq(!!r.err, true, 'format error ' + c.fmt);
});
// writing a format back: quoted values; none -> ''; a " cannot be written
eq(C.fmtText({sep: ', ', last: ' και '}), '{sep=", " last=" και "}', 'fmtText');
eq(C.fmtText({}), '', 'fmtText empty');
eq(C.fmtText({sep: 'a"b'}), null, 'fmtText refuses a quote');
eq(C.parseFmt(C.fmtText({before: '(', after: ')', empty: ''}).slice(1, -1)).opts, {before: '(', after: ')', empty: ''}, 'fmtText -> parseFmt');
eq(C.fmtKeysFor('checkbox').sort(), ['after', 'before', 'case', 'empty', 'last', 'sep', 'style'], 'keys for checkbox');
eq(C.fmtKeysFor('date').indexOf('fmt') >= 0 && C.fmtKeysFor('text').indexOf('fmt') < 0, true, 'fmt only for dates');
if (fail) { console.log(fail + ' of ' + n + ' editor token checks failed'); process.exit(1); }
