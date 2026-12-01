/*
 * The patient's age, kept in step with the date of birth (hidden patient[dob], from ZPMS), the AMKA and the
 * document date: the same rules as web/patient.php (patient_age_auto(): the date of birth wins, else the AMKA's
 * DDMMYY when its Luhn check digit is right; an age over 120 is not believed).
 *
 * Bound to every form that has patient[age] (new document, composer, classic composer). The age box is filled
 * only while it is empty or still holds the value this script put there: an age typed by hand stays.
 * Loaded on every page (settings.info.yaml foot_script); MSPatientAge is exported for tests.
 */
(function () {
  'use strict';
  function ageAt(dob, at) {
    var a = /^(\d{4})-(\d{2})-(\d{2})$/.exec(dob || ''), b = /^(\d{4})-(\d{2})-(\d{2})$/.exec(at || '');
    if (!a || !b) return null;
    var y = +a[1], m = +a[2], d = +a[3], t = new Date(Date.UTC(y, m - 1, d));
    if (t.getUTCFullYear() !== y || t.getUTCMonth() !== m - 1 || t.getUTCDate() !== d) return null;
    var age = +b[1] - y - ((+b[2] < m || (+b[2] === m && +b[3] < d)) ? 1 : 0);
    return (dob > at) ? null : age;
  }
  function amkaValid(s) {
    if (!/^\d{11}$/.test(s || '')) return false;
    var sum = 0, r = s.split('').reverse();
    for (var i = 0; i < 11; i++) { var x = +r[i]; if (i % 2) { x *= 2; if (x > 9) x -= 9; } sum += x; }
    return sum % 10 === 0;
  }
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function dobFromAmka(amka, at) {
    if (!amkaValid(amka) || !at) return null;
    var d = +amka.slice(0, 2), m = +amka.slice(2, 4), y = +amka.slice(4, 6), cs = [2000 + y, 1900 + y];
    for (var i = 0; i < cs.length; i++) {
      var iso = cs[i] + '-' + pad(m) + '-' + pad(d), age = ageAt(iso, at);
      if (age !== null) return age <= 120 ? iso : null;
    }
    return null;
  }
  function auto(dob, amka, at) {
    var a = ageAt(dob, at);
    if (a !== null && a <= 120) return [String(a), 'dob'];
    var f = dobFromAmka(amka, at);
    if (f) return [String(ageAt(f, at)), 'amka'];
    return ['', ''];
  }
  var api = {ageAt: ageAt, amkaValid: amkaValid, dobFromAmka: dobFromAmka, auto: auto};
  if (typeof module !== 'undefined') module.exports = api;
  if (typeof window === 'undefined') return;
  window.MSPatientAge = api;

  var HINTS = {dob: 'from the date of birth', amka: 'from the AMKA'};
  function today() { var n = new Date(); return n.getFullYear() + '-' + pad(n.getMonth() + 1) + '-' + pad(n.getDate()); }
  function bind(form) {
    var age = form.elements['patient[age]'];
    if (!age || age.dataset.ageBound) return;
    age.dataset.ageBound = '1';
    var get = function (n) { var e = form.elements[n]; return e ? String(e.value || '').trim() : ''; };
    var date = function () { return get('settings[date]') || get('date') || today(); };
    var hint = document.createElement('span');
    hint.className = 'ms-sub ms-age-from';
    age.insertAdjacentElement('afterend', hint);
    // the value this script would have put there for the current inputs: an age equal to it is "automatic"
    age.dataset.auto = auto(get('patient[dob]'), get('patient[amka]').replace(/\D/g, ''), date())[0];
    function update(first) {
      var r = auto(get('patient[dob]'), get('patient[amka]').replace(/\D/g, ''), date()), cur = age.value.trim();
      // on opening a page nothing is changed (a stored document stays as saved); only a change of the inputs fills
      var wasAuto = first !== true && (cur === '' || cur === age.dataset.auto);
      if (wasAuto && r[0] !== cur) {
        age.value = r[0];
        age.dispatchEvent(new Event('input', {bubbles: true}));
        age.dispatchEvent(new Event('change', {bubbles: true}));
      }
      age.dataset.auto = r[0];
      hint.textContent = (age.value.trim() !== '' && age.value.trim() === r[0] && r[1]) ? HINTS[r[1]] : '';
    }
    form.addEventListener('input', function (e) { var n = e.target && e.target.name; if (n === 'patient[amka]' || n === 'settings[date]' || n === 'date') update(); });
    form.addEventListener('change', function (e) { var n = e.target && e.target.name; if (n === 'patient[amka]' || n === 'patient[dob]' || n === 'settings[date]' || n === 'date') update(); });
    form.addEventListener('ms-patient-filled', update);   // the new-document page filled the patient from ZPMS
    age.addEventListener('input', function (e) { if (e.isTrusted) hint.textContent = ''; });
    update(true);
  }
  function all() { [].forEach.call(document.forms, bind); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', all); else all();
})();
