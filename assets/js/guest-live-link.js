(() => {
    'use strict';
    const form = document.getElementById('secure-exchange');
    const field = document.getElementById('secure-token');
    const status = document.getElementById('secure-status');
    const match = /^#t=([a-f0-9]{64})$/.exec(location.hash);
    history.replaceState(null, '', location.pathname);
    if (!match || !form || !field || !status) {
        if (status) status.textContent = 'Άνοιξε ξανά ολόκληρο τον προσωπικό σύνδεσμο από το email της προσφοράς.';
        return;
    }
    field.value = match[1];
    form.submit();
})();
