/**
 * Contacts table: select rows and delete them (boss accounts).
 * Markup in pages/contacts.php: .sel-all / .sel-row checkboxes, a Delete
 * button per row ([data-delete-one]), #selBar and #deleteContactsModal.
 * The server checks the role again (actions/delete_contacts.php).
 */
(function () {
    'use strict';

    var bar = document.getElementById('selBar');
    var modal = document.getElementById('deleteContactsModal');
    if (!bar || !modal) return;

    var countEl = document.getElementById('selCount');
    var errorEl = document.getElementById('dcError');
    var confirmBtn = document.getElementById('dcConfirm');
    var pending = [];

    function rows() { return Array.prototype.slice.call(document.querySelectorAll('.sel-row')); }
    function selected() { return rows().filter(function (box) { return box.checked; }); }
    function nameOf(id) {
        var tr = document.querySelector('tr[data-contact-id="' + id + '"]');
        return (tr && tr.getAttribute('data-contact-name')) || ('Contact ' + id);
    }

    function refresh() {
        var picked = selected();
        rows().forEach(function (box) {
            var tr = box.closest('tr');
            if (tr) tr.classList.toggle('is-selected', box.checked);
        });
        document.querySelectorAll('.sel-all').forEach(function (all) {
            var table = all.closest('table');
            var boxes = table ? table.querySelectorAll('.sel-row') : [];
            var on = table ? table.querySelectorAll('.sel-row:checked').length : 0;
            all.checked = boxes.length > 0 && on === boxes.length;
            all.indeterminate = on > 0 && on < boxes.length;
        });
        countEl.textContent = picked.length + ' selected';
        bar.hidden = picked.length === 0;
    }

    document.addEventListener('change', function (e) {
        var t = e.target;
        if (t.classList.contains('sel-all')) {
            var table = t.closest('table');
            if (table) table.querySelectorAll('.sel-row').forEach(function (box) { box.checked = t.checked; });
            refresh();
        } else if (t.classList.contains('sel-row')) {
            refresh();
        }
    });

    // Clicking the checkbox cell (not only the small box) toggles the row.
    document.addEventListener('click', function (e) {
        var cell = e.target.closest('td.sel-col');
        if (cell && e.target.tagName !== 'INPUT') {
            var box = cell.querySelector('.sel-row');
            if (box) { box.checked = !box.checked; refresh(); }
        }
        var one = e.target.closest('[data-delete-one]');
        if (one) ask([one.getAttribute('data-delete-one')]);
    });

    document.getElementById('selClear').addEventListener('click', function () {
        rows().forEach(function (box) { box.checked = false; });
        refresh();
    });
    document.getElementById('selDelete').addEventListener('click', function () {
        ask(selected().map(function (box) { return box.value; }));
    });

    function ask(ids) {
        if (!ids.length) return;
        pending = ids;
        var many = ids.length > 1;
        document.getElementById('dcTitle').textContent = many ? 'Delete ' + ids.length + ' contacts' : 'Delete contact';
        document.getElementById('dcText').textContent = many
            ? 'These ' + ids.length + ' contacts will be deleted:'
            : 'This contact will be deleted:';
        var list = document.getElementById('dcNames');
        list.textContent = '';
        ids.slice(0, 12).forEach(function (id) {
            var li = document.createElement('li');
            li.textContent = nameOf(id);
            list.appendChild(li);
        });
        if (ids.length > 12) {
            var more = document.createElement('li');
            more.textContent = 'and ' + (ids.length - 12) + ' more';
            list.appendChild(more);
        }
        confirmBtn.textContent = many ? 'Delete ' + ids.length + ' contacts' : 'Delete contact';
        confirmBtn.disabled = false;
        errorEl.hidden = true;
        CrmModal.open(modal);
        setTimeout(function () { document.querySelector('#deleteContactsModal .crm-btn--ghost').focus(); }, 40);
    }

    confirmBtn.addEventListener('click', function () {
        if (!pending.length) return;
        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Deleting…';
        var body = new URLSearchParams();
        body.append('csrf_token', modal.getAttribute('data-csrf') || '');
        pending.forEach(function (id) { body.append('ids[]', id); });
        fetch('../actions/delete_contacts.php', { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { success: false, error: 'Unexpected reply from the server' }; }); })
            .then(function (res) {
                if (!res.success) throw new Error(res.error || 'Could not delete');
                window.location.reload();
            })
            .catch(function (err) {
                errorEl.textContent = err.message + '. Nothing was deleted.';
                errorEl.hidden = false;
                confirmBtn.disabled = false;
                confirmBtn.textContent = 'Try again';
            });
    });

    refresh();
})();
