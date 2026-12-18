(() => {
    'use strict';
    const form = document.querySelector('.guest-form');
    if (!form) return;
    const field = name => form.elements.namedItem(name);
    const select = field('existing_client_id');
    const button = form.querySelector('[data-guest-aade]');
    const status = form.querySelector('[data-guest-aade-status]');
    let revision = 0;
    const clearVerification = () => {
        revision++;
        field('wn_aade_token').value = '';
        status.textContent = '';
    };
    const billing = ['tax_id', 'company_name', 'tax_office', 'billing_address', 'billing_city', 'billing_postcode'];
    billing.forEach(name => field(name).addEventListener('input', clearVerification));
    const lockIdentity = () => {
        field('customer_name').readOnly = select.value !== '';
        field('customer_email').readOnly = select.value !== '';
    };
    select.addEventListener('change', () => {
        clearVerification();
        const option = select.selectedOptions[0];
        const map = {customer_name: 'name', customer_email: 'email', company_name: 'company', tax_id: 'tax',
            tax_office: 'office', billing_address: 'address', billing_city: 'city', billing_postcode: 'postcode'};
        Object.entries(map).forEach(([name, key]) => { field(name).value = option.dataset[key] || ''; });
        lockIdentity();
    });
    lockIdentity();
    button.addEventListener('click', async () => {
        clearVerification();
        const vat = field('tax_id').value.trim();
        if (!/^[0-9]{9}$/.test(vat)) {
            status.textContent = 'Συμπλήρωσε ελληνικό ΑΦΜ 9 ψηφίων.';
            return;
        }
        const requestedRevision = revision;
        button.disabled = true;
        status.textContent = 'Αναζήτηση στην ΑΑΔΕ…';
        try {
            const response = await fetch('/api/v1/store/aade-lookup.php', {
                method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({vat})
            });
            const result = await response.json();
            if (!response.ok || !result.ok || !result.verified || !result.verification_token || !result.data) {
                throw new Error(result.message || 'Η άντληση ΑΑΔΕ απέτυχε.');
            }
            if (revision !== requestedRevision || field('tax_id').value.trim() !== vat) return;
            const data = result.data;
            field('company_name').value = data.name || data.trade_name || '';
            field('tax_office').value = data.doy || data.doy_code || '';
            field('billing_address').value = [data.street, data.street_no].filter(Boolean).join(' ');
            field('billing_city').value = data.city || '';
            field('billing_postcode').value = data.postal_code || '';
            field('wn_aade_token').value = result.verification_token;
            status.textContent = 'Τα στοιχεία αντλήθηκαν για την προσφορά μόνο. Η επαλήθευση ισχύει για 15 λεπτά.';
        } catch (error) {
            if (revision === requestedRevision) status.textContent = error.message || 'Η άντληση ΑΑΔΕ απέτυχε.';
        } finally {
            button.disabled = false;
        }
    });
})();
