/**
 * Student page: "Message" opens #msgModal with the message templates
 * (Settings → Workflow & messages) already filled in for this student
 * (includes/message_templates.php, embedded as JSON in #msgTemplates).
 * The text can be changed, copied, or opened in the email app. Nothing is
 * sent by the CRM. Built with DOM calls only (textContent, value).
 */
(function () {
    'use strict';

    var modal = document.getElementById('msgModal');
    var data = document.getElementById('msgTemplates');
    if (!modal || !data) return;
    var templates = [];
    try { templates = JSON.parse(data.textContent || '[]'); } catch (e) { return; }
    if (!templates.length) return;

    var pick = document.getElementById('msgPick');
    var subject = document.getElementById('msgSubject');
    var subjectWrap = document.getElementById('msgSubjectWrap');
    var body = document.getElementById('msgBody');
    var warn = document.getElementById('msgWarn');
    var done = document.getElementById('msgDone');
    var mail = document.getElementById('msgMail');
    var copyBtn = document.getElementById('msgCopy');
    var email = modal.getAttribute('data-email') || '';

    templates.forEach(function (t, i) {
        var o = document.createElement('option');
        o.value = String(i);
        o.textContent = t.name;
        pick.appendChild(o);
    });

    function show() {
        var t = templates[parseInt(pick.value, 10) || 0];
        subject.value = t.subject || '';
        subjectWrap.style.display = t.subject ? '' : 'none';
        body.value = t.body || '';
        var notes = [];
        if (t.missing && t.missing.length) notes.push('No ' + t.missing.join(', ') + ' for this student, so ' + (t.missing.length === 1 ? 'it is' : 'they are') + ' left blank.');
        if (t.unknown && t.unknown.length) notes.push(t.unknown.join(', ') + ' ' + (t.unknown.length === 1 ? "isn't a fill-in, so it is" : "aren't fill-ins, so they are") + ' left as typed.');
        warn.textContent = notes.join(' ');
        warn.hidden = notes.length === 0;
        done.hidden = true;
        updateMail();
    }

    function updateMail() {
        mail.hidden = !email;
        if (email) {
            mail.href = 'mailto:' + encodeURIComponent(email).replace(/%40/g, '@')
                + '?subject=' + encodeURIComponent(subject.value) + '&body=' + encodeURIComponent(body.value);
        }
    }

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            var ok = false;
            try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
            document.body.removeChild(ta);
            if (ok) { resolve(); } else { reject(new Error('copy failed')); }
        });
    }

    pick.addEventListener('change', show);
    subject.addEventListener('input', updateMail);
    body.addEventListener('input', updateMail);
    copyBtn.addEventListener('click', function () {
        copyText(body.value).then(function () {
            done.textContent = 'Copied. Paste it into your email, LinkedIn or WhatsApp.';
            done.hidden = false;
        }, function () {
            body.focus();
            body.select();
            done.textContent = 'Press Ctrl+C to copy the selected text.';
            done.hidden = false;
        });
    });
    document.querySelectorAll('[data-msg-open]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            show();
            CrmModal.open(modal);
        });
    });
})();
