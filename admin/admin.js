// Admin helpers: repeater rows, confirmations, filters, copy buttons.
(function () {
  document.addEventListener('submit', function (e) {
    var msg = e.target.getAttribute('data-confirm');
    if (msg && !confirm(msg)) e.preventDefault();
  });
  // Buttons with their own question (forms with several actions).
  document.addEventListener('click', function (e) {
    var b = e.target.closest('button[data-confirm]');
    if (b && !confirm(b.getAttribute('data-confirm'))) e.preventDefault();
  });

  // Tables shown as cards on phones: every cell gets the name of its column.
  document.querySelectorAll('.alloc-table').forEach(function (table) {
    var heads = Array.prototype.map.call(table.querySelectorAll('thead th'), function (th) { return th.textContent.trim(); });
    table.querySelectorAll('tbody tr').forEach(function (tr) {
      Array.prototype.forEach.call(tr.children, function (td, i) { if (heads[i] && !td.hasAttribute('data-label')) td.setAttribute('data-label', heads[i]); });
    });
  });

  // Zuteilung: the country choices follow the committee chosen in the same row.
  var allocData = document.getElementById('alloc-countries');
  if (allocData) {
    var allocCountries = JSON.parse(allocData.textContent || '{}');
    document.addEventListener('change', function (e) {
      var row = e.target.closest('.alloc-delegates tr');
      if (!row || !e.target.matches('select[name^="committee["]')) return;
      var sel = row.querySelector('select[data-country]');
      var list = allocCountries[e.target.value] || [];
      var keep = sel.value;
      sel.innerHTML = '';
      var first = document.createElement('option');
      first.value = '';
      first.textContent = e.target.value ? '– noch keins –' : '– erst Gremium wählen –';
      sel.appendChild(first);
      list.forEach(function (c) {
        var o = document.createElement('option');
        o.textContent = c;
        if (c === keep) o.selected = true;
        sel.appendChild(o);
      });
    });
  }

  // Repeater rows (schedule, numbers, …)
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('button');
    if (!btn) return;
    var field = btn.closest('.field-repeater');
    if (btn.classList.contains('add-row') && field) {
      var list = field.querySelector('.repeater');
      var i = parseInt(list.getAttribute('data-next'), 10) || 0;
      var html = field.querySelector('template').innerHTML.replace(/__i__/g, 'n' + i);
      list.setAttribute('data-next', i + 1);
      list.insertAdjacentHTML('beforeend', html);
      var first = list.lastElementChild.querySelector('input, textarea, select');
      if (first) first.focus();
      return;
    }
    var row = btn.closest('.rep-row');
    if (!row) return;
    if (btn.classList.contains('remove')) row.remove();
    if (btn.classList.contains('up') && row.previousElementSibling) row.parentNode.insertBefore(row, row.previousElementSibling);
    if (btn.classList.contains('down') && row.nextElementSibling) row.parentNode.insertBefore(row.nextElementSibling, row);
    if (btn.classList.contains('copy')) return;
  });

  // Repeater rows are submitted in DOM order, so reordering just works
  // (PHP keeps insertion order of f[key][index]).

  document.querySelectorAll('.copy').forEach(function (b) {
    b.addEventListener('click', function () {
      navigator.clipboard.writeText(b.getAttribute('data-copy')).then(function () {
        var t = b.textContent; b.textContent = 'Kopiert ✓';
        setTimeout(function () { b.textContent = t; }, 1500);
      });
    });
  });

  document.querySelectorAll('input[type=color]').forEach(function (c) {
    c.addEventListener('input', function () { c.nextElementSibling.textContent = c.value; });
  });

  document.querySelectorAll('.filter').forEach(function (f) {
    f.addEventListener('input', function () {
      var q = f.value.toLowerCase();
      document.querySelectorAll(f.getAttribute('data-filter')).forEach(function (el) {
        el.hidden = q && el.textContent.toLowerCase().indexOf(q) === -1;
      });
    });
  });

  // Warn before leaving a form with unsaved changes.
  var dirty = false;
  document.querySelectorAll('.edit-form').forEach(function (form) {
    form.addEventListener('input', function () { dirty = true; });
    form.addEventListener('change', function () { dirty = true; });
    form.addEventListener('submit', function () { dirty = false; });
  });
  window.addEventListener('beforeunload', function (e) {
    if (dirty) { e.preventDefault(); e.returnValue = ''; }
  });

  // Ctrl/Cmd+S saves the current form.
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && e.key === 's') {
      var form = document.querySelector('form.edit-form[method=post]');
      if (form) { e.preventDefault(); dirty = false; form.requestSubmit(); }
    }
  });
})();

// QR code for adding an authenticator app (generated locally, nothing is sent anywhere).
(function () {
  var el = document.querySelector('[data-qr]');
  if (!el || typeof qrcode === 'undefined') return;
  var qr = qrcode(0, 'M');
  qr.addData(el.getAttribute('data-qr'));
  qr.make();
  el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
})();

// Admin → Anmeldungen: countries of the chosen committee for the wishes (wishes_fields() in index.php).
document.querySelectorAll('[data-wish-committee]').forEach(function (sel) {
  var form = sel.form, n = sel.name.slice(-1), map = JSON.parse(sel.getAttribute('data-countries') || '{}');
  sel.addEventListener('change', function () {
    form.querySelectorAll('[data-wish-country="' + n + '"]').forEach(function (c) {
      var keep = c.value;
      c.innerHTML = '<option value="">–</option>';
      (map[sel.value] || []).forEach(function (name) {
        var o = document.createElement('option');
        o.textContent = name;
        if (name === keep) o.selected = true;
        c.appendChild(o);
      });
    });
  });
});
