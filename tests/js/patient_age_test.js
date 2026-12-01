// web/js/patient_age.js must give the same age as web/patient.php (patient_age_auto()) for the same inputs.
// The PHP side writes its answers for every case (tests/static/patient_age_js_test.php passes them as JSON).
const A = require('../../web/js/patient_age.js');
const cases = JSON.parse(process.argv[2]);
let fail = 0;
cases.forEach(c => {
  const got = A.auto(c.dob, c.amka, c.at);
  if (got[0] !== c.want[0] || got[1] !== c.want[1]) { fail++; console.log('FAIL  ' + JSON.stringify(c) + ' got ' + JSON.stringify(got)); }
});
if (fail) { console.log(fail + ' of ' + cases.length + ' age cases differ between PHP and JS'); process.exit(1); }
