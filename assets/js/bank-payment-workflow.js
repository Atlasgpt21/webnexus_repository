(() => {
    'use strict';
    const form = document.getElementById('receipt-form');
    if (!form) return;
    const kind = form.elements.reference_kind;
    const bankFields = document.getElementById('bank-reference-fields');
    const documentFields = document.getElementById('document-reference-fields');
    const fileInput = document.getElementById('receipt-document');
    const digestInput = document.getElementById('document-sha256');
    const status = document.getElementById('document-status');
    let revision = 0;
    if (globalThis.crypto && globalThis.crypto.subtle) {
        kind.querySelector('[value="document"]').disabled = false;
    }
    kind.addEventListener('change', () => {
        const documentMode = kind.value === 'document';
        bankFields.hidden = documentMode;
        bankFields.disabled = documentMode;
        documentFields.hidden = !documentMode;
        documentFields.disabled = !documentMode;
    });
    fileInput.addEventListener('change', async () => {
        const current = ++revision;
        digestInput.value = '';
        form.elements.document_checked.checked = false;
        fileInput.setCustomValidity('Επίλεξε έγκυρο τραπεζικό PDF για υπολογισμό αποτυπώματος.');
        const file = fileInput.files[0];
        if (!file) {
            status.textContent = 'Δεν έχει επιλεγεί τραπεζικό PDF.';
            return;
        }
        status.textContent = 'Υπολογίζεται το αποτύπωμα τοπικά, χωρίς αποστολή αρχείου…';
        try {
            if (file.size > 5 * 1024 * 1024 || file.size < 5) {
                throw new Error('Χρειάζεται PDF έως 5 MB.');
            }
            const bytes = await file.arrayBuffer();
            if (String.fromCharCode(...new Uint8Array(bytes, 0, 5)) !== '%PDF-') {
                throw new Error('Το αρχείο δεν αναγνωρίζεται ως PDF. Επίλεξε το τραπεζικό PDF.');
            }
            const hash = await crypto.subtle.digest('SHA-256', bytes);
            if (current !== revision) return;
            digestInput.value = Array.from(new Uint8Array(hash), byte => byte.toString(16).padStart(2, '0')).join('');
            fileInput.setCustomValidity('');
            status.textContent = 'Το αποτύπωμα είναι έτοιμο. Θα αποθηκευτεί εσωτερική αναφορά WN-DOC-, όχι τραπεζικό ID. Το PDF δεν αποστέλλεται.';
        } catch (error) {
            if (current !== revision) return;
            const message = error instanceof Error ? error.message : 'Απέτυχε ο υπολογισμός αποτυπώματος PDF.';
            status.textContent = message;
            fileInput.setCustomValidity(message);
        }
    });
    form.addEventListener('submit', event => {
        if (kind.value === 'document' && !/^[a-f0-9]{64}$/.test(digestInput.value)) {
            event.preventDefault();
            status.textContent = 'Δεν έχει υπολογιστεί αποτύπωμα. Επίλεξε ξανά το τραπεζικό PDF.';
            fileInput.setCustomValidity(status.textContent);
            fileInput.reportValidity();
        }
    });
})();
