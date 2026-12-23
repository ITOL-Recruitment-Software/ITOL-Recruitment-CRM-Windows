/**
 * "More details" card (includes/custom_fields_ui.php): edit a custom field in
 * place. Enter or Save stores it (actions/custom_fields.php), Esc or Cancel
 * puts it back. The server checks who may edit again.
 */
(function () {
    'use strict';

    function el(tag, attrs, text) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) { node.setAttribute(k, attrs[k]); });
        if (text) node.textContent = text;
        return node;
    }

    function input(field, value) {
        var control;
        if (field.type === 'select' || field.type === 'yesno') {
            control = el('select', { 'class': 'cf-input' });
            var choices = field.type === 'yesno' ? [['1', 'Yes'], ['0', 'No']] : field.options.map(function (o) { return [o, o]; });
            control.appendChild(el('option', { value: '' }, 'Not set'));
            choices.forEach(function (c) {
                var opt = el('option', { value: c[0] }, c[1]);
                if (c[0] === value) opt.selected = true;
                control.appendChild(opt);
            });
            // A value no longer in the list stays visible until changed.
            if (value !== '' && field.type === 'select' && field.options.indexOf(value) === -1) {
                var old = el('option', { value: value }, value + ' (old choice)');
                old.selected = true;
                control.appendChild(old);
            }
        } else {
            control = el('input', { 'class': 'cf-input', type: field.type === 'date' ? 'date' : 'text' });
            if (field.type === 'text') control.maxLength = field.max;
            control.value = value;
        }
        control.setAttribute('aria-label', field.label);
        return control;
    }

    function startEdit(row) {
        if (row.classList.contains('is-editing')) return;
        var field = JSON.parse(row.getAttribute('data-cf-field'));
        var card = row.closest('[data-cf-card]');
        var view = row.querySelector('.cf-view');
        var form = el('div', { 'class': 'cf-form' });
        var control = input(field, row.getAttribute('data-value') || '');
        var save = el('button', { type: 'button', 'class': 'cf-btn cf-btn--save' }, 'Save');
        var cancel = el('button', { type: 'button', 'class': 'cf-btn' }, 'Cancel');
        var error = el('p', { 'class': 'cf-error', role: 'alert', hidden: '' });
        form.appendChild(control);
        form.appendChild(save);
        form.appendChild(cancel);
        row.classList.add('is-editing');
        view.hidden = true;
        view.after(form);
        form.after(error);
        control.focus();

        function close() {
            form.remove();
            error.remove();
            view.hidden = false;
            row.classList.remove('is-editing');
            row.querySelector('.cf-edit').focus();
        }

        function submit() {
            save.disabled = true;
            save.textContent = 'Saving…';
            error.hidden = true;
            var body = new URLSearchParams();
            body.append('csrf_token', card.getAttribute('data-csrf') || '');
            body.append('contact_id', card.getAttribute('data-contact-id') || '');
            body.append('field_id', String(field.id));
            body.append('value', control.value);
            fetch('../actions/custom_fields.php', { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) { return r.json().catch(function () { return { success: false, error: 'Unexpected reply from the server' }; }); })
                .then(function (res) {
                    if (!res.success) throw new Error(res.error || 'Could not save');
                    row.setAttribute('data-value', res.value);
                    var shown = row.querySelector('.cf-value');
                    shown.textContent = res.display || 'Not set';
                    shown.classList.toggle('cf-value--empty', !res.display);
                    row.querySelector('.cf-edit').textContent = res.display ? 'Edit' : 'Add';
                    row.querySelector('.cf-changed').textContent = res.changed || '';
                    row.classList.add('is-saved');
                    setTimeout(function () { row.classList.remove('is-saved'); }, 1400);
                    close();
                })
                .catch(function (err) {
                    error.textContent = err.message;
                    error.hidden = false;
                    save.disabled = false;
                    save.textContent = 'Save';
                    control.focus();
                });
        }

        save.addEventListener('click', submit);
        cancel.addEventListener('click', close);
        control.addEventListener('keydown', function (e) {
            // Inside Edit contact the card sits in the main form: Enter must not submit it.
            if (e.key === 'Enter') { e.preventDefault(); submit(); }
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
        });
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.cf-edit');
        if (btn) startEdit(btn.closest('.cf-row'));
    });
})();
