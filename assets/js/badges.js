/**
 * New-badge pop-up (includes/badges_ui.php): opens on load, and "Nice!" marks
 * the badges as seen (actions/badges_seen.php) so it shows only once.
 */
(function () {
    'use strict';
    var modal = document.getElementById('badgeModal');
    if (!modal || !window.CrmModal) return;
    var sent = false;
    function seen() {
        if (sent) return;
        sent = true;
        var body = new FormData();
        body.append('csrf_token', modal.getAttribute('data-csrf') || '');
        fetch('../actions/badges_seen.php', { method: 'POST', body: body, credentials: 'same-origin' }).catch(function () {});
    }
    modal.addEventListener('crm-modal:close', seen);
    document.getElementById('badgeSeen').addEventListener('click', function () { window.CrmModal.close(modal); });
    setTimeout(function () { window.CrmModal.open(modal); }, 400);
})();
