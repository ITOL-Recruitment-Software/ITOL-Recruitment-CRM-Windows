/**
 * Compare two CV versions (pages/cv_compare.php). Reads both files in the
 * browser (PDF with pdf.js, Word .docx with mammoth, plain text), compares
 * them line by line (same method as cv_diff_lines() in
 * includes/cv_versions.php) and lists both side by side. DOM calls only.
 */
(function () {
    'use strict';

    var cfgEl = document.getElementById('cvcConfig');
    if (!cfgEl) return;
    var CFG = JSON.parse(cfgEl.textContent || 'null');
    if (!CFG) return;
    var summary = document.getElementById('cvcSummary');
    var MAX_LINES = 2500;

    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined) e.textContent = text;
        return e;
    }

    function waitFor(name, ms) {
        return new Promise(function (resolve) {
            var start = Date.now();
            (function check() {
                if (window[name] || Date.now() - start > ms) resolve(window[name] || null);
                else setTimeout(check, 100);
            })();
        });
    }

    async function readText(file) {
        var res = await fetch(file.url, { credentials: 'same-origin' });
        if (!res.ok) throw new Error(file.name + ': the file could not be opened (' + res.status + ').');
        var name = file.name.toLowerCase();
        if (name.endsWith('.txt')) return res.text();
        var data = await res.arrayBuffer();
        if (name.endsWith('.pdf')) {
            var pdfjs = await waitFor('pdfjsLib', 8000);
            if (!pdfjs) throw new Error('The PDF reader did not load. Check the internet connection.');
            pdfjs.GlobalWorkerOptions.workerSrc = CFG.pdfWorkerSrc;
            var pdf = await pdfjs.getDocument({ data: data }).promise;
            var text = '';
            for (var i = 1; i <= pdf.numPages; i++) {
                var content = await (await pdf.getPage(i)).getTextContent();
                var lastY = null;
                content.items.forEach(function (item) {
                    var y = item.transform ? item.transform[5] : null;
                    if (lastY !== null && y !== null && Math.abs(y - lastY) > 2) text += '\n';
                    text += item.str + (item.hasEOL ? '\n' : ' ');
                    lastY = y;
                });
                text += '\n';
            }
            if (!text.trim()) throw new Error(file.name + ' has no readable text (it may be a scanned image).');
            return text;
        }
        if (name.endsWith('.docx')) {
            var mammoth = await waitFor('mammoth', 8000);
            if (!mammoth) throw new Error('The Word reader did not load. Check the internet connection.');
            var out = await mammoth.extractRawText({ arrayBuffer: data });
            return out.value;
        }
        throw new Error(file.name + ' can\'t be read here. Use PDF, Word (.docx) or text.');
    }

    function lines(text) {
        return String(text).split(/\r\n|\r|\n/)
            .map(function (l) { return l.replace(/\s+/g, ' ').trim(); })
            .filter(function (l) { return l !== ''; })
            .slice(0, MAX_LINES);
    }

    // Longest common subsequence of lines -> [['same'|'del'|'add', line], ...]
    function diff(a, b) {
        var n = a.length, m = b.length, i, j;
        var lcs = new Array(n + 1);
        for (i = 0; i <= n; i++) lcs[i] = new Uint16Array(m + 1);
        for (i = n - 1; i >= 0; i--) {
            for (j = m - 1; j >= 0; j--) {
                lcs[i][j] = a[i] === b[j] ? lcs[i + 1][j + 1] + 1 : Math.max(lcs[i + 1][j], lcs[i][j + 1]);
            }
        }
        var out = [];
        i = 0; j = 0;
        while (i < n && j < m) {
            if (a[i] === b[j]) { out.push(['same', a[i]]); i++; j++; }
            else if (lcs[i + 1][j] >= lcs[i][j + 1]) out.push(['del', a[i++]]);
            else out.push(['add', b[j++]]);
        }
        while (i < n) out.push(['del', a[i++]]);
        while (j < m) out.push(['add', b[j++]]);
        return out;
    }

    function render(ops) {
        var left = document.getElementById('cvc-old');
        var right = document.getElementById('cvc-new');
        var added = 0, removed = 0, same = 0;
        ops.forEach(function (op) {
            if (op[0] === 'same') {
                same++;
                left.appendChild(el('li', 'cvc-line', op[1]));
                right.appendChild(el('li', 'cvc-line', op[1]));
            } else if (op[0] === 'del') {
                removed++;
                left.appendChild(el('li', 'cvc-line cvc-line--del', op[1]));
            } else {
                added++;
                right.appendChild(el('li', 'cvc-line cvc-line--add', op[1]));
            }
        });
        summary.replaceChildren(
            el('strong', 'cvc-n cvc-n--add', '+' + added), el('span', '', ' new or changed lines in v' + CFG.new.version + '  '),
            el('strong', 'cvc-n cvc-n--del', '−' + removed), el('span', '', ' lines only in v' + CFG.old.version + '  '),
            el('strong', 'cvc-n', String(same)), el('span', '', ' the same')
        );
        if (CFG.old.score !== null && CFG.new.score !== null) {
            var d = CFG.new.score - CFG.old.score;
            summary.appendChild(el('span', 'cvc-score', 'Best ATS score: ' + CFG.old.score + ' → ' + CFG.new.score + (d ? ' (' + (d > 0 ? '+' : '') + d + ')' : '')));
        }
    }

    var only = document.getElementById('cvcChangesOnly');
    if (only) only.addEventListener('change', function () { document.body.classList.toggle('cvc-changes-only', only.checked); });

    Promise.all([readText(CFG.old), readText(CFG.new)])
        .then(function (texts) { render(diff(lines(texts[0]), lines(texts[1]))); })
        .catch(function (err) {
            summary.className = 'cvc-summary is-error';
            summary.textContent = err.message || 'The CVs could not be read.';
        });
})();
