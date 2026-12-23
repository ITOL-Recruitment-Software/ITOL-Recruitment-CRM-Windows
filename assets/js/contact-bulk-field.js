/**
 * Contacts: "Set field" in the selection bar (boss only). Sets one custom
 * field on every selected student at once (actions/custom_fields.php,
 * op=bulk). Markup: #selSetField and #setFieldModal in pages/contacts.php.
 * The input for each field type comes from custom-fields.js.
 */
(function () {
    'use strict';

    var openBtn = document.getElementById('selSetField');
    var modal = document.getElementById('setFieldModal');
    if (!openBtn || !modal || !window.CrmCustomFields) return;

    var fieldSel = document.getElementById('bfField');
    var holder = document.getElementById('bfValue');
    var errorEl = document.getElementById('bfError');
    var confirmBtn = document.getElementById('bfConfirm');
    var control = null;
    var ids = [];

    function selectedIds() {
        return Array.prototype.slice.call(document.querySelectorAll('.sel-row:checked')).map(function (b) { return b.value; });
    }

    function build() {
        var opt = fieldSel.options[fieldSel.selectedIndex];
        var field = JSON.parse(opt.getAttribute('data-field'));
        control = window.CrmCustomFields.input(field, '');
        control.id = 'bfInput';
        control.setAttribute('aria-labelledby', 'bfValueLabel');
        holder.textContent = '';
        holder.appendChild(control);
    }

    openBtn.addEventListener('click', function () {
        ids = selectedIds();
        if (!ids.length) return;
        document.getElementById('bfSubtitle').textContent = 'On ' + ids.length + ' selected student' + (ids.length === 1 ? '' : 's') + '.';
        errorEl.hidden = true;
        confirmBtn.disabled = false;
        confirmBtn.textContent = 'Set field';
        build();
        CrmModal.open(modal);
    });
    fieldSel.addEventListener('change', build);

    document.getElementById('bfForm').addEventListener('submit', function (e) {
        e.preventDefault();
        errorEl.hidden = true;
        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Saving…';
        var body = new URLSearchParams();
        body.append('op', 'bulk');
        body.append('csrf_token', modal.getAttribute('data-csrf') || '');
        body.append('field_id', fieldSel.value);
        window.CrmCustomFields.append(body, 'value', window.CrmCustomFields.value(control));
        ids.forEach(function (id) { body.append('contact_ids[]', id); });
        fetch('../actions/custom_fields.php', { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { success: false, error: 'Unexpected reply from the server' }; }); })
            .then(function (res) {
                if (!res.success) throw new Error(res.error || 'Could not save');
                confirmBtn.textContent = res.changed === 0 ? 'Nothing to change' : 'Changed ' + res.changed;
                setTimeout(function () { location.reload(); }, 600);
            })
            .catch(function (err) {
                errorEl.textContent = err.message;
                errorEl.hidden = false;
                confirmBtn.disabled = false;
                confirmBtn.textContent = 'Set field';
            });
    });
})();
