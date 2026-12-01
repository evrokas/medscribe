/*
 * Field completion (docs/plans/fields-and-versions.md P4): Ctrl-Space, or typing "@", opens a list of the fields
 * (and built-ins) under the caret; the letters typed before the caret (after an "@", or the current word) filter it,
 * matching the key or the label, without accents or case ("ημερ" finds «Ημερομηνία χειρουργείου»), prefix matches
 * first. Up/Down move, Enter or Tab insert, Esc closes, typing on keeps filtering.
 *
 * Used by the chip editor (web/js/type_chips.js: Content tab, shared components, the composer's sentence editor) and
 * by plain text boxes (attachTextarea: the composer's free text, the type editor's JSON tab). The matcher is pure
 * (tested with node: tests/js/field_complete_test.js); everything else needs a DOM.
 */
(function () {
  'use strict';
  // accent- and case-free (Greek tonos and dialytika, Latin accents), final sigma as sigma
  function fold(s) { return String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/ς/g, 'σ'); }

  /** items [{key, label, hint?}], q (typed letters) -> the items to show, best first. */
  function match(items, q) {
    var f = fold(q), out = [];
    items.forEach(function (it, i) {
      var k = fold(it.key), words = fold(it.label).split(/[^\p{L}\p{N}_]+/u), l = fold(it.label), r = null;
      if (!f) r = 0;
      else if (k.indexOf(f) === 0) r = 0;
      else if (words.some(function (w) { return w && w.indexOf(f) === 0; })) r = 1;
      else if (k.indexOf(f) > 0 || l.indexOf(f) >= 0) r = 2;
      if (r !== null) out.push({it: it, r: r, i: i});
    });
    out.sort(function (a, b) { return a.r - b.r || a.i - b.i; });
    return out.map(function (x) { return x.it; });
  }

  /**
   * What the list replaces, from the text before the caret: {start, q, at} — start = where the replaced part begins,
   * q = the filter letters, at = whether it began with "@". null when the caret is right after something that cannot
   * start a field name (then Ctrl-Space opens the list with no filter and inserts at the caret).
   */
  function queryAt(before) {
    var m = /(?:^|[^\\\p{L}\p{N}_@])(@?)([\p{L}\p{N}_]*)$/u.exec(before);
    if (!m) return {start: before.length, q: '', at: false};
    return {start: before.length - m[1].length - m[2].length, q: m[2], at: m[1] === '@'};
  }

  var api = {fold: fold, match: match, queryAt: queryAt};
  if (typeof module !== 'undefined') module.exports = api;
  if (typeof window === 'undefined') return;
  window.MSFieldComplete = api;

  var open = null;   // the one open list: {menu, items, shown, sel, onPick, close}
  function closeAll() { if (open) open.close(); }

  /**
   * Show the list. o: {doc, rect (where the caret is), items, q, onPick(item), onClose()}. Returns the controller
   * {update(q), key(e) -> true when it used the key, close()}.
   */
  function menu(o) {
    closeAll();
    var doc = o.doc || document, ul = doc.createElement('ul');
    ul.className = 'ms-fc'; ul.setAttribute('role', 'listbox'); ul.setAttribute('aria-label', 'Fields');
    var c = {sel: 0, shown: []};
    function place() {
      var r = o.rect || {left: 0, bottom: 0, top: 0};
      ul.style.left = Math.max(4, Math.min(r.left, (doc.documentElement.clientWidth || 800) - 300)) + 'px';
      var below = r.bottom + 4, h = ul.offsetHeight || 0, vh = doc.documentElement.clientHeight || 800;
      ul.style.top = (below + h > vh && r.top - h - 4 > 0 ? r.top - h - 4 : below) + 'px';
    }
    function draw() {
      ul.textContent = '';
      if (!c.shown.length) { var n = doc.createElement('li'); n.className = 'ms-fc-none'; n.textContent = 'No field matches «' + c.q + '»'; ul.appendChild(n); return; }
      c.shown.forEach(function (it, i) {
        var li = doc.createElement('li'); li.setAttribute('role', 'option'); li.id = 'ms-fc-' + i;
        if (i === c.sel) { li.className = 'on'; li.setAttribute('aria-selected', 'true'); }
        var a = doc.createElement('span'); a.className = 'ms-fc-label'; a.textContent = it.label;
        var b = doc.createElement('code'); b.textContent = '@' + it.key;
        li.append(a, b);
        if (it.hint) { var h = doc.createElement('span'); h.className = 'ms-fc-hint'; h.textContent = it.hint; li.appendChild(h); }
        li.addEventListener('mousedown', function (e) { e.preventDefault(); pick(it); });
        ul.appendChild(li);
      });
      var on = ul.querySelector('li.on'); if (on && on.scrollIntoView) on.scrollIntoView({block: 'nearest'});
    }
    function pick(it) { c.close(); o.onPick(it); }
    c.update = function (q) { c.q = q; c.shown = match(o.items, q); c.sel = 0; draw(); place(); };
    c.key = function (e) {
      if (e.key === 'ArrowDown') { c.sel = Math.min(c.sel + 1, c.shown.length - 1); draw(); return true; }
      if (e.key === 'ArrowUp') { c.sel = Math.max(c.sel - 1, 0); draw(); return true; }
      if (e.key === 'Enter' || e.key === 'Tab') { if (c.shown[c.sel]) { pick(c.shown[c.sel]); return true; } c.close(); return false; }
      if (e.key === 'Escape') { c.close(); return true; }
      return false;
    };
    c.close = function () { if (open !== c) return; open = null; ul.remove(); doc.removeEventListener('mousedown', outside, true); if (o.onClose) o.onClose(); };
    function outside(e) { if (!ul.contains(e.target)) c.close(); }
    doc.body.appendChild(ul);
    doc.addEventListener('mousedown', outside, true);
    open = c;
    c.update(o.q || '');
    return c;
  }

  function isOpenKey(e) { return e.ctrlKey && !e.altKey && !e.metaKey && (e.key === ' ' || e.code === 'Space'); }

  /** The caret's place on screen in a textarea (a mirror element with the same text and font). */
  function caretRect(ta) {
    var doc = ta.ownerDocument, cs = doc.defaultView.getComputedStyle(ta), m = doc.createElement('div'), r = ta.getBoundingClientRect();
    ['fontFamily', 'fontSize', 'fontWeight', 'lineHeight', 'letterSpacing', 'paddingTop', 'paddingLeft', 'paddingRight', 'borderTopWidth', 'borderLeftWidth', 'boxSizing', 'width', 'tabSize']
      .forEach(function (k) { m.style[k] = cs[k]; });
    m.style.position = 'fixed'; m.style.visibility = 'hidden'; m.style.whiteSpace = 'pre-wrap'; m.style.wordWrap = 'break-word'; m.style.left = r.left + 'px'; m.style.top = r.top + 'px';
    m.textContent = ta.value.slice(0, ta.selectionStart);
    var s = doc.createElement('span'); s.textContent = '​'; m.appendChild(s);
    doc.body.appendChild(m);
    var sr = s.getBoundingClientRect(); m.remove();
    var top = sr.top - ta.scrollTop, h = parseFloat(cs.lineHeight) || 18;
    return {left: sr.left, top: top, bottom: top + h};
  }

  /**
   * A plain text box: Ctrl-Space or "@" opens the list; a pick writes "@key" in place of the typed letters.
   * items: an array, or a function returning one (read when the list opens, so new fields show).
   */
  function attachTextarea(ta, items) {
    if (!ta || ta.dataset.fcBound) return;
    ta.dataset.fcBound = '1';
    var c = null, start = 0;
    function list() { return typeof items === 'function' ? items() : items; }
    function show() {
      var q = queryAt(ta.value.slice(0, ta.selectionStart));
      start = q.start;
      c = menu({doc: ta.ownerDocument, rect: caretRect(ta), items: list(), q: q.q, onClose: function () { c = null; }, onPick: function (it) {
        var end = ta.selectionStart, ins = '@' + it.key;
        ta.value = ta.value.slice(0, start) + ins + ta.value.slice(end);
        ta.selectionStart = ta.selectionEnd = start + ins.length;
        ta.focus();
        ta.dispatchEvent(new Event('input', {bubbles: true}));
      }});
    }
    ta.addEventListener('keydown', function (e) {
      if (c && c.key(e)) { e.preventDefault(); e.stopPropagation(); return; }
      if (isOpenKey(e)) { e.preventDefault(); show(); }
    });
    ta.addEventListener('input', function (e) {
      if (c) {
        var q = queryAt(ta.value.slice(0, ta.selectionStart));
        if (q.start !== start || ta.selectionStart < start) c.close(); else c.update(q.q);
        return;
      }
      if (e.inputType === 'insertText' && e.data === '@') show();
    });
    ta.addEventListener('blur', function () { setTimeout(function () { if (c && ta.ownerDocument.activeElement !== ta) c.close(); }, 150); });
  }

  api.menu = menu; api.attachTextarea = attachTextarea; api.isOpenKey = isOpenKey; api.close = closeAll;
})();
