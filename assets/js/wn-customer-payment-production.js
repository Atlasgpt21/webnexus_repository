(() => {
    'use strict';
    const root = document.getElementById('production-payment');
    if (!root) return;
    const orderId = Number(root.dataset.orderId);
    const status = document.getElementById('production-status');
    const check = document.getElementById('production-check');
    const pay = document.getElementById('production-pay');
    const canPay = root.dataset.canPay === '1';
    let busy = false;
    const errors = {
        payment_not_found: 'Δεν υπάρχει καταχωρισμένη LIVE προσπάθεια. Μπορείς να ξεκινήσεις με το κουμπί πληρωμής.',
        production_closed: 'Οι ηλεκτρονικές πληρωμές δεν είναι διαθέσιμες αυτή τη στιγμή.',
        production_settlement_locked: 'Η επιβεβαίωση πληρωμών δεν είναι διαθέσιμη. Επικοινώνησε με την υποστήριξη.',
        live_order_not_authorized: 'Η παραγγελία δεν έχει εγκριθεί για πληρωμή με κάρτα. Επικοινώνησε με την υποστήριξη.',
        login_required: 'Η συνεδρία έληξε. Συνδέσου ξανά στον λογαριασμό σου.',
        provider_verification_failed: 'Η εξόφληση δεν επιβεβαιώθηκε ακόμη. Αν πλήρωσες, μην κάνεις νέα πληρωμή· έλεγξε ξανά αργότερα.',
        provider_outcome_uncertain: 'Το αποτέλεσμα στη Revolut είναι αβέβαιο. Μην επαναλάβεις την πληρωμή· επικοινώνησε με την υποστήριξη.',
        checkout_outcome_requires_reconciliation: 'Η υπάρχουσα προσπάθεια χρειάζεται έλεγχο από την υποστήριξη. Μην κάνεις νέα πληρωμή.',
    };
    function say(message, warning = false) {
        status.className = warning ? 'notice warn' : 'notice';
        status.textContent = message;
    }
    async function request(endpoint) {
        const response = await fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ order_id: orderId }),
        });
        const data = await response.json();
        if (!response.ok || data.ok !== true) {
            throw new Error(errors[data.error] || 'Η ενέργεια δεν ολοκληρώθηκε. Αν υπάρχει χρέωση, μην επαναλάβεις την πληρωμή· επικοινώνησε με την υποστήριξη.');
        }
        return data;
    }
    async function run(start) {
        if (busy || (start && !canPay)) return;
        busy = true;
        check.disabled = true;
        pay.disabled = true;
        say(start ? 'Προετοιμασία ασφαλούς πληρωμής στη Revolut…' : 'Έλεγχος πληρωμής από τον διακομιστή…');
        try {
            const data = await request(start
                ? '/api/v1/payments/revolut-start-production.php'
                : '/api/v1/payments/revolut-confirm-production.php');
            if (!start) {
                if (data.payment_status !== 'paid') throw new Error('Η εξόφληση δεν επιβεβαιώθηκε. Μην θεωρήσεις την παραγγελία πληρωμένη.');
                say('Η πληρωμή επιβεβαιώθηκε. Ανανέωση παραγγελίας…');
                window.location.reload();
                return;
            }
            if (typeof data.checkout_url !== 'string') throw new Error('Δεν επιστράφηκε έγκυρη διεύθυνση πληρωμής.');
            const url = new URL(data.checkout_url);
            if (url.protocol !== 'https:' || !['checkout.revolut.com', 'merchant.revolut.com'].includes(url.hostname)
                || url.username || url.password || (url.port && url.port !== '443')) {
                throw new Error('Μη έγκυρη διεύθυνση Revolut. Επικοινώνησε με την υποστήριξη.');
            }
            window.location.assign(url.href);
        } catch (error) {
            say(error instanceof SyntaxError || error instanceof TypeError
                ? 'Αδυναμία επικοινωνίας. Το αποτέλεσμα μπορεί να είναι αβέβαιο· μην επαναλάβεις την πληρωμή χωρίς έλεγχο.'
                : error.message, true);
        } finally {
            busy = false;
            check.disabled = false;
            pay.disabled = !canPay;
        }
    }
    check.addEventListener('click', () => run(false));
    pay.addEventListener('click', () => run(true));
    // Returning or refreshing can verify an existing payment, never create one.
    run(false);
})();
