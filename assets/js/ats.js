/*!
 * ITOL Recruitment CRM - ATS workspace UI
 * Step 1 Candidate & CV  →  Step 2 Job  →  Step 3 Report (tabs)
 *
 * All text from CVs, job adverts, the database and the AI is inserted with
 * textContent (never innerHTML) so it cannot run as code.
 */
(function () {
    'use strict';

    const CFG = window.ATS_CONFIG || {};
    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

    const state = {
        step: 1,
        contact: null,          // {id, name, email, course, ...}
        files: [],
        reports: [],
        reportsAvailable: false,
        cvSource: '',           // file name or "Pasted text"
        cvFileId: null,         // the student's file the CV text came from (CV versions)
        report: null,
        savedMeta: null,        // when viewing a saved report
        saving: false,
    };

    // ── DOM helper ──────────────────────────────────────────────────────
    function el(tag, attrs, ...children) {
        const node = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs || {})) {
            if (v === null || v === undefined || v === false) continue;
            if (k === 'class') node.className = v;
            else if (k === 'text') node.textContent = v;
            else if (k.startsWith('on') && typeof v === 'function') node.addEventListener(k.slice(2), v);
            else node.setAttribute(k, v === true ? '' : String(v));
        }
        for (const child of children.flat()) {
            if (child === null || child === undefined || child === false) continue;
            node.appendChild(typeof child === 'string' || typeof child === 'number' ? document.createTextNode(String(child)) : child);
        }
        return node;
    }

    function toast(msg, ok = true) {
        const t = $('#toast');
        t.textContent = msg;
        t.className = 'show ' + (ok ? 'ok' : 'err');
        clearTimeout(toast.timer);
        toast.timer = setTimeout(() => { t.className = ''; }, 3600);
    }

    async function api(url, options = {}) {
        const res = await fetch(url, { credentials: 'same-origin', ...options });
        let data = null;
        try { data = await res.json(); } catch { /* not JSON */ }
        if (!res.ok || !data || data.success === false) {
            throw new Error((data && data.error) || `Request failed (${res.status})`);
        }
        return data;
    }

    function post(url, fields) {
        const body = new URLSearchParams({ ...fields, csrf_token: CFG.csrfToken });
        return api(url, { method: 'POST', headers: { 'X-CSRF-Token': CFG.csrfToken }, body });
    }

    function formatDate(value) {
        const d = new Date(String(value).replace(' ', 'T'));
        return isNaN(d) ? String(value || '') : d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
    }

    const VERDICT_CLASS = { shortlist: 'v-shortlist', coach: 'v-coach', not_ready: 'v-not-ready' };
    const VERDICT_LABEL = { shortlist: 'Shortlist', coach: 'Coach first', not_ready: 'Not ready' };

    // ── Steps ───────────────────────────────────────────────────────────
    function goToStep(n) {
        if (n === 2 && !cvText()) { toast('Add the candidate\'s CV first.', false); return; }
        if (n === 3 && !state.report) return;
        state.step = n;
        $$('.ats-step-panel').forEach(p => { p.hidden = Number(p.dataset.step) !== n; });
        $$('.ats-stepper li').forEach(li => {
            const s = Number(li.dataset.step);
            li.classList.toggle('active', s === n);
            li.classList.toggle('done', s < n || (s === 3 && !!state.report && n !== 3));
            const btn = $('button', li);
            btn.disabled = s === 3 ? !state.report : (s === 2 && !cvText());
            btn.setAttribute('aria-current', s === n ? 'step' : 'false');
        });
        const scroller = document.querySelector('.main-content');
        if (scroller) scroller.scrollTo({ top: 0, behavior: 'smooth' });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    // ── Step 1: candidate search ────────────────────────────────────────
    let searchTimer = null;
    function onSearchInput(e) {
        const q = e.target.value.trim();
        clearTimeout(searchTimer);
        const box = $('#ats-search-results');
        if (q.length < 2) { box.hidden = true; box.replaceChildren(); return; }
        searchTimer = setTimeout(async () => {
            try {
                const data = await api('../actions/ats_contacts.php?q=' + encodeURIComponent(q));
                box.replaceChildren(...(data.contacts.length ? data.contacts.map(c =>
                    el('button', { type: 'button', class: 'ats-result', role: 'option', onclick: () => selectContact(c.id).catch(() => {}) },
                        el('strong', { text: c.name || '(no name)' }),
                        el('span', { text: [c.email, c.course].filter(Boolean).join(' · ') }))
                ) : [el('div', { class: 'ats-result-empty', text: 'No candidates found.' })]));
                box.hidden = false;
            } catch (err) {
                box.replaceChildren(el('div', { class: 'ats-result-empty', text: err.message }));
                box.hidden = false;
            }
        }, 250);
    }

    async function selectContact(id, { autoload = true } = {}) {
        $('#ats-search-results').hidden = true;
        $('#ats-search').value = '';
        try {
            const data = await api('../actions/ats_contacts.php?contact_id=' + encodeURIComponent(id));
            state.contact = data.contact;
            state.files = data.files;
            state.reports = data.reports;
            state.reportsAvailable = data.reports_available;
            renderCandidate();
            // Load a CV automatically: the one asked for (?file_id=), else the
            // current CV version, else the most likely looking file.
            const wanted = Number(new URLSearchParams(location.search).get('file_id')) || 0;
            const cv = state.files.find(f => f.id === wanted) || state.files.find(f => f.is_current)
                || state.files.find(f => f.looks_like_cv) || state.files[0];
            if (autoload && cv && (!cvText() || wanted)) loadContactFile(cv);
        } catch (err) {
            toast(err.message, false);
            $('#ats-candidate').replaceChildren(el('div', { class: 'ats-callout warn', role: 'alert' },
                err.message));
            throw err;
        }
    }

    function clearContact() {
        state.contact = null; state.files = []; state.reports = [];
        renderCandidate();
    }

    function renderCandidate() {
        const box = $('#ats-candidate');
        const files = $('#ats-files');
        const history = $('#ats-history');
        $('#ats-search-wrap').hidden = !!state.contact;

        if (!state.contact) {
            box.replaceChildren(el('p', { class: 'ats-muted' },
                'Search for the candidate to load their CV and save the report to their record. ',
                'You can also upload or paste a CV without linking a candidate (the report can then only be printed).'));
            files.replaceChildren();
            history.replaceChildren(el('p', { class: 'ats-muted', text: 'Select a candidate to see their previous checks.' }));
            return;
        }

        const c = state.contact;
        box.replaceChildren(el('div', { class: 'ats-candidate-chip' },
            el('div', { class: 'ats-avatar', text: (c.name || '?').trim().charAt(0).toUpperCase() }),
            el('div', { class: 'ats-candidate-meta' },
                el('strong', { text: c.name || '(no name)' }),
                el('span', { text: [c.email, c.course].filter(Boolean).join(' · ') })),
            el('a', { class: 'ats-link', href: 'contact_preview.php?id=' + encodeURIComponent(c.id), text: 'Open record' }),
            el('button', { type: 'button', class: 'ats-btn ats-btn-ghost ats-btn-sm', onclick: clearContact }, 'Change')));

        if (state.files.length) {
            files.replaceChildren(
                el('div', { class: 'ats-label', text: 'CVs on the candidate\'s record' }),
                ...state.files.map(f => el('button', { type: 'button', class: 'ats-file', onclick: () => loadContactFile(f) },
                    el('span', { class: 'ats-file-name', text: (f.cv_version ? 'v' + f.cv_version + (f.is_current ? ' (current) · ' : ' · ') : '') + f.name }),
                    el('span', { class: 'ats-file-date', text: f.uploaded_at ? formatDate(f.uploaded_at) : '' }),
                    el('span', { class: 'ats-file-action', text: 'Load' }))));
        } else {
            files.replaceChildren(el('p', { class: 'ats-muted', text: 'No CV files on this record yet. Upload or paste the CV below.' }));
        }

        if (!state.reportsAvailable) {
            history.replaceChildren(el('p', { class: 'ats-muted', text: 'Saving reports is not set up yet (database table missing). Reports can still be printed.' }));
        } else if (!state.reports.length) {
            history.replaceChildren(el('p', { class: 'ats-muted', text: 'No previous ATS checks for this candidate.' }));
        } else {
            history.replaceChildren(...state.reports.map(r => el('a', { class: 'ats-history-item', href: '?report=' + encodeURIComponent(r.id) },
                el('span', { class: 'ats-history-score ' + (VERDICT_CLASS[r.verdict] || ''), text: String(r.overall_score) }),
                el('span', { class: 'ats-history-meta' },
                    el('strong', { text: r.job_title + (r.employer ? ' · ' + r.employer : '') }),
                    el('span', { text: formatDate(r.created_at) + ' · ' + (VERDICT_LABEL[r.verdict] || r.verdict) + ' · ' + r.created_by + (r.ai_used ? ' · AI' : '') + (r.cv_version ? ' · CV v' + r.cv_version : '') })))));
        }
    }

    // ── Step 1: CV text ─────────────────────────────────────────────────
    function cvText() { return $('#ats-cv-text').value.trim(); }

    function setCvText(text, source, fileId) {
        state.cvFileId = fileId || null;
        $('#ats-cv-text').value = text.replace(/\u00a0/g, ' ').replace(/[ \t]+\n/g, '\n').replace(/\n{3,}/g, '\n\n').trim();
        state.cvSource = source;
        updateCvStatus();
    }

    function updateCvStatus() {
        const words = (cvText().match(/\S+/g) || []).length;
        const status = $('#ats-cv-status');
        status.className = 'ats-cv-status' + (words === 0 ? '' : words < 120 ? ' warn' : ' ok');
        status.textContent = words === 0 ? 'No CV loaded yet.'
            : `${words} words${state.cvSource ? ' from ' + state.cvSource : ''}` + (words < 120 ? ' (very little text: if this is a scanned PDF, paste the text instead)' : '');
        $('#ats-next-1').disabled = words === 0;
        goToStepButtonsRefresh();
    }

    function goToStepButtonsRefresh() {
        $$('.ats-stepper li').forEach(li => {
            const s = Number(li.dataset.step);
            if (s === 2) $('button', li).disabled = !cvText();
        });
    }

    async function loadContactFile(file) {
        const status = $('#ats-cv-status');
        status.className = 'ats-cv-status';
        status.textContent = 'Reading ' + file.name + '…';
        try {
            const res = await fetch('../actions/download_file.php?id=' + encodeURIComponent(file.id), { credentials: 'same-origin' });
            if (!res.ok) throw new Error(res.status === 404 ? 'File not found on the server' : 'Could not download the file');
            const blob = await res.blob();
            const text = await extractText(new File([blob], file.name));
            setCvText(text, file.name, file.id);
            toast('CV loaded: ' + file.name);
        } catch (err) {
            updateCvStatus();
            toast(err.message, false);
        }
    }

    async function extractText(file) {
        const name = file.name.toLowerCase();
        if (name.endsWith('.txt')) return file.text();
        if (name.endsWith('.pdf')) {
            if (!window.pdfjsLib) throw new Error('PDF reader did not load. Check the internet connection, or paste the text.');
            const pdf = await window.pdfjsLib.getDocument({ data: await file.arrayBuffer() }).promise;
            let text = '';
            for (let i = 1; i <= pdf.numPages; i++) {
                const content = await (await pdf.getPage(i)).getTextContent();
                // keep line breaks so bullets and dates stay on their own lines
                let lastY = null;
                for (const item of content.items) {
                    const y = item.transform ? item.transform[5] : null;
                    if (lastY !== null && y !== null && Math.abs(y - lastY) > 2) text += '\n';
                    text += item.str + (item.hasEOL ? '\n' : ' ');
                    lastY = y;
                }
                text += '\n';
            }
            if (!text.trim()) throw new Error('This PDF has no readable text (scanned image). Please paste the CV text.');
            return text;
        }
        if (name.endsWith('.docx')) {
            if (!window.mammoth) throw new Error('Word reader did not load. Check the internet connection, or paste the text.');
            const res = await window.mammoth.extractRawText({ arrayBuffer: await file.arrayBuffer() });
            if (!res.value.trim()) throw new Error('No text found in this Word file.');
            return res.value;
        }
        if (name.endsWith('.doc')) throw new Error('Old .doc files cannot be read in the browser. Save it as .docx or PDF, or paste the text.');
        throw new Error('Unsupported file type. Use PDF, DOCX or TXT.');
    }

    function setupDropZone() {
        const dz = $('#ats-drop');
        const input = $('#ats-file-input');
        const handle = async file => {
            if (!file) return;
            try { setCvText(await extractText(file), file.name); toast('CV read: ' + file.name); }
            catch (err) { toast(err.message, false); }
        };
        dz.addEventListener('click', () => input.click());
        dz.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); input.click(); } });
        dz.addEventListener('dragover', e => { e.preventDefault(); dz.classList.add('over'); });
        dz.addEventListener('dragleave', () => dz.classList.remove('over'));
        dz.addEventListener('drop', e => { e.preventDefault(); dz.classList.remove('over'); handle(e.dataTransfer.files[0]); });
        input.addEventListener('change', () => { handle(input.files[0]); input.value = ''; });
    }

    // ── Step 2: job ─────────────────────────────────────────────────────
    function updateJobPreview() {
        const jd = $('#ats-jd').value;
        const preview = $('#ats-jd-preview');
        if (jd.trim().length < 40) { preview.textContent = ''; return; }
        const reqs = window.AtsEngine._internal.extractRequirements(jd);
        const count = p => reqs.filter(r => r.priority === p).length;
        preview.textContent = `Found ${count('essential')} essential, ${count('desirable')} desirable and ${count('duty')} duty lines.`
            + (count('essential') === 0 ? ' Tip: include the "requirements" or "person specification" part of the advert.' : '');
    }

    async function runAnalysis() {
        const title = $('#ats-job-title').value.trim();
        const jd = $('#ats-jd').value.trim();
        if (!cvText()) { toast('Add the candidate\'s CV first.', false); goToStep(1); return; }
        if (!title) { toast('Enter the job title.', false); $('#ats-job-title').focus(); return; }
        if (jd.length < 80) { toast('Paste the full job description.', false); $('#ats-jd').focus(); return; }

        const btn = $('#ats-analyse');
        btn.disabled = true;
        btn.replaceChildren(el('span', { class: 'ats-spinner' }), ' Analysing…');
        try {
            const report = window.AtsEngine.analyse({
                cvText: cvText(),
                jdText: jd,
                jobTitle: title,
                employer: $('#ats-employer').value.trim(),
                candidateName: state.contact ? state.contact.name : '',
            });
            report.cvSource = state.cvSource;
            report.advisor = CFG.username || '';
            state.report = report;
            state.savedMeta = null;
            renderReport();
            goToStep(3);

            if (CFG.aiEnabled && $('#ats-use-ai').checked) {
                await runAi(report, jd);
            }
        } catch (err) {
            console.error(err);
            toast('Analysis failed: ' + err.message, false);
        } finally {
            btn.disabled = false;
            btn.replaceChildren('Analyse CV');
        }
    }

    async function runAi(report, jd) {
        const tab = $('#ats-tab-ai');
        tab.hidden = false;
        const panel = $('#ats-panel-ai');
        panel.replaceChildren(el('div', { class: 'ats-ai-loading' }, el('span', { class: 'ats-spinner' }),
            ' Getting AI insights (personal details are removed first)…'));
        try {
            const data = await post('../actions/ats_ai.php', {
                cv_text: cvText(),
                jd_text: jd,
                job_title: report.job.title,
                employer: report.job.employer,
                contact_id: state.contact ? state.contact.id : '',
                findings: JSON.stringify(window.AtsEngine.aiFindings(report)),
            });
            report.ai = data.ai;
            renderAi();
            toast('AI insights added.');
        } catch (err) {
            panel.replaceChildren(el('div', { class: 'ats-callout warn' }, err.message));
        }
    }

    // ── Step 3: report ──────────────────────────────────────────────────
    function scoreColour(v) { return v >= 70 ? 'good' : v >= 45 ? 'mid' : 'low'; }

    function renderReport() {
        const r = state.report;
        const name = r.candidate.name || (state.contact && state.contact.name) || 'Candidate (not linked)';

        // Header
        $('#ats-r-candidate').textContent = name;
        $('#ats-r-job').textContent = r.job.title + (r.job.employer ? ' · ' + r.job.employer : '');
        $('#ats-r-date').textContent = (state.savedMeta
            ? 'Saved ' + formatDate(state.savedMeta.created_at) + ' by ' + state.savedMeta.created_by
            : 'Checked ' + formatDate(r.createdAt)) + (r.cvSource ? ' · CV: ' + r.cvSource : '');
        const ring = $('#ats-r-ring');
        ring.className = 'ats-ring ' + scoreColour(r.score.overall);
        ring.style.setProperty('--p', r.score.overall);
        $('#ats-r-score').textContent = r.score.overall;
        const verdict = $('#ats-r-verdict');
        verdict.className = 'ats-verdict ' + VERDICT_CLASS[r.verdict.key];
        verdict.textContent = r.verdict.label;
        $('#ats-r-action').textContent = r.verdict.action;
        $('#ats-r-confidence').textContent = 'Confidence: ' + r.verdict.confidence
            + (r.verdict.confidenceNotes.length ? ' (' + r.verdict.confidenceNotes.join('; ') + ')' : '');

        // Save button
        const save = $('#ats-save');
        save.hidden = !!state.savedMeta;
        save.disabled = !state.contact;
        save.title = state.contact ? '' : 'Link a candidate in step 1 to save';

        // Breakdown
        const w = r.score.weights;
        $('#ats-r-breakdown').replaceChildren(...[
            ['Requirements', r.score.requirements, w.requirements],
            ['Skills', r.score.skills, w.skills],
            ['Experience', r.score.experience, w.experience],
            ['Qualifications', r.score.qualifications, w.qualifications],
            ['CV quality', r.score.quality, w.quality],
        ].map(([label, value, weight]) => el('div', { class: 'ats-bar' },
            el('span', { class: 'ats-bar-label' }, label, el('small', { text: ' ' + weight + '%' })),
            el('span', { class: 'ats-bar-track' }, el('span', { class: 'ats-bar-fill ' + scoreColour(value), style: 'width:' + value + '%' })),
            el('span', { class: 'ats-bar-value', text: value + '%' }))));

        renderOverview(r);
        renderRequirements(r, 'all');
        renderCoaching(r);
        renderInterview(r);
        renderQuality(r);
        $('#ats-tab-req-count').textContent = r.requirements.length;
        $('#ats-tab-ai').hidden = !r.ai;
        if (r.ai) renderAi();
        selectTab('overview');
    }

    // The second argument (an icon name) is no longer shown; it is kept so callers stay unchanged.
    function section(title, _iconName, ...content) {
        return el('section', { class: 'ats-section' }, el('h4', {}, title), ...content);
    }
    const listOf = (items, cls, render) => items.length
        ? el('ul', { class: 'ats-list ' + (cls || '') }, ...items.map(i => el('li', {}, ...[].concat(render(i)))))
        : el('p', { class: 'ats-muted', text: 'None.' });

    function renderOverview(r) {
        const e = r.experience;
        $('#ats-panel-overview').replaceChildren(
            el('div', { class: 'ats-grid-2' },
                section('Why this verdict', 'clipboard-check', listOf(r.verdict.reasons, '', t => t)),
                section('Points to check', 'flag', listOf(r.flags, 'ats-flags', f => [el('span', { class: 'ats-dot ' + f.severity }), f.text]))),
            el('div', { class: 'ats-grid-2' },
                section('Strengths', 'hand-thumbs-up', listOf(r.strengths, 'ats-good', s => [s.text, s.evidence ? el('q', { class: 'ats-evidence', text: s.evidence }) : null])),
                section('Concerns', 'exclamation-diamond', listOf(r.concerns, 'ats-bad', c => [el('span', { class: 'ats-dot ' + c.severity }), c.text]))),
            el('div', { class: 'ats-grid-3' },
                section('Experience', 'briefcase',
                    el('dl', { class: 'ats-facts' },
                        el('dt', { text: 'Dated experience' }), el('dd', { text: e.yearsEstimated + ' years (' + e.rolesWithDates + ' date ranges)' }),
                        el('dt', { text: 'Job asks for' }), el('dd', { text: e.yearsRequired ? e.yearsRequired + '+ years' : 'Not stated' }),
                        el('dt', { text: 'Current role' }), el('dd', { text: e.monthsSinceLastRole === null ? 'Unknown' : e.currentlyEmployed ? 'Yes' : 'Ended ~' + e.monthsSinceLastRole + ' months ago' }),
                        el('dt', { text: 'Gaps (6+ months)' }), el('dd', { text: e.gaps.length ? e.gaps.map(g => g.from + ' – ' + g.to).join('; ') : 'None found' }))),
                section('Skills', 'tools',
                    el('div', { class: 'ats-label', text: 'In the CV' }), chips(r.skills.matched.map(s => s.name), 'hit'),
                    el('div', { class: 'ats-label', text: 'Asked for, not found' }), chips(r.skills.missing.map(s => s.name), 'miss'),
                    r.skills.extra.length ? el('div', { class: 'ats-label', text: 'Other skills in the CV' }) : null,
                    r.skills.extra.length ? chips(r.skills.extra, 'neutral') : null),
                section('Qualifications', 'mortarboard',
                    el('div', { class: 'ats-label', text: 'Asked for' }),
                    r.qualifications.required.length
                        ? chips(r.qualifications.required.map(q => q), q => r.qualifications.matched.includes(q) ? 'hit' : 'miss')
                        : el('p', { class: 'ats-muted', text: 'None named in the advert.' }),
                    r.qualifications.other.length ? el('div', { class: 'ats-label', text: 'Also in the CV' }) : null,
                    r.qualifications.other.length ? chips(r.qualifications.other, 'neutral') : null)));
    }

    function chips(items, cls) {
        if (!items.length) return el('p', { class: 'ats-muted', text: 'None.' });
        return el('div', { class: 'ats-chips' }, ...items.map(t => el('span', { class: 'ats-chip ' + (typeof cls === 'function' ? cls(t) : cls), text: t })));
    }

    const STATUS_LABEL = { met: 'Met', partial: 'Partly', missing: 'Missing' };
    const PRIORITY_LABEL = { essential: 'Essential', desirable: 'Desirable', duty: 'Duties' };

    function renderRequirements(r, filter) {
        const panel = $('#ats-panel-requirements');
        const counts = { all: r.requirements.length };
        ['met', 'partial', 'missing'].forEach(s => { counts[s] = r.requirements.filter(q => q.status === s).length; });
        const filters = el('div', { class: 'ats-filters', role: 'group', 'aria-label': 'Filter requirements' },
            ...['all', 'missing', 'partial', 'met'].map(f => el('button', {
                type: 'button', class: 'ats-filter' + (f === filter ? ' active' : ''), 'aria-pressed': f === filter ? 'true' : 'false',
                onclick: () => renderRequirements(r, f),
            }, (f === 'all' ? 'All' : STATUS_LABEL[f]) + ' (' + counts[f] + ')')));

        const groups = ['essential', 'desirable', 'duty'].map(p => {
            const rows = r.requirements.filter(q => q.priority === p && (filter === 'all' || q.status === filter));
            if (!rows.length) return null;
            return el('div', { class: 'ats-req-group' },
                el('h4', { text: PRIORITY_LABEL[p] }),
                ...rows.map(q => el('div', { class: 'ats-req ' + q.status },
                    el('span', { class: 'ats-status ' + q.status, text: STATUS_LABEL[q.status] }),
                    el('div', { class: 'ats-req-body' },
                        el('div', { class: 'ats-req-text', text: q.text }),
                        q.evidence ? el('q', { class: 'ats-evidence', text: q.evidence }) : null,
                        q.status !== 'met' && q.missing.length ? el('div', { class: 'ats-req-missing', text: 'Not found: ' + q.missing.join(', ') }) : null))));
        }).filter(Boolean);

        panel.replaceChildren(
            el('p', { class: 'ats-muted' }, 'Each line of the advert is checked against the CV. ',
                el('strong', { text: 'Partly' }), ' means some of it is shown; check the evidence. Synonyms the system does not know can show as missing.'),
            filters,
            ...(groups.length ? groups : [el('p', { class: 'ats-muted', text: r.requirements.length ? 'No requirements with this status.' : 'No clear requirements were found in the job description.' })]));
    }

    function renderCoaching(r) {
        const msg = el('textarea', { id: 'ats-message', class: 'ats-message', rows: '12', 'aria-label': 'Message to the candidate' });
        msg.value = r.candidateMessageEdited || r.candidateMessage;
        msg.addEventListener('input', () => { r.candidateMessageEdited = msg.value; });

        $('#ats-panel-coaching').replaceChildren(
            section('Coaching plan', 'list-check',
                r.coaching.length ? el('ol', { class: 'ats-plan' }, ...r.coaching.map(c => el('li', {},
                    el('span', { class: 'ats-priority ' + c.priority, text: c.priority }),
                    el('div', {}, el('strong', { text: c.action }), c.example ? el('p', { class: 'ats-muted', text: c.example }) : null))))
                    : el('p', { class: 'ats-muted', text: 'No changes needed.' })),
            el('div', { class: 'ats-grid-2' },
                section('Message to the candidate', 'chat-left-text',
                    el('p', { class: 'ats-muted', text: 'Edit before sending. It does not include the score.' }),
                    msg,
                    el('div', { class: 'ats-row' },
                        el('button', { type: 'button', class: 'ats-btn ats-btn-sm', onclick: () => copyText(msg.value, 'Message copied') }, 'Copy message'),
                        state.contact && state.contact.email
                            ? el('a', { class: 'ats-btn ats-btn-ghost ats-btn-sm', href: 'mailto:' + encodeURIComponent(state.contact.email)
                                + '?subject=' + encodeURIComponent('Your CV for the ' + r.job.title + ' role') + '&body=' + encodeURIComponent(msg.value) }, 'Open in email')
                            : null)),
                section('ATS keywords', 'search',
                    el('p', { class: 'ats-muted', text: 'Terms an employer\'s applicant tracking system is likely to search for. Add missing ones only if they are true.' }),
                    el('div', { class: 'ats-label', text: 'In the CV' }), chips(r.keywords.hits, 'hit'),
                    el('div', { class: 'ats-label', text: 'Missing' }), chips(r.keywords.misses, 'miss'))));
    }

    function renderInterview(r) {
        const all = r.interview.map((q, i) => (i + 1) + '. ' + q.question).join('\n');
        $('#ats-panel-interview').replaceChildren(
            el('div', { class: 'ats-row ats-row-end' },
                el('button', { type: 'button', class: 'ats-btn ats-btn-ghost ats-btn-sm', onclick: () => copyText(all, 'Questions copied') }, 'Copy questions')),
            el('ol', { class: 'ats-questions' }, ...r.interview.map(q => el('li', {},
                el('strong', { text: q.question }), el('span', { class: 'ats-muted', text: q.purpose })))),
            el('p', { class: 'ats-muted ats-small', text: 'Use the same core questions for every candidate for this role, and never ask about age, health, family plans, religion or other protected characteristics.' }));
    }

    function renderQuality(r) {
        const failed = r.quality.checks.filter(c => !c.pass);
        const passed = r.quality.checks.filter(c => c.pass);
        const row = c => el('li', { class: c.pass ? 'pass' : 'fail' },
            el('div', {}, el('strong', { text: c.label }),
                el('span', { class: 'ats-muted', text: ' ' + c.detail }),
                !c.pass ? el('div', { class: 'ats-fix', text: c.fix }) : null),
            !c.pass ? el('span', { class: 'ats-priority ' + c.severity, text: c.severity }) : null);
        $('#ats-panel-quality').replaceChildren(
            el('p', { class: 'ats-muted', text: `CV quality ${r.quality.score}% · ${failed.length} to fix · ${passed.length} passed · ${r.candidate.wordCount} words` }),
            failed.length ? section('To fix', 'wrench', el('ul', { class: 'ats-checks' }, ...failed.map(row))) : null,
            section('Passed', 'check2-all', el('ul', { class: 'ats-checks' }, ...passed.map(row))));
    }

    function renderAi() {
        const ai = state.report.ai;
        const panel = $('#ats-panel-ai');
        if (!ai) { panel.replaceChildren(); return; }
        $('#ats-tab-ai').hidden = false;
        const recLabel = VERDICT_LABEL[ai.recommendation] || ai.recommendation;
        panel.replaceChildren(
            el('div', { class: 'ats-callout' }, 'AI-generated from the CV with personal details removed (model: ', ai.model || 'unknown', '). Check before using; it can be wrong.'),
            section('AI summary', 'chat-quote',
                el('p', { text: ai.fit_summary || '' }),
                el('p', {}, 'AI recommendation: ', el('span', { class: 'ats-verdict ' + (VERDICT_CLASS[ai.recommendation] || ''), text: recLabel }))),
            el('div', { class: 'ats-grid-2' },
                section('Strengths', 'hand-thumbs-up', listOf(ai.strengths || [], 'ats-good', s => s)),
                section('Concerns', 'exclamation-diamond', listOf(ai.concerns || [], 'ats-bad', s => s))),
            (ai.requirement_notes || []).length ? section('Requirement notes (AI reads synonyms)', 'list-check',
                el('div', {}, ...ai.requirement_notes.map(n => el('div', { class: 'ats-req ' + n.status },
                    el('span', { class: 'ats-status ' + n.status, text: STATUS_LABEL[n.status] || n.status }),
                    el('div', { class: 'ats-req-body' }, el('div', { class: 'ats-req-text', text: n.requirement }), el('div', { class: 'ats-muted', text: n.note })))))) : null,
            (ai.coaching_actions || []).length ? section('AI coaching actions', 'lightbulb',
                el('ol', { class: 'ats-plan' }, ...ai.coaching_actions.map(c => el('li', {},
                    el('span', { class: 'ats-priority ' + c.priority, text: c.priority }),
                    el('div', {}, el('strong', { text: c.action }), c.example ? el('p', { class: 'ats-muted', text: c.example }) : null))))) : null,
            (ai.rewritten_bullets || []).length ? section('Stronger CV bullets', 'pencil-square',
                ...ai.rewritten_bullets.map(b => el('div', { class: 'ats-rewrite' },
                    el('div', { class: 'ats-rewrite-before' }, el('small', { text: 'Before' }), el('span', { text: b.original })),
                    el('div', { class: 'ats-rewrite-after' }, el('small', { text: 'After' }), el('span', { text: b.improved }))))) : null,
            (ai.interview_questions || []).length ? section('AI interview questions', 'question-circle',
                el('ol', { class: 'ats-questions' }, ...ai.interview_questions.map(q => el('li', {}, el('strong', { text: q.question }), el('span', { class: 'ats-muted', text: q.purpose }))))) : null,
            ai.candidate_feedback ? section('AI message to the candidate', 'chat-left-text',
                el('p', { class: 'ats-pre', text: ai.candidate_feedback }),
                el('button', { type: 'button', class: 'ats-btn ats-btn-sm', onclick: () => {
                    state.report.candidateMessageEdited = ai.candidate_feedback + '\n\nKind regards,';
                    renderCoaching(state.report); selectTab('coaching'); toast('Message updated with the AI version.');
                } }, 'Use this message')) : null);
    }

    function selectTab(name) {
        $$('.ats-tab').forEach(t => {
            const on = t.dataset.tab === name;
            t.classList.toggle('active', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.tabIndex = on ? 0 : -1;
        });
        $$('.ats-tab-panel').forEach(p => { p.hidden = p.dataset.panel !== name; });
    }

    async function copyText(text, msg) {
        try { await navigator.clipboard.writeText(text); toast(msg); }
        catch {
            const ta = el('textarea', {}); ta.value = text; document.body.appendChild(ta); ta.select();
            document.execCommand('copy'); ta.remove(); toast(msg);
        }
    }

    async function saveReport() {
        if (!state.contact || !state.report || state.saving) return;
        state.saving = true;
        const btn = $('#ats-save');
        btn.disabled = true;
        try {
            const r = state.report;
            const data = await post('../actions/ats_report_save.php', {
                contact_id: state.contact.id,
                job_title: r.job.title,
                employer: r.job.employer,
                report: JSON.stringify(r),
                file_id: state.cvFileId || '',
            });
            toast('Saved to ' + state.contact.name + '\'s record.');
            btn.replaceChildren('Saved');
            history.replaceState(null, '', '?report=' + encodeURIComponent(data.id));
            selectContact(state.contact.id, { autoload: false }).catch(() => {});
        } catch (err) {
            toast(err.message, false);
            btn.disabled = false;
        } finally {
            state.saving = false;
        }
    }

    async function openSavedReport(id) {
        try {
            const data = await api('../actions/ats_report_get.php?id=' + encodeURIComponent(id));
            state.report = data.report;
            state.savedMeta = data.meta;
            await selectContact(data.meta.contact_id, { autoload: false });
            $('#ats-job-title').value = data.report.job.title || '';
            $('#ats-employer').value = data.report.job.employer || '';
            $('#ats-jd').value = data.report.job.description || '';
            updateJobPreview();
            renderReport();
            goToStep(3);
            $('#ats-saved-banner').hidden = false;
        } catch (err) {
            toast(err.message, false);
        }
    }

    function newCheck() {
        state.report = null; state.savedMeta = null;
        $('#ats-saved-banner').hidden = true;
        $('#ats-save').replaceChildren('Save to candidate record');
        history.replaceState(null, '', state.contact ? '?contact_id=' + encodeURIComponent(state.contact.id) : location.pathname);
        goToStep(2);
    }

    // ── Init ────────────────────────────────────────────────────────────
    function init() {
        if (!window.AtsEngine) { toast('ATS engine failed to load.', false); return; }
        if (window.pdfjsLib) {
            window.pdfjsLib.GlobalWorkerOptions.workerSrc = CFG.pdfWorkerSrc;
        }

        $$('.ats-stepper button').forEach(b => b.addEventListener('click', () => goToStep(Number(b.closest('li').dataset.step))));
        $('#ats-search').addEventListener('input', onSearchInput);
        document.addEventListener('click', e => { if (!e.target.closest('#ats-search-wrap')) $('#ats-search-results').hidden = true; });
        $('#ats-cv-text').addEventListener('input', () => { state.cvSource = state.cvSource || 'Pasted text'; state.cvFileId = null; updateCvStatus(); });
        $('#ats-clear-cv').addEventListener('click', () => { setCvText('', ''); });
        $('#ats-next-1').addEventListener('click', () => goToStep(2));
        $('#ats-back-2').addEventListener('click', () => goToStep(1));
        $('#ats-jd').addEventListener('input', updateJobPreview);
        $('#ats-analyse').addEventListener('click', runAnalysis);
        $('#ats-save').addEventListener('click', saveReport);
        $('#ats-print').addEventListener('click', () => window.print());
        $('#ats-new').addEventListener('click', newCheck);
        $('#ats-edit-job').addEventListener('click', () => goToStep(2));

        // Tabs with arrow-key support
        const tabs = $$('.ats-tab');
        tabs.forEach(t => {
            t.addEventListener('click', () => selectTab(t.dataset.tab));
            t.addEventListener('keydown', e => {
                if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
                const visible = tabs.filter(x => !x.hidden);
                const i = visible.indexOf(t) + (e.key === 'ArrowRight' ? 1 : -1);
                const next = visible[(i + visible.length) % visible.length];
                selectTab(next.dataset.tab); next.focus();
            });
        });

        setupDropZone();
        renderCandidate();
        updateCvStatus();
        goToStep(1);

        const params = new URLSearchParams(location.search);
        if (params.get('report')) openSavedReport(params.get('report'));
        else if (params.get('contact_id')) selectContact(params.get('contact_id')).catch(() => {});
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
}());
