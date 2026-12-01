/*
 * The Fields tab of the type editor (docs/plans/type-editor-ui.md §4.4): the type's fields with their uses, a side editor,
 * and the rename dialog with a dry run. Renames go through type_tree.js's renameField (whole unescaped @tokens and the
 * case-rule operations), the same rule as bin/rename_fields.php.
 */
(function () {
  'use strict';
  var E = window.MSTypeEditor, T = window.MSTypeTree;
  if (!E || !T) return;
  var h = E.h, el = h.el, button = h.button, S = h.S, arr = h.arr;

  function fieldsObj(root) { var f = T.get(root, 'fields'); if (!f) { f = {t: 'o', e: []}; h.setKey(root, 'fields', f); } return f; }

  // where a field is used: [{where, text, src, block}] for texts, plus case-rule operations
  function usesOf(root, name) {
    var re = T.tokenRe(name), out = [], secs = T.sections(root);
    T.walk(root, function (n, path) {
      if (n.t !== 's') return;
      var m = n.v.match(re); if (!m) return;
      var where = path.join('/'), src = '', block = '';
      for (var i = path.length; i >= 1; i--) {
        var k = T.kindOf(path.slice(0, i));
        if (k === 'block') { var b = nodeAt(root, path.slice(0, i)); block = T.sval(b, 'id'); src = 'block:' + block; break; }
      }
      if (path[0] === 'sections') {
        var sec = secs[path[1]];
        where = h.sectionName(sec, root, E.sharedLabels()) + (block ? ' · ' + block : ' · ' + path.slice(2).join('/'));
      } else if (path[0] === 'features') where = 'Case rule «' + T.sval(nodeAt(root, path.slice(0, 2)), 'label') + '»';
      else where = path.join(' › ');
      out.push({where: where, text: n.v, n: m.length, src: src, block: block});
    });
    T.allOps(root).forEach(function (o) { if (T.sval(o, 'field') === name) out.push({where: 'Case rule: sets the field', text: 'value «' + T.sval(o, 'value') + '»', n: 1, src: '', block: ''}); });
    return out;
  }
  function nodeAt(root, path) { var n = root; path.forEach(function (k) { n = typeof k === 'number' ? n.e[k] : T.get(n, k); }); return n; }
  // the escaped or longer look-alikes a rename leaves alone
  function leftAlone(root, name) {
    var out = [], esc = new RegExp('\\\\@' + name + '(?![a-z0-9_])', 'g'), longer = new RegExp('(?<![\\\\\\p{L}\\p{N}_@])@' + name + '[a-z0-9_]+', 'gu');
    T.walk(root, function (n) { if (n.t !== 's') return; (n.v.match(esc) || []).forEach(function (x) { out.push(x); }); (n.v.match(longer) || []).forEach(function (x) { out.push(x); }); });
    return out;
  }

  var view = {
    sel: null,
    count: function (root) { var f = T.get(root, 'fields'); return f ? f.e.length : 0; },
    render: function (host, sel) {
      if (sel && sel.src) { var m = /^field:(.*)$/.exec(sel.src); if (m) this.sel = m[1]; }
      else if (!this.sel) this.sel = E.recall('field');
      var f = fieldsObj(E.root());
      if (this.sel && !T.get(f, this.sel)) this.sel = null;
      if (!this.sel && f.e.length) this.sel = f.e[0][0];
      host.textContent = '';
      var wrap = el('div', 'te-split te-fields');
      this.list = el('div', 'te-list'); this.props = el('div', 'te-props');
      wrap.appendChild(this.list); wrap.appendChild(this.props); host.appendChild(wrap);
      this.drawList(); this.drawProps();
    },
    select: function (k) { this.sel = k; E.remember('field', k); this.drawList(); this.drawProps(); },
    drawList: function () {
      var self = this, root = E.root(), f = fieldsObj(root), list = this.list;
      list.textContent = '';
      f.e.forEach(function (p, i) {
        var k = p[0], fd = p[1], uses = T.fieldUses(root, k);
        var row = el('div', 'te-item te-field' + (self.sel === k ? ' on' : '')); row.tabIndex = 0;
        var nm = el('span', 'te-name');
        nm.appendChild(el('span', '', T.sval(fd, 'label') || k));
        if (h.bval(fd, 'required')) nm.appendChild(el('span', 'te-req', 'required'));
        nm.appendChild(el('code', 'te-key', '@' + k));
        row.appendChild(nm);
        row.appendChild(el('span', 'te-meta', T.sval(fd, 'type') || 'text'));
        var u = el('span', 'te-uses' + (uses ? '' : ' te-unused'), uses ? 'used ' + uses + '×' : 'unused');
        u.title = uses ? '@' + k + ' in the texts and case-rule operations' : 'No text prints this field';
        row.appendChild(u);
        var tools = el('span', 'te-tools');
        tools.appendChild(button('↑', 'Move up (the order of the form)', function () { if (i > 0) { var x = f.e.splice(i, 1)[0]; f.e.splice(i - 1, 0, x); E.commit(); self.drawList(); } }));
        tools.appendChild(button('↓', 'Move down', function () { if (i < f.e.length - 1) { var x = f.e.splice(i, 1)[0]; f.e.splice(i + 1, 0, x); E.commit(); self.drawList(); } }));
        tools.appendChild(button('✕', 'Delete the field', function () {
          if (!confirm('Delete the field «' + (T.sval(fd, 'label') || k) + '» (@' + k + ')?' + (uses ? '\nIt is still used ' + uses + '×: those @' + k + ' would be unknown tokens and the save check refuses them.' : ''))) return;
          f.e.splice(i, 1); E.commit(); self.sel = null; self.render(self.list.parentNode.parentNode);
        }));
        row.appendChild(tools);
        row.addEventListener('click', function () { self.select(k); });
        row.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target === row) self.select(k); });
        list.appendChild(row);
      });
      if (!f.e.length) list.appendChild(el('p', 'muted', 'No fields yet. A field is a value the composer asks for and the texts print with @name.'));
      var add = el('div', 'te-addrow');
      add.appendChild(button('+ Add field', 'A new field (written @name in the texts)', function () { self.add(); }, 'te-add'));
      list.appendChild(add);
    },
    add: function () {
      var root = E.root(), f = fieldsObj(root);
      var k = (prompt('Key of the new field (a-z, 0-9 and _, starting with a letter; written @key in the texts):', '') || '').trim();
      if (!k) return;
      var bad = keyProblem(root, k, null); if (bad) { alert(bad); return; }
      f.e.push([k, {t: 'o', e: [['type', S('text')], ['label', S('')], ['placeholder', S('')]]}]);
      E.commit('Field @' + k + ' added'); this.select(k);
      var first = this.props.querySelector('.te-input:not(.te-ro)'); if (first) first.focus();
    },
    drawProps: function () {
      var self = this, root = E.root(), p = this.props; p.textContent = '';
      if (!this.sel) { p.appendChild(el('p', 'muted', 'Select a field.')); return; }
      var k = this.sel, fd = T.get(fieldsObj(root), k);
      p.appendChild(el('h3', '', T.sval(fd, 'label') || k));
      var after = function () { self.drawList(); };
      h.prop(p, fd, 'label', {label: 'Label', keep: true, hint: 'The name of the box on the input form; chips in the Content tab show it.'}, after);
      var kr = el('div', 'te-prop'); kr.appendChild(el('span', 'te-plabel', 'Key'));
      var ki = el('input', 'te-input te-ro'); ki.readOnly = true; ki.value = '@' + k; kr.appendChild(ki);
      kr.appendChild(button('Rename…', 'Rename the field: every @' + k + ' and case-rule operation follows', function () { renameDialog(k, function (nk) { self.sel = nk; E.remember('field', nk); self.drawList(); self.drawProps(); }); }));
      p.appendChild(kr);
      h.prop(p, fd, 'type', {label: 'Type', type: 'select', options: ['text', 'date', 'number', 'radio', 'checkbox'], keep: true,
        hint: 'radio = one of a list of options; checkbox = any number of them (printed joined, e.g. «α, β και γ»).'}, function () { retype(fd); E.commit(); self.drawList(); self.drawProps(); });
      if (T.sval(fd, 'type') === 'date') {
        var df = h.prop(p, fd, 'datefmt', {label: 'Date format', hint: 'How the date prints everywhere it is used (it wins over a block\'s format). Empty = the block\'s format, else d/m/Y. ' +
          T.DATEFMTS.map(function (d) { return d[0] + ' → ' + d[1]; }).join(', ') + '; or any PHP date() pattern.'});
        df.setAttribute('list', 'tt-datefmts');
      }
      var ft = T.sval(fd, 'type') || 'text', choice = ft === 'radio' || ft === 'checkbox';
      if (choice) optionsEditor(p, fd, ft, function () { self.drawProps(); });
      else {
        h.prop(p, fd, 'default', {label: 'Default', hint: ft === 'date' ? 'YYYY-MM-DD' : 'Filled in on a new document.'});
        h.prop(p, fd, 'placeholder', {label: 'Placeholder', hint: 'Grey hint in the empty box.'});
      }
      h.prop(p, fd, 'required', {label: 'Required', type: 'bool', hint: 'A document cannot be issued without it.'}, after);
      formatEditor(p, fd, ft, root);
      h.advanced(p, fd, ['label', 'type', 'datefmt', 'default', 'placeholder', 'required', 'options', 'format']);
      // where it is used
      var uses = usesOf(root, k);
      p.appendChild(el('h4', 'te-subhead', 'Used in (' + uses.reduce(function (a, u) { return a + u.n; }, 0) + ')'));
      if (!uses.length) p.appendChild(el('p', 'te-warn', 'Not used: no text prints @' + k + '. Insert it with @ Field in the Content tab, or delete the field.'));
      var ul = el('ul', 'te-uselist');
      uses.forEach(function (u) {
        var li = el('li');
        li.appendChild(el('span', 'te-meta', u.where));
        li.appendChild(el('div', 'te-usetext', h.cut(h.plainText(u.text, h.fieldLabels(root)), 140)));
        if (u.block) { li.classList.add('te-link'); li.title = 'Open in the Content tab'; li.addEventListener('click', function () { E.show('content', {src: u.src}); }); }
        ul.appendChild(li);
      });
      p.appendChild(ul);
    }
  };

  // ---------- radio / checkbox options ----------
  var GR = {α: 'a', β: 'v', γ: 'g', δ: 'd', ε: 'e', ζ: 'z', η: 'i', θ: 'th', ι: 'i', κ: 'k', λ: 'l', μ: 'm', ν: 'n', ξ: 'x', ο: 'o', π: 'p', ρ: 'r',
            σ: 's', ς: 's', τ: 't', υ: 'y', φ: 'f', χ: 'ch', ψ: 'ps', ω: 'o'};
  // an option id from its label (Greek transliterated), unique among `taken`; fixed once made
  function optionId(label, taken) {
    var b = String(label).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[α-ως]/g, function (c) { return GR[c] || ''; })
      .replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 24) || 'opt';
    var id = b, n = 2; while (taken[id]) id = b + '_' + n++;
    taken[id] = true; return id;
  }
  // the labels typed in one go: one per line, or separated by ; | or ·
  function splitOptions(s) { return s.split(/\n|;|\||·/).map(function (x) { return x.trim(); }).filter(Boolean); }
  // after a type change: a choice field gets an options list; a plain one loses options and a list default
  function retype(fd) {
    var ft = T.sval(fd, 'type'), choice = ft === 'radio' || ft === 'checkbox', d = T.get(fd, 'default');
    if (choice) {
      if (!T.get(fd, 'options')) h.setKey(fd, 'options', {t: 'a', e: []});
      h.delKey(fd, 'placeholder');
      if (d && (ft === 'radio' ? d.t !== 's' : d.t !== 'a')) h.delKey(fd, 'default');
    } else {
      h.delKey(fd, 'options');
      if (d && d.t !== 's') h.delKey(fd, 'default');
    }
    var fm = T.get(fd, 'format');   // options of the format that no longer fit
    if (fm && fm.t === 'o') fm.e = fm.e.filter(function (p) { var fits = (window.MSChips ? window.MSChips.fmtKeysFor(ft === 'date' || ft === 'checkbox' ? ft : 'text') : []); return fits.indexOf(p[0]) >= 0; });
    if (fm && fm.t === 'o' && !fm.e.length) h.delKey(fd, 'format');
  }
  function optionsEditor(p, fd, ft, redraw) {
    var opts = T.get(fd, 'options'); if (!opts || opts.t !== 'a') { opts = {t: 'a', e: []}; h.setKey(fd, 'options', opts); }
    var box = el('div', 'te-prop te-options'); box.appendChild(el('span', 'te-plabel', 'Options'));
    var list = el('div', 'te-optlist');
    function defaults() { var d = T.get(fd, 'default'); return d ? (d.t === 'a' ? d.e.map(function (x) { return x.v; }) : [d.v]) : []; }
    function setDefault(id, on) {
      if (ft === 'radio') { if (on) h.setKey(fd, 'default', S(id)); else h.delKey(fd, 'default'); }
      else { var cur = defaults().filter(function (x) { return x !== id; }); if (on) cur.push(id);
        var order = opts.e.map(function (o) { return T.sval(o, 'id'); }); cur.sort(function (a, b) { return order.indexOf(a) - order.indexOf(b); });
        if (cur.length) h.setKey(fd, 'default', {t: 'a', e: cur.map(S)}); else h.delKey(fd, 'default'); }
      E.commit();
    }
    if (!opts.e.length) list.appendChild(el('p', 'te-warn', 'No options yet: add them below.'));
    opts.e.forEach(function (o, i) {
      var id = T.sval(o, 'id'), row = el('div', 'te-opt');
      var def = el('input'); def.type = ft === 'radio' ? 'radio' : 'checkbox'; def.name = 'te-def-' + Math.random().toString(36).slice(2, 6);
      def.checked = defaults().indexOf(id) >= 0; def.title = 'Ticked on a new document (default)';
      def.addEventListener('change', function () { setDefault(id, def.checked); if (ft === 'radio') redraw(); });
      if (ft === 'radio') def.addEventListener('click', function () { if (def.dataset.was === '1') { def.checked = false; setDefault(id, false); redraw(); } });
      def.dataset.was = def.checked ? '1' : '';
      var lab = el('input', 'te-input'); lab.type = 'text'; lab.value = T.sval(o, 'label'); lab.placeholder = 'Label on the form'; lab.setAttribute('aria-label', 'Option label');
      lab.addEventListener('input', function () { h.setKey(o, 'label', S(lab.value)); E.commit(); });
      var txt = el('input', 'te-input'); txt.type = 'text'; txt.value = T.sval(o, 'text'); txt.placeholder = 'Printed text (optional)'; txt.setAttribute('aria-label', 'Printed text');
      txt.title = 'What prints, when it differs from the label ({Ο|Η} works here)';
      txt.addEventListener('input', function () { if (txt.value === '') h.delKey(o, 'text'); else h.setKey(o, 'text', S(txt.value)); E.commit(); });
      row.append(def, lab, txt, el('code', 'te-key', id));
      var tools = el('span', 'te-tools');
      tools.appendChild(button('↑', 'Move up', function () { if (i > 0) { var x = opts.e.splice(i, 1)[0]; opts.e.splice(i - 1, 0, x); E.commit(); redraw(); } }));
      tools.appendChild(button('↓', 'Move down', function () { if (i < opts.e.length - 1) { var x = opts.e.splice(i, 1)[0]; opts.e.splice(i + 1, 0, x); E.commit(); redraw(); } }));
      tools.appendChild(button('✕', 'Remove the option (documents that chose it print without it)', function () {
        opts.e.splice(i, 1); if (defaults().indexOf(id) >= 0) setDefault(id, false); E.commit(); redraw();
      }));
      row.appendChild(tools);
      list.appendChild(row);
    });
    box.appendChild(list);
    var add = el('div', 'te-optadd');
    var ta = el('textarea', 'te-input'); ta.rows = 2; ta.placeholder = 'New options: one per line, or separated by ;  |  ·   (e.g. Πόνος; Μούδιασμα; Αδυναμία)';
    add.appendChild(ta);
    add.appendChild(button('+ Add options', 'Add the options typed here', function () {
      var labels = splitOptions(ta.value); if (!labels.length) { ta.focus(); return; }
      var taken = {}; opts.e.forEach(function (o) { taken[T.sval(o, 'id')] = true; });
      labels.forEach(function (l) { opts.e.push({t: 'o', e: [['id', S(optionId(l, taken))], ['label', S(l)]]}); });
      E.commit(labels.length + ' option(s) added'); redraw();
    }, 'te-add'));
    box.appendChild(add);
    box.appendChild(el('span', 'te-hint', 'The circle / box on the left: chosen on a new document. Documents store the option ids (shown on the right), so a label can change later.'));
    p.appendChild(box);
  }

  // ---------- the field's own format (the master; one use can override it with the chip's format box) ----------
  function formatEditor(p, fd, ft, root) {
    var C = window.MSChips; if (!C) return;
    var keys = C.fmtKeysFor(ft === 'date' || ft === 'checkbox' ? ft : 'text').filter(function (k) { return k !== 'fmt'; });   // a date's format: Date format above
    var lang = T.sval(root, 'lang') || 'gr';
    var det = el('details', 'te-adv te-format'); var fm = T.get(fd, 'format');
    det.open = !!(fm && fm.t === 'o' && fm.e.length);
    det.appendChild(el('summary', '', 'Format (how it prints)' + (det.open ? ': ' + C.fmtText(js(fm)) : '')));
    var ex = el('p', 'te-hint te-format-ex');
    var NAMES = {before: 'Before', after: 'After', empty: 'When empty', 'case': 'Letters', sep: 'Between items', last: 'Before the last', style: 'As'};
    var DEF = {'case': 'as-is', style: 'inline', sep: ', ', last: lang === 'en' ? ' and ' : ' και '};
    var HINT = {before: 'Printed before the value, only when it has one, e.g. «(».', after: 'Printed after it, e.g. «)».',
                empty: 'Printed instead of [Label] when the value is empty (and then the document is not stopped). Tick to use.',
                'case': 'first = a capital first letter.', sep: 'Default «, ».', last: 'Default «' + DEF.last + '» (the same as Between items when only that is set).',
                style: 'list = a bulleted list, one item per line (in a sentence; a label or table cell stays inline).'};
    function cur() { var o = js(T.get(fd, 'format')); return o && typeof o === 'object' && !Array.isArray(o) ? o : {}; }
    function put(k, v) {
      var o = cur(); if (v === null) delete o[k]; else o[k] = v;
      var ks = Object.keys(o);
      if (ks.length) h.setKey(fd, 'format', {t: 'o', e: ks.map(function (x) { return [x, S(o[x])]; })}); else h.delKey(fd, 'format');
      E.commit(); example();
    }
    keys.forEach(function (k) {
      var row = el('label', 'te-prop'); row.appendChild(el('span', 'te-plabel', NAMES[k]));
      var o = cur(), inp;
      if (k === 'case' || k === 'style') {
        inp = el('select', 'te-input');
        inp.appendChild(new Option('(default: ' + DEF[k] + ')', ''));
        (k === 'case' ? ['as-is', 'lower', 'upper', 'first'] : ['inline', 'list']).forEach(function (v) { inp.appendChild(new Option(v, v)); });
        inp.value = o[k] || '';
        inp.addEventListener('change', function () { put(k, inp.value === '' ? null : inp.value); });
      } else if (k === 'empty') {
        var wrap = el('span', 'te-format-empty'), on = el('input'); on.type = 'checkbox'; on.checked = o.empty !== undefined;
        inp = el('input', 'te-input'); inp.type = 'text'; inp.value = o.empty || ''; inp.disabled = !on.checked;
        on.addEventListener('change', function () { inp.disabled = !on.checked; put('empty', on.checked ? inp.value : null); });
        inp.addEventListener('input', function () { if (on.checked) put('empty', inp.value); });
        wrap.append(on, inp); row.appendChild(wrap); row.appendChild(el('span', 'te-hint', HINT[k])); det.appendChild(row); return;
      } else {
        inp = el('input', 'te-input'); inp.type = 'text'; inp.value = o[k] !== undefined ? o[k] : ''; inp.placeholder = DEF[k] !== undefined ? '«' + DEF[k] + '»' : '';
        inp.addEventListener('input', function () {
          if (/["{}]/.test(inp.value)) { inp.setCustomValidity('" and { } cannot be used here'); inp.reportValidity(); return; }
          inp.setCustomValidity(''); put(k, inp.value === '' ? null : inp.value);
        });
      }
      row.appendChild(inp); row.appendChild(el('span', 'te-hint', HINT[k])); det.appendChild(row);
    });
    det.appendChild(ex);
    det.appendChild(el('p', 'te-hint', 'One use can print differently: click its chip in the Content tab ("Format here"). It is stored as @key{option="value" …}.'));
    p.appendChild(det);
    // a live example with sample values (the engine's rule, render_token_formatted, for the common cases)
    function example() {
      var f = {}; Object.keys(DEF).forEach(function (k) { f[k] = DEF[k]; }); f.before = ''; f.after = '';
      var o = cur(); Object.keys(o).forEach(function (k) { f[k] = o[k]; }); if (o.sep !== undefined && o.last === undefined) f.last = o.sep;
      var cs = function (s, c) { return c === 'lower' ? s.toLowerCase() : c === 'upper' ? s.toUpperCase() : c === 'first' ? s.replace(/\p{L}/u, function (m) { return m.toUpperCase(); }) : s; };
      var out;
      if (ft === 'checkbox' || ft === 'radio') {
        var items = arr(T.get(fd, 'options')).slice(0, ft === 'radio' ? 1 : 3).map(function (x) { return T.sval(x, 'text') || T.sval(x, 'label'); });
        if (!items.length) { ex.textContent = 'Example: add options first.'; return; }
        if (f.style === 'list' && ft === 'checkbox') out = f.before + '\n• ' + items.map(function (x) { return cs(x, f['case'] === 'first' ? 'first' : f['case']); }).join('\n• ') + '\n' + f.after;
        else { if (f['case'] !== 'first') items = items.map(function (x) { return cs(x, f['case']); });
          out = f.before + cs(items.length < 2 ? items.join('') : items.slice(0, -1).join(f.sep) + f.last + items[items.length - 1], f['case'] === 'first' ? 'first' : 'as-is') + f.after; }
      } else {
        var v = T.sval(fd, 'default') || T.sval(fd, 'placeholder') || T.sval(fd, 'label') || 'value';
        out = f.before + cs(v, f['case']) + f.after;
      }
      ex.textContent = 'Example: ' + out;
      ex.style.whiteSpace = 'pre-line';
    }
    example();
  }
  function js(n) {
    if (!n) return undefined;
    if (n.t === 'o') { var o = {}; n.e.forEach(function (p) { o[p[0]] = js(p[1]); }); return o; }
    if (n.t === 'a') return n.e.map(js);
    return n.v;
  }

  function keyProblem(root, k, old) {
    if (!/^[a-z][a-z0-9_]*$/.test(k)) return 'A field key uses a-z, 0-9 and _, starting with a small Latin letter (it is written @' + k + ' in the texts).';
    if (T.BUILTINS.indexOf(k) >= 0) return '@' + k + ' is a built-in value (' + T.BUILTINS.join(', ') + ').';
    if (k !== old && T.get(fieldsObj(root), k)) return 'The type already has a field @' + k + '.';
    return '';
  }

  // the rename dialog: new key -> dry run on a copy -> rename everywhere
  function renameDialog(old, done) {
    var root = E.root(), dlg = el('dialog', 'te-dialog te-rename');
    dlg.appendChild(el('h3', '', 'Rename the field @' + old));
    var row = el('label', 'te-prop'); row.appendChild(el('span', 'te-plabel', 'New key'));
    var inp = el('input', 'te-input'); inp.type = 'text'; inp.value = old; inp.spellcheck = false; row.appendChild(inp);
    dlg.appendChild(row);
    var out = el('div', 'te-dry'); dlg.appendChild(out);
    dlg.appendChild(el('p', 'te-hint', 'Documents already made keep their own type version and values: nothing changes for them.'));
    var acts = el('div', 'actions');
    var go = button('Rename everywhere', '', function () {
      var nk = inp.value.trim(), bad = keyProblem(root, nk, old); if (bad || nk === old) return;
      var c = T.renameField(root, old, nk);
      var f = fieldsObj(root); f.e.forEach(function (p) { if (p[0] === old) p[0] = nk; });
      E.commit('@' + old + ' → @' + nk + ': ' + c + ' use(s) updated');
      dlg.close(); dlg.remove(); done(nk);
    }, 'te-primary');
    acts.appendChild(go);
    acts.appendChild(button('Cancel', '', function () { dlg.close(); dlg.remove(); }));
    dlg.appendChild(acts);
    function dry() {
      var nk = inp.value.trim(); out.textContent = '';
      var bad = nk === old ? 'Type the new key.' : keyProblem(root, nk, old);
      go.disabled = !!bad;
      if (bad) { out.appendChild(el('p', 'te-warn', bad)); return; }
      // the real function, on a copy
      var copy = T.clone(root), before = [], after = [];
      T.walk(copy, function (n, path) { if (n.t === 's') before.push([path.join('/'), n.v]); });
      var ops = T.allOps(copy).filter(function (o) { return T.sval(o, 'field') === old; }).length;
      var c = T.renameField(copy, old, nk);
      T.walk(copy, function (n, path) { if (n.t === 's') after.push([path.join('/'), n.v]); });
      var texts = c - ops, changed = [];
      after.forEach(function (a, i) { if (a[1] !== before[i][1]) changed.push(a[1]); });
      out.appendChild(el('p', '', 'Changes: ' + texts + ' @' + old + ' token(s) in ' + changed.length + ' text(s), ' + ops + ' case-rule operation(s) (' + c + ' in all).'));
      var ul = el('ul', 'te-uselist');
      changed.slice(0, 30).forEach(function (t) { ul.appendChild(el('li', 'te-usetext', h.cut(t.replace(/\s+/g, ' '), 160))); });
      if (changed.length > 30) ul.appendChild(el('li', 'muted', '… and ' + (changed.length - 30) + ' more'));
      out.appendChild(ul);
      var left = leftAlone(root, old);
      out.appendChild(el('p', 'te-hint', left.length ? 'Left as they are (not this field): ' + left.join(', ') : 'Nothing else looks like @' + old + ' (an escaped \\@' + old + ' or a longer @' + old + '_x would be left alone).'));
    }
    inp.addEventListener('input', dry);
    inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); if (!go.disabled) go.click(); } });
    document.querySelector('.te').appendChild(dlg);
    dlg.showModal(); inp.select(); dry();
  }

  E.register('fields', view);
  if (typeof module !== 'undefined') module.exports = {usesOf: usesOf, leftAlone: leftAlone, optionId: optionId, splitOptions: splitOptions};
})();
