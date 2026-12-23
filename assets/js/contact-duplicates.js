/**
 * Contacts → Duplicates (boss only): the merge popup and "Not duplicates".
 * Each group's data comes from dup_merge_payload() (includes/contact_duplicates.php);
 * saving is actions/contact_duplicates.php.
 */
(function () {
    'use strict';

    var list = document.querySelector('.dup-list');
    var modal = document.getElementById('dupModal');
    if (!list || !modal) return;
    var csrf = list.getAttribute('data-csrf') || '';
    var table = document.getElementById('dupCompare');
    var errorBox = document.getElementById('dupError');
    var confirmBtn = document.getElementById('dupConfirm');
    var current = null;

    function el(tag, attrs, text) {
        var n = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); });
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }

    function post(data) {
        var body = new URLSearchParams();
        body.append('csrf_token', csrf);
        Object.keys(data).forEach(function (k) {
            var v = data[k];
            if (Array.isArray(v)) v.forEach(function (x) { body.append(k + '[]', x); });
            else if (v && typeof v === 'object') Object.keys(v).forEach(function (c) { body.append(k + '[' + c + ']', v[c]); });
            else body.append(k, v);
        });
        return fetch('../actions/contact_duplicates.php', { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { success: false, error: 'Unexpected reply from the server' }; }); })
            .then(function (res) { if (!res.success) throw new Error(res.error || 'Something went wrong'); return res; });
    }

    function showError(msg) {
        errorBox.textContent = msg || '';
        errorBox.hidden = !msg;
    }

    function keepId() {
        var r = table.querySelector('input[name="dup-keep"]:checked');
        return r ? parseInt(r.value, 10) : current.keep;
    }

    // Choices follow the kept record until the boss picks something by hand.
    function applyDefaults() {
        var defaults = current.defaults[String(keepId())] || {};
        current.rows.forEach(function (row) {
            var pick = table.querySelector('input[name="dup-' + row.col + '"][data-manual]') ? null : defaults[row.col];
            if (pick === null || pick === undefined) return;
            var input = table.querySelector('input[name="dup-' + row.col + '"][value="' + pick + '"]');
            if (input) input.checked = true;
        });
        table.querySelectorAll('th[data-person]').forEach(function (th) {
            th.classList.toggle('is-kept', parseInt(th.getAttribute('data-person'), 10) === keepId());
        });
        summary();
    }

    function summary() {
        var keep = keepId();
        var kept = current.people.filter(function (p) { return p.id === keep; })[0];
        var others = current.people.filter(function (p) { return p.id !== keep; });
        var box = document.getElementById('dupSummary');
        box.textContent = '';
        box.appendChild(el('strong', {}, 'Keeps ' + kept.name + ' (#' + kept.id + ').'));
        box.appendChild(document.createTextNode(' Everything linked to ' + others.map(function (p) { return p.name + ' (#' + p.id + ')'; }).join(' and ') +
            ' moves onto it: notes, files, calls, emails, job links, tasks, ATS reports, alerts, workflow steps done and custom fields. ' +
            (others.length === 1 ? 'That record goes' : 'Those records go') + ' to the recycle bin.'));
        confirmBtn.textContent = 'Merge ' + current.people.length + ' contacts';
    }

    function build(data) {
        table.textContent = '';
        var thead = el('thead');
        var hr = el('tr');
        hr.appendChild(el('th', { scope: 'col' }, ''));
        data.people.forEach(function (p) {
            var th = el('th', { scope: 'col', 'data-person': String(p.id) });
            var label = el('label', { 'class': 'dup-keep' });
            var radio = el('input', { type: 'radio', name: 'dup-keep', value: String(p.id) });
            if (p.id === data.keep) radio.checked = true;
            label.appendChild(radio);
            var text = el('span');
            text.appendChild(el('strong', {}, p.name));
            text.appendChild(el('small', {}, '#' + p.id + (p.added ? ' · added ' + p.added : '')));
            text.appendChild(el('small', {}, p.linked));
            label.appendChild(text);
            th.appendChild(label);
            th.appendChild(el('span', { 'class': 'dup-keep__tag' }, 'Kept'));
            hr.appendChild(th);
        });
        thead.appendChild(hr);
        table.appendChild(thead);

        var tbody = el('tbody');
        if (!data.rows.length) {
            var tr = el('tr');
            tr.appendChild(el('td', { colspan: String(data.people.length + 1), 'class': 'dup-allsame' }, 'All the details are the same in every record.'));
            tbody.appendChild(tr);
        }
        data.rows.forEach(function (row) {
            var tr = el('tr');
            tr.appendChild(el('th', { scope: 'row' }, row.label));
            data.people.forEach(function (p) {
                var td = el('td');
                var value = row.values[String(p.id)] || '';
                var label = el('label', { 'class': 'dup-choice' + (value === '' ? ' is-empty' : '') });
                var radio = el('input', { type: 'radio', name: 'dup-' + row.col, value: String(p.id) });
                radio.addEventListener('change', function () { radio.setAttribute('data-manual', '1'); });
                label.appendChild(radio);
                label.appendChild(el('span', {}, value === '' ? 'Empty' : value));
                td.appendChild(label);
                tr.appendChild(td);
            });
            tbody.appendChild(tr);
        });
        table.appendChild(tbody);
        document.getElementById('dupSame').textContent = data.same > 0
            ? data.same + ' other detail' + (data.same === 1 ? ' is' : 's are') + ' the same in every record.' : '';
        table.querySelectorAll('input[name="dup-keep"]').forEach(function (r) { r.addEventListener('change', applyDefaults); });
        applyDefaults();
    }

    list.addEventListener('click', function (e) {
        var group = e.target.closest('.dup-group');
        if (!group) return;
        var data = JSON.parse(group.getAttribute('data-dup-group'));

        if (e.target.closest('[data-dup-merge]')) {
            current = data;
            current.el = group;
            showError('');
            confirmBtn.disabled = false;
            build(data);
            CrmModal.open(modal);
        }

        var ignore = e.target.closest('[data-dup-ignore]');
        if (ignore) {
            ignore.disabled = true;
            post({ op: 'ignore', ids: data.ids })
                .then(function () { removeGroup(group); })
                .catch(function (err) { ignore.disabled = false; alert(err.message); });
        }
    });

    function removeGroup(group) {
        group.classList.add('is-done');
        setTimeout(function () {
            group.remove();
            if (!list.querySelector('.dup-group')) window.location.reload();
        }, 250);
    }

    confirmBtn.addEventListener('click', function () {
        if (!current) return;
        var choice = {};
        current.rows.forEach(function (row) {
            var r = table.querySelector('input[name="dup-' + row.col + '"]:checked');
            if (r) choice[row.col] = r.value;
        });
        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Merging…';
        showError('');
        post({ op: 'merge', ids: current.ids, keep: keepId(), choice: choice })
            .then(function (res) {
                window.location.href = 'contact_preview.php?id=' + res.kept + '&merged=' + res.merged;
            })
            .catch(function (err) {
                showError(err.message);
                confirmBtn.disabled = false;
                summary();
            });
    });
})();
