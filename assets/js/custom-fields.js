/**
 * "More details" card (includes/custom_fields_ui.php): edit a custom field in
 * place. Enter or Save stores it (actions/custom_fields.php), Esc or Cancel
 * puts it back. The server checks who may edit again.
 * "History" lists every change to the field on this student.
 *
 * window.CrmCustomFields.input(field, value) builds the input for a field;
 * the bulk edit popup on Contacts uses it too. .value(control) reads it back
 * (an array for "tick several").
 */
(function () {
    'use strict';

    function el(tag, attrs, text) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) { node.setAttribute(k, attrs[k]); });
        if (text) node.textContent = text;
        return node;
    }

    function parseMulti(value) {
        if (!value) return [];
        try {
            var list = JSON.parse(value);
            return Array.isArray(list) ? list.map(String) : [String(value)];
        } catch (e) {
            return [String(value)];
        }
    }

    var INPUT_TYPES = { date: 'date', number: 'text', email: 'email', phone: 'tel', url: 'url', text: 'text' };
    var PLACEHOLDERS = { url: 'https://…', email: 'name@example.com', phone: '07700 900123', number: '0' };

    function input(field, value) {
        var control;
        value = value == null ? '' : String(value);
        if (field.type === 'multi') {
            // A group of tick boxes; the picks are read with readValue().
            control = el('div', { 'class': 'cf-input cf-multi', role: 'group' });
            var picked = parseMulti(value);
            var uid = 'cfm' + Math.random().toString(36).slice(2, 8);
            field.options.concat(picked.filter(function (p) { return field.options.indexOf(p) === -1; })).forEach(function (o, i) {
                var id = uid + '-' + i;
                var wrap = el('label', { 'class': 'cf-multi__opt', 'for': id });
                var box = el('input', { type: 'checkbox', id: id, value: o });
                box.checked = picked.indexOf(o) !== -1;
                if (field.options.indexOf(o) === -1) box.disabled = !box.checked;
                wrap.appendChild(box);
                wrap.appendChild(el('span', {}, field.options.indexOf(o) === -1 ? o + ' (old choice)' : o));
                control.appendChild(wrap);
            });
        } else if (field.type === 'select' || field.type === 'yesno') {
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
        } else if (field.type === 'longtext') {
            control = el('textarea', { 'class': 'cf-input cf-input--long', rows: '4' });
            control.maxLength = field.max;
            control.value = value;
        } else {
            control = el('input', { 'class': 'cf-input', type: INPUT_TYPES[field.type] || 'text' });
            if (field.type === 'number') control.setAttribute('inputmode', 'decimal');
            if (field.type !== 'date') control.maxLength = field.max || 500;
            if (PLACEHOLDERS[field.type]) control.placeholder = PLACEHOLDERS[field.type];
            control.value = value;
        }
        control.setAttribute('aria-label', field.label);
        return control;
    }

    function readValue(control) {
        if (control.classList.contains('cf-multi')) {
            return Array.prototype.slice.call(control.querySelectorAll('input:checked')).map(function (b) { return b.value; });
        }
        return control.value;
    }

    function appendValue(body, name, value) {
        if (Array.isArray(value)) {
            if (!value.length) body.append(name, '');
            value.forEach(function (v) { body.append(name + '[]', v); });
        } else {
            body.append(name, value);
        }
    }

    window.CrmCustomFields = { input: input, value: readValue, append: appendValue };

    // The saved value on the card: links for web links, email and phone, chips for tick several.
    // Built with DOM calls (never as HTML), matching cf_value_html() in includes/custom_fields_ui.php.
    function showValue(target, field, value, display) {
        target.textContent = '';
        if (!display) { target.textContent = 'Not set'; return; }
        var link;
        if (field.type === 'url' && /^https?:\/\//i.test(value)) {
            link = el('a', { href: value, target: '_blank', rel: 'noopener noreferrer' }, value.replace(/^https?:\/\/(www\.)?/i, '').replace(/\/$/, ''));
        } else if (field.type === 'email') {
            link = el('a', { href: 'mailto:' + value }, value);
        } else if (field.type === 'phone') {
            link = el('a', { href: 'tel:' + value.replace(/[^0-9+]/g, '') }, value);
        }
        if (link) { target.appendChild(link); return; }
        if (field.type === 'multi') {
            parseMulti(value).forEach(function (c) { target.appendChild(el('span', { 'class': 'cf-chip' }, c)); });
            return;
        }
        target.textContent = display;
    }

    function setChanged(row, text) {
        var line = row.querySelector('.cf-changed');
        var btn = line.querySelector('.cf-history-btn');
        Array.prototype.slice.call(line.childNodes).forEach(function (n) { if (n !== btn) n.remove(); });
        line.insertBefore(document.createTextNode(text || ''), btn);
        if (btn) btn.hidden = !text;
        // A fresh change: the open history is out of date.
        var panel = row.querySelector('.cf-history');
        if (panel) { panel.hidden = true; panel.textContent = ''; panel.removeAttribute('data-loaded'); }
        if (btn) btn.setAttribute('aria-expanded', 'false');
    }

    function startEdit(row) {
        if (row.classList.contains('is-editing')) return;
        var field = JSON.parse(row.getAttribute('data-cf-field'));
        var card = row.closest('[data-cf-card]');
        var view = row.querySelector('.cf-view');
        var form = el('div', { 'class': 'cf-form' + (field.type === 'multi' || field.type === 'longtext' ? ' cf-form--stack' : '') });
        var control = input(field, row.getAttribute('data-value') || '');
        var save = el('button', { type: 'button', 'class': 'cf-btn cf-btn--save' }, 'Save');
        var cancel = el('button', { type: 'button', 'class': 'cf-btn' }, 'Cancel');
        var error = el('p', { 'class': 'cf-error', role: 'alert', hidden: '' });
        var buttons = el('div', { 'class': 'cf-form__btns' });
        buttons.appendChild(save);
        buttons.appendChild(cancel);
        form.appendChild(control);
        form.appendChild(buttons);
        row.classList.add('is-editing');
        view.hidden = true;
        view.after(form);
        form.after(error);
        (control.querySelector('input') || control).focus();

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
            appendValue(body, 'value', readValue(control));
            fetch('../actions/custom_fields.php', { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) { return r.json().catch(function () { return { success: false, error: 'Unexpected reply from the server' }; }); })
                .then(function (res) {
                    if (!res.success) throw new Error(res.error || 'Could not save');
                    row.setAttribute('data-value', res.value);
                    var shown = row.querySelector('.cf-value');
                    showValue(shown, field, res.value, res.display);
                    shown.classList.toggle('cf-value--empty', !res.display);
                    row.querySelector('.cf-edit').textContent = res.display ? 'Edit' : 'Add';
                    setChanged(row, res.changed || '');
                    row.classList.add('is-saved');
                    setTimeout(function () { row.classList.remove('is-saved'); }, 1400);
                    close();
                })
                .catch(function (err) {
                    error.textContent = err.message;
                    error.hidden = false;
                    save.disabled = false;
                    save.textContent = 'Save';
                    (control.querySelector('input') || control).focus();
                });
        }

        save.addEventListener('click', submit);
        cancel.addEventListener('click', close);
        form.addEventListener('keydown', function (e) {
            // Inside Edit contact the card sits in the main form: Enter must not submit it.
            // In a long text box Enter adds a line; Ctrl+Enter saves.
            if (e.key === 'Enter' && (e.target.tagName !== 'TEXTAREA' || e.ctrlKey || e.metaKey)) {
                if (e.target.tagName === 'BUTTON') return;
                e.preventDefault();
                submit();
            }
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
        });
    }

    function toggleHistory(btn) {
        var row = btn.closest('.cf-row');
        var panel = row.querySelector('.cf-history');
        var card = row.closest('[data-cf-card]');
        var field = JSON.parse(row.getAttribute('data-cf-field'));
        if (!panel.hidden) {
            panel.hidden = true;
            btn.setAttribute('aria-expanded', 'false');
            return;
        }
        panel.hidden = false;
        btn.setAttribute('aria-expanded', 'true');
        if (panel.getAttribute('data-loaded')) return;
        panel.textContent = 'Loading…';
        var url = '../actions/custom_fields.php?op=history&contact_id=' + encodeURIComponent(card.getAttribute('data-contact-id') || '') + '&field_id=' + field.id;
        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { success: false, error: 'Unexpected reply from the server' }; }); })
            .then(function (res) {
                if (!res.success) throw new Error(res.error || 'Could not load the history');
                panel.textContent = '';
                if (!res.history.length) {
                    panel.appendChild(el('p', { 'class': 'cf-history__empty' }, 'No changes recorded yet. Changes are recorded from v1.0.4 on.'));
                } else {
                    var list = el('ol', { 'class': 'cf-history__list' });
                    res.history.forEach(function (h) {
                        var li = el('li');
                        var what = el('span', { 'class': 'cf-history__what' });
                        if (h.old === '') {
                            what.appendChild(el('strong', {}, h['new'] || 'Not set'));
                        } else {
                            what.appendChild(el('s', {}, h.old));
                            what.appendChild(document.createTextNode(' → '));
                            what.appendChild(el('strong', {}, h['new'] === '' ? 'Cleared' : h['new']));
                        }
                        li.appendChild(what);
                        li.appendChild(el('span', { 'class': 'cf-history__who' }, h.at + (h.by ? ' · ' + h.by : '')));
                        list.appendChild(li);
                    });
                    panel.appendChild(list);
                }
                panel.setAttribute('data-loaded', '1');
            })
            .catch(function (err) {
                panel.textContent = err.message;
            });
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.cf-edit');
        if (btn) startEdit(btn.closest('.cf-row'));
        var hist = e.target.closest('.cf-history-btn');
        if (hist) toggleHistory(hist);
    });
})();
