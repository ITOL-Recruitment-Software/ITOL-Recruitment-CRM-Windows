/**
 * Contacts → Recycle bin (boss accounts): select entries, then Restore or
 * Delete forever, each confirmed in #binModal. The server checks the role
 * again (actions/contact_bin.php).
 */
(function () {
    'use strict';

    var bar = document.getElementById('binBar');
    var modal = document.getElementById('binModal');
    if (!bar || !modal) return;

    var errorEl = document.getElementById('binError');
    var confirmBtn = document.getElementById('binConfirm');
    var pending = { op: '', ids: [] };

    function rows() { return Array.prototype.slice.call(document.querySelectorAll('.bin-row')); }
    function selected() { return rows().filter(function (box) { return box.checked; }).map(function (box) { return box.value; }); }
    function nameOf(id) {
        var tr = document.querySelector('tr[data-bin-id="' + id + '"]');
        return (tr && tr.getAttribute('data-bin-name')) || ('Entry ' + id);
    }

    function refresh() {
        var boxes = rows();
        var on = 0;
        boxes.forEach(function (box) {
            if (box.checked) on++;
            var tr = box.closest('tr');
            if (tr) tr.classList.toggle('is-selected', box.checked);
        });
        var all = document.querySelector('.bin-all');
        if (all) {
            all.checked = boxes.length > 0 && on === boxes.length;
            all.indeterminate = on > 0 && on < boxes.length;
        }
        document.getElementById('binCount').textContent = on + ' selected';
        bar.hidden = on === 0;
    }

    document.addEventListener('change', function (e) {
        if (e.target.classList.contains('bin-all')) {
            rows().forEach(function (box) { box.checked = e.target.checked; });
            refresh();
        } else if (e.target.classList.contains('bin-row')) {
            refresh();
        }
    });

    document.addEventListener('click', function (e) {
        var cell = e.target.closest('.bin-table td.sel-col');
        if (cell && e.target.tagName !== 'INPUT') {
            var box = cell.querySelector('.bin-row');
            if (box) { box.checked = !box.checked; refresh(); }
        }
        var restore = e.target.closest('[data-bin-restore]');
        if (restore) ask('restore', [restore.getAttribute('data-bin-restore')]);
        var purge = e.target.closest('[data-bin-purge]');
        if (purge) ask('purge', [purge.getAttribute('data-bin-purge')]);
    });

    document.getElementById('binClear').addEventListener('click', function () {
        rows().forEach(function (box) { box.checked = false; });
        refresh();
    });
    document.getElementById('binRestore').addEventListener('click', function () { ask('restore', selected()); });
    document.getElementById('binPurge').addEventListener('click', function () { ask('purge', selected()); });

    function label(op, n) {
        var what = n === 1 ? 'contact' : n + ' contacts';
        return op === 'restore' ? 'Restore ' + what : 'Delete ' + what + ' forever';
    }

    function ask(op, ids) {
        if (!ids.length) return;
        pending = { op: op, ids: ids };
        document.getElementById('binTitle').textContent = label(op, ids.length);
        document.getElementById('binSubtitle').textContent = op === 'restore'
            ? 'They go back to Contacts with their notes and files.'
            : 'This can\u2019t be undone. Their notes and files are removed too.';
        var list = document.getElementById('binNames');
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
        confirmBtn.textContent = label(op, ids.length);
        confirmBtn.className = 'crm-btn ' + (op === 'restore' ? 'crm-btn--primary' : 'crm-btn--danger');
        confirmBtn.disabled = false;
        errorEl.hidden = true;
        CrmModal.open(modal);
        setTimeout(function () { modal.querySelector('.crm-btn--ghost').focus(); }, 40);
    }

    confirmBtn.addEventListener('click', function () {
        if (!pending.ids.length) return;
        confirmBtn.disabled = true;
        confirmBtn.textContent = pending.op === 'restore' ? 'Restoring\u2026' : 'Deleting\u2026';
        var body = new URLSearchParams();
        body.append('csrf_token', modal.getAttribute('data-csrf') || '');
        body.append('op', pending.op);
        pending.ids.forEach(function (id) { body.append('ids[]', id); });
        fetch('../actions/contact_bin.php', { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { success: false, error: 'Unexpected reply from the server' }; }); })
            .then(function (res) {
                if (!res.success) throw new Error(res.error || 'Something went wrong');
                if (res.skipped && res.skipped.length) {
                    window.alert('Not restored, because a contact with the same record already exists: ' + res.skipped.join(', '));
                }
                window.location.reload();
            })
            .catch(function (err) {
                errorEl.textContent = err.message + '. Nothing was changed.';
                errorEl.hidden = false;
                confirmBtn.disabled = false;
                confirmBtn.textContent = 'Try again';
            });
    });

    refresh();
})();
