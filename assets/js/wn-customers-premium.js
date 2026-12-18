/* WebNexus · Customers premium interactions (CSP-safe, external) */
(function () {
  'use strict';

  var toggle = document.getElementById('wn-customer-create-toggle');
  var create = document.getElementById('wn-customer-create');
  if (toggle && create) {
    var label = toggle.getAttribute('data-label') || '+ Νέος πελάτης';
    var hideLabel = '× Απόκρυψη φόρμας';
    var sync = function () {
      var open = !create.hasAttribute('hidden');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      toggle.textContent = open ? hideLabel : label;
    };
    toggle.addEventListener('click', function () {
      if (create.hasAttribute('hidden')) {
        create.removeAttribute('hidden');
        sync();
        if (create.scrollIntoView) create.scrollIntoView({ behavior: 'smooth', block: 'start' });
        var firstField = create.querySelector('input:not([type="hidden"]), select, textarea');
        if (firstField) { try { firstField.focus({ preventScroll: true }); } catch (e) {} }
      } else {
        create.setAttribute('hidden', '');
        sync();
        if (toggle.scrollIntoView) toggle.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    });
    sync();
  }

  var search = document.getElementById('wn-cust-search');
  var rows = document.getElementById('wn-cust-rows');
  var counter = document.getElementById('wn-cust-count');
  var empty = document.getElementById('wn-cust-empty');
  if (search && rows) {
    var items = Array.prototype.slice.call(rows.querySelectorAll('tr'));
    var apply = function () {
      var q = search.value.trim().toLocaleLowerCase('el-GR');
      var visible = 0;
      items.forEach(function (tr) {
        var hay = (tr.getAttribute('data-search') || tr.textContent || '').toLocaleLowerCase('el-GR');
        var show = q === '' || hay.indexOf(q) !== -1;
        tr.style.display = show ? '' : 'none';
        if (show) visible++;
      });
      if (counter) counter.textContent = visible;
      if (empty) empty.hidden = visible !== 0;
    };
    search.addEventListener('input', apply);
    apply();
  }

  // CSP-safe confirm for destructive buttons (inline onsubmit is blocked by CSP)
  var confirmBtns = document.querySelectorAll('[data-confirm]');
  Array.prototype.forEach.call(confirmBtns, function (btn) {
    btn.addEventListener('click', function (e) {
      var msg = btn.getAttribute('data-confirm') || 'Επιβεβαίωση διαγραφής;';
      if (!window.confirm(msg)) { e.preventDefault(); e.stopPropagation(); }
    });
  });

  // Billing interval: show only for recurring
  var sel = document.getElementById('wn-billing-type');
  var wrap = document.getElementById('wn-billing-interval-wrap');
  if (sel && wrap) {
    var toggle = function () { wrap.classList.toggle('wn-hidden', sel.value !== 'recurring'); };
    sel.addEventListener('change', toggle);
    toggle();
  }
})();