/* Remove bearer fragments before later theme/analytics scripts execute. */
(() => {
    const params = new URLSearchParams(location.hash.slice(1));
    const invitation = params.get('einladung');
    const confirmation = params.get('email-bestaetigen');
    const validInvitation = invitation && /^(?:[A-HJ-NP-Z2-9]{16}|[a-f0-9]{64})$/i.test(invitation);
    const validConfirmation = confirmation && /^[a-f0-9]{64}$/.test(confirmation);
    if (!validInvitation && !validConfirmation) return;
    history.replaceState(null, '', location.pathname + location.search);
    if (validConfirmation) {
        try { sessionStorage.setItem('mnvtpEmailConfirmation', confirmation); } catch (_) { /* Fail closed; token no longer in URL. */ }
    }
    if (validInvitation) document.addEventListener('DOMContentLoaded', () => {
        const field = document.getElementById('mnvtp-code');
        if (field) field.value = invitation;
    }, {once: true});
})();
