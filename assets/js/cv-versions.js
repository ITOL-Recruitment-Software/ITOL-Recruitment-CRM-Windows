/**
 * Student page: CV versions (includes/cv_versions.php, actions/cv_versions.php).
 * Mark as CV, Make current, Remove, and Compare two versions. DOM calls only.
 */
(function () {
    'use strict';

    var card = document.getElementById('cvVersions');
    if (!card) return;
    var contactId = card.getAttribute('data-contact');
    var status = document.getElementById('cvStatus');

    function say(text, isError) {
        status.textContent = text;
        status.classList.toggle('is-error', !!isError);
        status.hidden = !text;
    }

    function send(op, fileId, btn) {
        var body = new FormData();
        body.append('op', op);
        body.append('contact_id', contactId);
        body.append('file_id', fileId);
        body.append('csrf_token', typeof CSRF_TOKEN !== 'undefined' ? CSRF_TOKEN : '');
        if (btn) btn.disabled = true;
        fetch('../actions/cv_versions.php', { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) throw new Error(data.error || 'Could not save.');
                say(data.message, false);
                setTimeout(function () { location.reload(); }, 600);
            })
            .catch(function (err) {
                say(err.message || 'Could not save. Please try again.', true);
                if (btn) btn.disabled = false;
            });
    }

    document.querySelectorAll('[data-cv-op]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var op = btn.getAttribute('data-cv-op');
            if (op === 'unmark' && !window.confirm('Stop treating this file as a CV? The file itself stays on the student.')) return;
            send(op, btn.getAttribute('data-file'), btn);
        });
    });

    var compare = document.getElementById('cvCompareBtn');
    if (compare) {
        var picks = Array.prototype.slice.call(card.querySelectorAll('.cv-pick'));
        var update = function () {
            var on = picks.filter(function (p) { return p.checked; });
            compare.disabled = on.length !== 2;
            picks.forEach(function (p) {
                if (!p.checked && !p.hasAttribute('title')) p.disabled = on.length >= 2;
            });
        };
        picks.forEach(function (p) { p.addEventListener('change', update); });
        compare.addEventListener('click', function () {
            var on = picks.filter(function (p) { return p.checked; })
                .sort(function (a, b) { return Number(a.getAttribute('data-version')) - Number(b.getAttribute('data-version')); });
            if (on.length !== 2) return;
            location.href = 'cv_compare.php?id=' + encodeURIComponent(contactId) + '&a=' + encodeURIComponent(on[0].value) + '&b=' + encodeURIComponent(on[1].value);
        });
        update();
    }
})();
