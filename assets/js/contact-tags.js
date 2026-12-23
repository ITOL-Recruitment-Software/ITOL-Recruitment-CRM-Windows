/**
 * Tags on students (actions/contact_tags.php).
 *
 * - Student page: the "Tags" button opens #tagEditModal; ticking tags and
 *   saving updates the chips in [data-tag-chips] without reloading.
 * - Contacts: "Tag" in the selection bar (boss) opens #bulkTagModal to add or
 *   remove one tag on every selected student.
 * Built with DOM calls only (createElement and textContent).
 */
(function () {
    'use strict';

    function post(body) {
        return fetch('../actions/contact_tags.php', { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { success: false, error: 'Unexpected reply from the server' }; }); })
            .then(function (res) {
                if (!res.success) throw new Error(res.error || 'Could not save the tags');
                return res;
            });
    }

    function showError(el, msg) {
        el.textContent = msg;
        el.hidden = !msg;
    }

    // ── Student page ─────────────────────────────────────────────
    var editModal = document.getElementById('tagEditModal');
    var chips = document.querySelector('[data-tag-chips]');
    if (editModal && chips) {
        var form = document.getElementById('teForm');
        var err = document.getElementById('teError');
        var save = document.getElementById('teSave');
        document.querySelectorAll('[data-tag-edit]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                showError(err, '');
                save.disabled = false;
                save.textContent = 'Save tags';
                CrmModal.open(editModal);
            });
        });
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            showError(err, '');
            save.disabled = true;
            save.textContent = 'Saving…';
            var body = new URLSearchParams();
            body.append('op', 'set');
            body.append('csrf_token', editModal.getAttribute('data-csrf') || '');
            body.append('contact_id', editModal.getAttribute('data-contact') || '');
            form.querySelectorAll('input[name="te_tag"]:checked').forEach(function (b) { body.append('tag_ids[]', b.value); });
            post(body).then(function (res) {
                chips.textContent = '';
                res.tags.forEach(function (t) {
                    var c = document.createElement('span');
                    c.className = 'crm-chip crm-chip--tag crm-chip--' + t.colour;
                    c.textContent = t.name;
                    chips.appendChild(c);
                });
                var empty = document.querySelector('[data-tag-empty]');
                if (empty) empty.hidden = res.tags.length > 0;
                CrmModal.close(editModal);
            }).catch(function (e2) {
                showError(err, e2.message);
                save.disabled = false;
                save.textContent = 'Save tags';
            });
        });
    }

    // ── Contacts: bulk ───────────────────────────────────────────
    var bulkBtn = document.getElementById('selTag');
    var bulkModal = document.getElementById('bulkTagModal');
    if (bulkBtn && bulkModal) {
        var bErr = document.getElementById('btError');
        var bOk = document.getElementById('btConfirm');
        var ids = [];
        bulkBtn.addEventListener('click', function () {
            ids = Array.prototype.slice.call(document.querySelectorAll('.sel-row:checked')).map(function (b) { return b.value; });
            if (!ids.length) return;
            document.getElementById('btSubtitle').textContent = 'On ' + ids.length + ' selected student' + (ids.length === 1 ? '' : 's') + '.';
            showError(bErr, '');
            bOk.disabled = false;
            bOk.textContent = 'Apply';
            CrmModal.open(bulkModal);
        });
        document.getElementById('btForm').addEventListener('submit', function (e) {
            e.preventDefault();
            var tag = bulkModal.querySelector('input[name="bt_tag"]:checked');
            var mode = bulkModal.querySelector('input[name="bt_mode"]:checked');
            if (!tag) return showError(bErr, 'Pick a tag.');
            bOk.disabled = true;
            bOk.textContent = 'Saving…';
            var body = new URLSearchParams();
            body.append('op', 'bulk');
            body.append('csrf_token', bulkModal.getAttribute('data-csrf') || '');
            body.append('tag_id', tag.value);
            body.append('mode', mode ? mode.value : 'add');
            ids.forEach(function (id) { body.append('contact_ids[]', id); });
            post(body).then(function (res) {
                bOk.textContent = res.changed === 0 ? 'Nothing to change' : 'Changed ' + res.changed;
                setTimeout(function () { location.reload(); }, 600);
            }).catch(function (e2) {
                showError(bErr, e2.message);
                bOk.disabled = false;
                bOk.textContent = 'Apply';
            });
        });
    }
})();
