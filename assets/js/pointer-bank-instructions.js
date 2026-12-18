(() => {
    'use strict';
    const status = document.getElementById('pointer-bank-instructions');
    if (!status) return;
    const orderId = Number(status.dataset.orderId);
    if (!Number.isSafeInteger(orderId) || orderId < 1) {
        status.textContent = 'Μη έγκυρη παραγγελία. Επικοινώνησε με την υποστήριξη.';
        return;
    }
    fetch('/api/v1/store/bank-transfer-email.php', {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ order_id: orderId }),
    }).then(async response => {
        const data = await response.json();
        if (!response.ok || data.ok !== true) throw new Error('Instructions not confirmed');
        status.textContent = 'Ο διακομιστής email αποδέχθηκε τις οδηγίες κατάθεσης. Αν δεν τις λάβεις, επικοινώνησε με την υποστήριξη.';
    }).catch(() => {
        status.textContent = 'Η παραγγελία δημιουργήθηκε, αλλά η αποστολή οδηγιών δεν επιβεβαιώθηκε. Επικοινώνησε με την υποστήριξη πριν από την κατάθεση.';
    });
})();
