/* WebNexus · New Quote multi-product rows + AADE lookup (CSP-safe, external) */
(function () {
  'use strict';
  var list = document.getElementById('wnp-list');
  var addBtn = document.getElementById('wnp-add');
  if (!list || !addBtn) return;

  function firstRow() { return list.querySelector('.wnp-row'); }

  function resetRow(row) {
    var p = row.querySelector('.wnp-product');
    var q = row.querySelector('.wnp-qty');
    if (p) p.selectedIndex = 0;
    if (q) q.value = '1';
  }

  addBtn.addEventListener('click', function () {
    var src = firstRow();
    if (!src) return;
    var row = src.cloneNode(true);
    resetRow(row);
    list.appendChild(row);
    var p = row.querySelector('.wnp-product');
    if (p) p.focus();
  });

  list.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('.wnp-remove') : null;
    if (!btn) return;
    var row = btn.closest('.wnp-row');
    if (!row) return;
    var rows = list.querySelectorAll('.wnp-row');
    if (rows.length > 1) {
      row.parentNode.removeChild(row);
    } else {
      resetRow(row);
    }
  });

  // Toggle existing vs new customer forms
  var modeRadios = [].slice.call(document.querySelectorAll('input[name="customer_mode"]'));
  var existingWrap = document.getElementById('wn-customer-existing-wrap');
  var newWrap = document.getElementById('wn-new-customer-wrap');
  function applyMode() {
    var isNew = modeRadios.some(function (r) { return r.checked && r.value === 'new'; });
    if (existingWrap) existingWrap.style.display = isNew ? 'none' : '';
    if (newWrap) newWrap.classList.toggle('is-visible', isNew);
    var sel = existingWrap ? existingWrap.querySelector('select[name="customer_id"]') : null;
    if (sel) sel.required = !isNew;
  }
  modeRadios.forEach(function (r) { r.addEventListener('change', applyMode); });
  applyMode();

  // AADE lookup by VAT/AFM — asks before filling, never auto-fills
  var vatInput = document.querySelector('input[name="new_tax_id"]');
  var aadeBtn = document.getElementById('wn-aade-lookup');
  var aadeStatus = document.getElementById('wn-aade-status');
  var nameInput = document.querySelector('input[name="new_name"]');
  var companyInput = document.querySelector('input[name="new_company"]');
  var phoneInput = document.querySelector('input[name="new_phone"]');
  if (vatInput && aadeBtn && aadeStatus) {
    aadeBtn.addEventListener('click', function () {
      var vat = vatInput.value.trim();
      if (vat === '') { aadeStatus.textContent = 'Γράψε ΑΦΜ πρώτα.'; return; }
      aadeBtn.disabled = true; aadeStatus.textContent = 'Αναζήτηση ΑΑΔΕ…';
      fetch('/api/v1/aade-lookup.php?vat=' + encodeURIComponent(vat), { credentials: 'same-origin' })
        .then(function (r) {
          if (!r.ok) throw new Error('HTTP ' + r.status);
          return r.json();
        })
        .then(function (data) {
          aadeBtn.disabled = false;
          if (!data.ok) {
            aadeStatus.style.color = '#a12d2d';
            aadeStatus.textContent = data.error || 'Δεν βρέθηκε στην ΑΑΔΕ.';
            return;
          }
          // Ask before filling anything (not auto)
          var summary = '';
          if (data.name) summary += 'Όνομα: ' + data.name + '\\n';
          if (data.company) summary += 'Επωνυμία: ' + data.company + '\\n';
          if (data.phone) summary += 'Τηλέφωνο: ' + data.phone + '\\n';
          if (window.confirm('Βρέθηκε στην ΑΑΔΕ:\\n\\n' + summary + '\\nΘέλεις να συμπληρωθούν τα πεδία από τα στοιχεία της ΑΑΔΕ;')) {
            if (nameInput && data.name) nameInput.value = data.name;
            if (companyInput && data.company) companyInput.value = data.company;
            if (phoneInput && data.phone) phoneInput.value = data.phone;
            aadeStatus.style.color = '#13915a';
            aadeStatus.textContent = 'Στοιχεία ΑΑΔΕ συμπληρώθηκαν.';
          } else {
            aadeStatus.style.color = '#6b7a93';
            aadeStatus.textContent = 'Η συμπλήρωση ακυρώθηκε από εσένα.';
          }
        })
        .catch(function (err) {
          aadeBtn.disabled = false;
          aadeStatus.style.color = '#a12d2d';
          aadeStatus.textContent = 'Σφάλμα σύνδεσης με την ΑΑΔΕ: ' + (err && err.message ? err.message : '');
        });
    });
  }
})();