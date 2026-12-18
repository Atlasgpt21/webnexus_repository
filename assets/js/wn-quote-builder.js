/* WebNexus · Quote Builder interactions (CSP-safe, external) */
(function () {
  'use strict';
  var tabs = [].slice.call(document.querySelectorAll('.tab')),
    type = document.getElementById('item_type'),
    refwrap = document.getElementById('refwrap'),
    pkgwrap = document.getElementById('pkgwrap'),
    billingWrap = document.getElementById('billingWrap'),
    monthsWrap = document.getElementById('monthsWrap'),
    ref = document.getElementById('reference'),
    pkg = document.getElementById('hosting_package_id'),
    months = document.getElementById('months'),
    gross = document.getElementById('unit_gross'),
    catalog = document.getElementById('catalogPrice'),
    statusEl = document.getElementById('priceStatus'),
    desc = document.getElementById('description'),
    availability = document.getElementById('domainAvailability'),
    addBtn = document.getElementById('addItemBtn');
  var availabilityToken = 0, availabilityPassed = false;

  function mode(v) {
    type.value = v;
    tabs.forEach(function (b) { b.classList.toggle('active', b.dataset.type === v); });
    var domain = v.indexOf('domain_') === 0 || v === 'existing_domain';
    refwrap.style.display = domain ? 'block' : 'none';
    pkgwrap.style.display = v === 'hosting' ? 'block' : 'none';
    billingWrap.style.display = v === 'custom_service' ? 'block' : 'none';
    monthsWrap.style.display = (v === 'hosting' || v === 'custom_service') ? 'block' : 'none';
    catalog.textContent = '—';
    statusEl.textContent = (v === 'custom_service' || v === 'existing_domain')
      ? 'Δεν υπάρχει υποχρεωτική τιμή καταλόγου. Ορίζεις εσύ την τελική τιμή.'
      : 'Συμπλήρωσε τα στοιχεία για αυτόματο υπολογισμό.';
    if (v === 'custom_service') desc.placeholder = 'π.χ. Κατασκευή εφαρμογής κρατήσεων';
    if (v === 'hosting') desc.placeholder = 'Προαιρετική περιγραφή — θα δημιουργηθεί αυτόματα';
    if (domain) desc.placeholder = 'Προαιρετική περιγραφή — θα δημιουργηθεί αυτόματα';
    refreshPrice();
  }

  async function refreshPrice() {
    var v = type.value;
    if (v === 'custom_service' || v === 'existing_domain') return;
    var qs = new URLSearchParams({ type: v, reference: ref.value, hosting_package_id: pkg.value, months: months.value });
    if (v === 'hosting' && !pkg.value) return;
    if (v.indexOf('domain_') === 0 && ref.value.indexOf('.') === -1) return;
    statusEl.textContent = 'Υπολογισμός…';
    try {
      var r = await fetch('/admin/quote-price.php?' + qs.toString(), { credentials: 'same-origin' });
      var j = await r.json();
      if (!j.ok) throw new Error(j.error || 'Price unavailable');
      catalog.textContent = Number(j.catalog).toLocaleString('el-GR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
      statusEl.textContent = 'Τρέχουσα τιμή καταλόγου · μπορείς να την αλλάξεις.';
      if (!gross.value) gross.value = Number(j.suggested).toFixed(2);
    } catch (e) {
      catalog.textContent = '—';
      statusEl.textContent = e.message;
    }
  }

  function resetAvailability() {
    availabilityPassed = false; availabilityToken++;
    if (availability) { availability.style.display = 'none'; availability.className = 'domain-check'; availability.textContent = ''; }
    if (addBtn) addBtn.disabled = false;
  }

  async function checkAvailability() {
    if (type.value !== 'domain_registration') { resetAvailability(); return true; }
    var domain = ref.value.trim().toLowerCase();
    availabilityPassed = false;
    if (addBtn) addBtn.disabled = true;
    if (domain.indexOf('.') === -1) {
      availability.style.display = 'block'; availability.className = 'domain-check error';
      availability.textContent = 'Γράψε πλήρες domain, π.χ. example.gr'; return false;
    }
    var token = ++availabilityToken;
    availability.style.display = 'block'; availability.className = 'domain-check checking';
    availability.textContent = 'Έλεγχος διαθεσιμότητας μέσω Pointer…';
    try {
      var r = await fetch('/admin/domain-availability.php?domain=' + encodeURIComponent(domain), { credentials: 'same-origin', cache: 'no-store' });
      var j = await r.json();
      if (token !== availabilityToken) return false;
      if (!j.ok) throw new Error(j.error || 'Ο έλεγχος διαθεσιμότητας απέτυχε.');
      if (j.available) {
        availabilityPassed = true; availability.className = 'domain-check available';
        availability.textContent = '✓ ' + j.domain + ' είναι διαθέσιμο τώρα για κατοχύρωση.';
        if (addBtn) addBtn.disabled = false; return true;
      }
      availability.className = 'domain-check unavailable';
      availability.textContent = '✕ ' + j.domain + ' δεν είναι διαθέσιμο. Δεν μπορεί να προστεθεί ως νέο domain.';
      return false;
    } catch (e) {
      if (token !== availabilityToken) return false;
      availability.className = 'domain-check error'; availability.textContent = '! ' + e.message; return false;
    }
  }

  tabs.forEach(function (b) {
    b.addEventListener('click', function () {
      mode(b.dataset.type); resetAvailability();
      if (type.value === 'domain_registration' && ref.value.trim()) checkAvailability();
    });
  });
  [pkg, months].forEach(function (x) { if (x) x.addEventListener('change', refreshPrice); });
  if (ref) {
    ref.addEventListener('input', function () {
      availabilityPassed = false; availabilityToken++;
      if (type.value === 'domain_registration') {
        availability.style.display = 'block'; availability.className = 'domain-check checking';
        availability.textContent = 'Το domain άλλαξε — απαιτείται νέος έλεγχος.';
        if (addBtn) addBtn.disabled = true;
      }
      refreshPrice();
    });
    ref.addEventListener('blur', function () { refreshPrice(); if (type.value === 'domain_registration') checkAvailability(); });
  }
  var builderForm = document.getElementById('builder');
  if (builderForm) builderForm.addEventListener('submit', async function (e) {
    if (type.value !== 'domain_registration') return;
    if (!availabilityPassed) { e.preventDefault(); var ok = await checkAvailability(); if (ok) e.target.requestSubmit(); }
  });
  if (type) mode('custom_service');

  // CSP-safe delete confirmation (inline onsubmit is blocked by Content-Security-Policy)
  [].slice.call(document.querySelectorAll('.danger-mini')).forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      if (!window.confirm('Remove this line?')) { e.preventDefault(); e.stopPropagation(); }
    });
  });
})();