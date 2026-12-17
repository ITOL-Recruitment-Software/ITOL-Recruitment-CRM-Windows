/*!
 * ITOL Recruitment CRM - ATS analysis engine (v2.0)
 *
 * Compares a CV with a job description and produces an advisor report:
 * verdict and reasons, requirements checklist with CV evidence, skills,
 * experience and gaps, qualifications, CV quality checks, coaching plan,
 * candidate feedback message, interview questions and points to check.
 *
 * Runs entirely in the browser (no data leaves the page). Pure functions,
 * no DOM access, so it can be unit-tested in Node:
 *   const AtsEngine = require('./ats-engine.js');
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.AtsEngine = factory();
    }
}(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    const ENGINE_VERSION = '2.0';

    // ─────────────────────────────────────────────────────────────────
    // Text helpers
    // ─────────────────────────────────────────────────────────────────
    function normalise(text) {
        return String(text || '')
            .replace(/[\u2018\u2019\u2032]/g, "'")
            .replace(/[\u201C\u201D]/g, '"')
            .replace(/[\u2013\u2014]/g, '-')
            .replace(/&/g, ' and ')
            .toLowerCase()
            .replace(/[^a-z0-9\s+#./'-]/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    function escapeRegex(s) {
        return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    // alias ending in '*' matches as a prefix (e.g. "collaborat*")
    function aliasRegex(alias) {
        const prefix = alias.endsWith('*');
        const body = escapeRegex(normalise(prefix ? alias.slice(0, -1) : alias));
        return new RegExp('(^|[^a-z0-9+#])' + body + (prefix ? '' : '(?![a-z0-9+#])'));
    }

    const regexCache = new Map();
    function hasAlias(normText, alias) {
        let re = regexCache.get(alias);
        if (!re) { re = aliasRegex(alias); regexCache.set(alias, re); }
        return re.test(normText);
    }

    function singularise(word) {
        if (word.length < 4) return word;
        if (word.endsWith('ies') && word.length > 5) return word.slice(0, -3) + 'y';
        if (/(sses|ches|shes|xes)$/.test(word)) return word.slice(0, -2);
        if (word.endsWith('s') && !/(ss|us|is)$/.test(word)) return word.slice(0, -1);
        return word;
    }

    // very light stemmer so "managing", "managed", "management" meet
    function stem(word) {
        let w = singularise(word);
        for (const suf of ['isation', 'ization', 'ational', 'ement', 'ments', 'ment', 'ing', 'ed', 'er', 'ly', 'ion']) {
            if (w.length - suf.length >= 4 && w.endsWith(suf)) { w = w.slice(0, -suf.length); break; }
        }
        return w;
    }

    const STOP = new Set((
        'a about above across after again against all also am an and any are as at be because been before being below ' +
        'between both but by can could did do does doing down during each either etc ever every few for from further had has ' +
        'have having he her here hers him his how i if in into is it its itself just like may me might more most must my ' +
        'no nor not now of off on once only or other our ours out over own per please same she should so some such than ' +
        'that the their them then there these they this those through to too under until up upon us very was we well were ' +
        'what when where which while who whom why will with within without would yet you your yours ' +
        // recruitment filler
        'ability able applicant application apply based candidate candidates company day demonstrable demonstrate ' +
        'demonstrated desirable duties essential excellent experience experienced extensive familiarity full good great ' +
        'high highly ideal ideally include including job key knowledge level looking minimum need needed new ' +
        'opportunity part plus position preferably preferred previous proficiency proficient proven relevant required ' +
        'requirement requirements responsibilities responsible role skill skills solid strong successful team understanding ' +
        'use using various want we\'re working work year years you\'ll you\'re your\'s join joining ensure ensuring ' +
        'other others range wide variety support supporting provide providing assist assisting help helping get make ' +
        'least especially particular particularly environment towards toward related similar setting settings ' +
        'qualification qualifications qualified monthly weekly daily process processes change changes ' +
        'looking join busy growing exciting dynamic successful ideal great'
    ).split(/\s+/));

    function contentTokens(text) {
        return normalise(text).split(' ')
            .map(t => t.replace(/^[./'-]+|[./'-]+$/g, ''))
            .filter(t => t.length >= 3 && t.length <= 25 && !/^\d+$/.test(t) && !STOP.has(t) && !STOP.has(singularise(t)));
    }

    function splitSentences(text) {
        return String(text || '')
            .split(/\r?\n|(?<=[.!?])\s+(?=[A-Z])/)
            .map(s => s.replace(/^[\s•·▪◦‣*\-–—>]+/, '').trim())
            .filter(s => s.length >= 3);
    }

    function truncate(s, max) {
        s = String(s || '').replace(/\s+/g, ' ').trim();
        return s.length > max ? s.slice(0, max - 1).trimEnd() + '…' : s;
    }

    function unique(arr) { return Array.from(new Set(arr)); }

    // ─────────────────────────────────────────────────────────────────
    // Skills and qualifications lexicon (UK entry/mid-level office, HR,
    // IT support, finance, project, marketing, sales roles)
    // ─────────────────────────────────────────────────────────────────
    const SKILLS = [
        // Office & tools
        ['Microsoft Office', 'tool', ['microsoft office', 'ms office', 'office 365', 'microsoft 365', 'm365', 'o365']],
        ['Excel', 'tool', ['excel', 'spreadsheet*', 'vlookup', 'xlookup', 'pivot table*']],
        ['Word', 'tool', ['microsoft word', 'ms word', 'word processing']],
        ['Outlook', 'tool', ['outlook']],
        ['PowerPoint', 'tool', ['powerpoint', 'presentations']],
        ['Microsoft Teams', 'tool', ['microsoft teams', 'ms teams']],
        ['SharePoint', 'tool', ['sharepoint']],
        ['Google Workspace', 'tool', ['google workspace', 'g suite', 'google sheets', 'google docs']],
        ['CRM systems', 'tool', ['crm', 'salesforce', 'hubspot', 'dynamics 365', 'zoho']],
        ['Data entry', 'hard', ['data entry', 'data input', 'inputting data', 'keying']],
        ['Data analysis', 'hard', ['data analysis', 'analysing data', 'analyzing data', 'data analytics', 'analyse data']],
        ['Power BI', 'tool', ['power bi', 'powerbi']],
        ['Tableau', 'tool', ['tableau']],
        ['SQL', 'tool', ['sql', 'mysql', 'postgresql', 'sql server']],
        ['Python', 'tool', ['python']],
        // Admin
        ['Diary management', 'hard', ['diary management', 'calendar management', 'managing diaries', 'managed diaries', 'diaries', 'diary', 'scheduling', 'arranging meetings', 'booking meetings', 'booked appointments', 'booking appointments']],
        ['Minute taking', 'hard', ['minute taking', 'taking minutes', 'minutes of meetings']],
        ['Reception / front desk', 'hard', ['reception', 'receptionist', 'front desk', 'front of house', 'switchboard', 'meeting and greeting']],
        ['Records & filing', 'hard', ['filing', 'record keeping', 'records management', 'maintaining records', 'database maintenance']],
        ['Report writing', 'hard', ['report writing', 'writing reports', 'producing reports']],
        ['Invoicing', 'hard', ['invoicing', 'invoices', 'raising invoices']],
        // HR
        ['Recruitment', 'hard', ['recruitment', 'recruiting', 'hiring process', 'shortlisting', 'interview scheduling', 'scheduling interviews']],
        ['Onboarding', 'hard', ['onboarding', 'on-boarding', 'induction*', 'new starter*']],
        ['Payroll', 'hard', ['payroll']],
        ['HR systems (HRIS)', 'tool', ['hris', 'hr system*', 'bamboohr', 'cascade', 'sage hr', 'workday', 'breathe hr', 'personio', 'ciphr', 'itrent']],
        ['Employee relations', 'hard', ['employee relations', 'disciplinary', 'grievance*']],
        ['Absence management', 'hard', ['absence management', 'sickness absence', 'absence monitoring', 'annual leave']],
        ['Employment law', 'hard', ['employment law', 'employment legislation']],
        ['Right to work checks', 'hard', ['right to work check*', 'rtw check*']],
        ['HR documentation', 'hard', ['contracts of employment', 'employment contracts', 'offer letters', 'hr documentation', 'hr letters']],
        ['GDPR / data protection', 'hard', ['gdpr', 'data protection']],
        ['Confidentiality', 'soft', ['confidential*', 'discretion', 'sensitive information']],
        // IT support
        ['IT support', 'hard', ['it support', 'technical support', 'helpdesk', 'help desk', 'service desk', '1st line', 'first line', '2nd line', 'second line', 'desktop support']],
        ['Ticketing systems', 'tool', ['ticketing', 'servicenow', 'zendesk', 'freshdesk', 'jira service', 'ticket*']],
        ['Troubleshooting', 'hard', ['troubleshoot*', 'diagnos*', 'fault finding']],
        ['Active Directory', 'tool', ['active directory', 'azure ad', 'entra id']],
        ['Windows', 'tool', ['windows 10', 'windows 11', 'windows server', 'windows os', 'windows']],
        ['Networking', 'hard', ['networking', 'tcp/ip', 'dns', 'dhcp', 'lan', 'wan', 'vpn', 'routers', 'switches']],
        ['Hardware', 'hard', ['hardware', 'pc build*', 'printers', 'peripherals']],
        ['Microsoft 365 administration', 'hard', ['365 admin*', 'exchange online', 'intune', 'office 365 admin*']],
        ['Cyber security', 'hard', ['cyber security', 'cybersecurity', 'information security', 'it security']],
        ['Cloud', 'hard', ['azure', 'aws', 'cloud']],
        ['ITIL', 'hard', ['itil']],
        // Finance
        ['Bookkeeping', 'hard', ['bookkeeping', 'book-keeping', 'bookkeeper']],
        ['Accounts payable', 'hard', ['accounts payable', 'purchase ledger', 'supplier invoices', 'supplier payments']],
        ['Accounts receivable', 'hard', ['accounts receivable', 'sales ledger', 'credit control']],
        ['Reconciliations', 'hard', ['reconciliation*', 'reconcil*']],
        ['Sage', 'tool', ['sage 50', 'sage 200', 'sage']],
        ['Xero', 'tool', ['xero']],
        ['QuickBooks', 'tool', ['quickbooks']],
        ['VAT', 'hard', ['vat']],
        ['Budgeting', 'hard', ['budget*', 'forecast*']],
        ['Financial reporting', 'hard', ['financial reporting', 'management accounts', 'month end', 'month-end', 'year end']],
        // Projects
        ['Project management', 'hard', ['project management', 'managing projects', 'project manager', 'delivered projects']],
        ['Project coordination', 'hard', ['project coordinat*', 'project support', 'pmo', 'project administrat*']],
        ['PRINCE2', 'hard', ['prince2', 'prince 2']],
        ['Agile', 'hard', ['agile', 'scrum', 'kanban', 'sprint*']],
        ['Risk management', 'hard', ['risk management', 'risk register*', 'raid log*']],
        // Marketing & sales
        ['Social media', 'hard', ['social media', 'instagram', 'linkedin campaigns', 'tiktok', 'facebook ads']],
        ['SEO', 'hard', ['seo', 'search engine optimisation', 'search engine optimization']],
        ['Content creation', 'hard', ['content creation', 'copywriting', 'content writing', 'creating content']],
        ['Google Analytics', 'tool', ['google analytics', 'ga4']],
        ['Email marketing', 'hard', ['email marketing', 'mailchimp', 'email campaign*']],
        ['Sales', 'hard', ['sales', 'business development', 'new business', 'selling']],
        ['Account management', 'hard', ['account management', 'account manager', 'key accounts']],
        ['Negotiation', 'soft', ['negotiat*']],
        // Soft skills
        ['Customer service', 'soft', ['customer service', 'customer care', 'client service', 'customer support', 'customer-facing', 'customer facing', 'customer satisfaction', 'customer queries', 'customer enquiries']],
        ['Communication', 'soft', ['communication', 'communicat*', 'written and verbal', 'verbal and written', 'interpersonal']],
        ['Teamwork', 'soft', ['teamwork', 'team player', 'collaborat*', 'as part of a team']],
        ['Organisation & time management', 'soft', ['organisational', 'organizational', 'organised', 'organized', 'prioritis*', 'prioritiz*', 'time management', 'multitask*', 'deadlines']],
        ['Attention to detail', 'soft', ['attention to detail', 'detail-oriented', 'detail oriented', 'accuracy', 'accurate', 'meticulous']],
        ['Problem solving', 'soft', ['problem solving', 'problem-solving', 'resolv*', 'solve problems']],
        ['Leadership', 'soft', ['leadership', 'led a team', 'line manag*', 'supervis*', 'managed a team', 'team leader']],
        ['Stakeholder management', 'soft', ['stakeholder*']],
        ['Adaptability', 'soft', ['adaptab*', 'flexib*', 'fast-paced', 'fast paced']],
        ['Initiative', 'soft', ['initiative', 'self-motivated', 'self motivated', 'proactive', 'independently']],
    ].map(([name, type, aliases]) => ({ name, type, aliases }));

    const QUALIFICATIONS = [
        ['Degree', ['degree', 'bsc', 'b.sc', 'ba hons', 'ba (hons)', 'bachelor*', 'msc', 'masters', 'undergraduate', 'graduate']],
        ['CIPD', ['cipd']],
        ['AAT', ['aat']],
        ['ACCA / CIMA / ACA', ['acca', 'cima', 'aca qualified', 'chartered accountant']],
        ['CompTIA', ['comptia', 'a+ cert*', 'network+', 'security+']],
        ['ITIL Foundation', ['itil foundation', 'itil v4', 'itil 4']],
        ['Microsoft certification', ['microsoft certified', 'az-900', 'ms-900', 'md-102', 'mcsa', 'mcp']],
        ['PRINCE2 / APM', ['prince2 foundation', 'prince2 practitioner', 'apm pfq', 'apm']],
        ['GCSE English & Maths', ['gcse*', 'english and maths', 'maths and english']],
        ['A levels', ['a level*', 'a-level*']],
        ['Level 3 qualification', ['level 3']],
        ['First aid', ['first aid']],
        ['DBS check', ['dbs', 'disclosure and barring']],
        ['Driving licence', ['driving licence', 'driving license', 'full uk licence', 'full licence', 'own transport', 'own car']],
    ].map(([name, aliases]) => ({ name, aliases }));

    function findLexicon(normText, list) {
        return list.filter(item => item.aliases.some(a => hasAlias(normText, a)));
    }

    // ─────────────────────────────────────────────────────────────────
    // Job description → requirements
    // ─────────────────────────────────────────────────────────────────
    const HEADINGS = [
        ['benefits', /\b(benefits|what we offer|what's in it for you|perks|package|salary|rewards|why join)\b/],
        ['about', /\b(about us|about the company|who we are|our company|company overview|about the client)\b/],
        ['desirable', /\b(desirable|nice to have|preferred|bonus points|advantageous|would be a plus|would be great)\b/],
        ['essential', /\b(essential|requirements|required|must have|what you('ll| will) need|what we('re| are) looking for|about you|person specification|skills and experience|experience and skills|qualifications|you will have|you('ll| will) bring|the ideal candidate|criteria)\b/],
        ['duty', /\b(responsibilities|duties|the role|what you('ll| will) do|key tasks|day to day|day-to-day|main tasks|your role|job purpose)\b/],
    ];

    function headingKind(line) {
        const raw = line.trim();
        const norm = normalise(raw);
        const isHeadingShape = raw.length <= 60 && (/:$/.test(raw) || /^#+\s/.test(raw) || raw === raw.toUpperCase() || norm.split(' ').length <= 6);
        if (!isHeadingShape || /^[•·▪◦‣*\-–—]/.test(raw)) return null;
        for (const [kind, re] of HEADINGS) if (re.test(norm)) return kind;
        return null;
    }

    const REQUIREMENT_HINT = /\b(experience|knowledge|ability|able to|skill|proficien|competent|familiar|qualif|degree|licen[cs]e|certif|understanding|track record|background in|must|essential|required|you have|you will have|strong|excellent|good)\b/;
    const DESIRABLE_HINT = /\b(desirable|preferred|nice to have|advantage|advantageous|bonus|ideally|would be a plus|beneficial)\b/;
    const ESSENTIAL_HINT = /\b(essential|must|required|minimum|mandatory)\b/;

    function extractRequirements(jdText) {
        const lines = String(jdText || '').split(/\r?\n/);
        let section = null;
        let sawHeading = false;
        const out = [];

        for (const line of lines) {
            const kind = headingKind(line);
            if (kind) { section = kind; sawHeading = true; continue; }
            if (section === 'benefits' || section === 'about') continue;

            const isBullet = /^\s*([•·▪◦‣*\-–—]|\d+[.)])\s+/.test(line);
            for (const sentence of (isBullet ? [line] : splitSentences(line))) {
                const text = sentence.replace(/^\s*([•·▪◦‣*\-–—]|\d+[.)])\s+/, '').trim();
                if (text.length < 15) continue;
                const norm = normalise(text);
                if (!isBullet && /^(we are|we're|we have|our|this is|join|you will be joining|as a|as an|the successful)\b/.test(norm) && !REQUIREMENT_HINT.test(norm)) continue;

                let priority;
                if (DESIRABLE_HINT.test(norm)) priority = 'desirable';
                else if (ESSENTIAL_HINT.test(norm)) priority = 'essential';
                else if (section === 'essential' || section === 'desirable' || section === 'duty') priority = section;
                else if (!sawHeading && (isBullet || REQUIREMENT_HINT.test(norm))) priority = REQUIREMENT_HINT.test(norm) ? 'essential' : 'duty';
                else continue;

                out.push({ text: truncate(text, 220), priority });
            }
        }

        // Dedupe, keep the most important first, cap the list
        const seen = new Set();
        const order = { essential: 0, desirable: 1, duty: 2 };
        return out
            .filter(r => { const k = normalise(r.text); if (seen.has(k)) return false; seen.add(k); return true; })
            .map((r, i) => ({ ...r, i }))
            .sort((a, b) => order[a.priority] - order[b.priority] || a.i - b.i)
            .slice(0, 24)
            .map(({ i, ...r }) => r);
    }

    // ─────────────────────────────────────────────────────────────────
    // Experience: dates, years, gaps
    // ─────────────────────────────────────────────────────────────────
    const MONTHS = { jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5, jul: 6, aug: 7, sep: 8, sept: 8, oct: 9, nov: 10, dec: 11 };
    const MONTH_RE = '(jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)';
    const DATE_RE = '(?:' + MONTH_RE + '\\.?\\s*((?:19|20)\\d{2})|(\\d{1,2})[/.-]((?:19|20)\\d{2})|((?:19|20)\\d{2}))';
    const RANGE_RE = new RegExp(DATE_RE + '\\s*(?:-|to|until|till)\\s*(?:' + DATE_RE + '|(present|current|now|date|ongoing|today))', 'gi');

    function toMonthIndex(m, offset) {
        if (m[offset]) return Number(m[offset + 1]) * 12 + MONTHS[m[offset].toLowerCase().slice(0, m[offset].toLowerCase().startsWith('sept') ? 4 : 3)];
        if (m[offset + 2]) return Number(m[offset + 3]) * 12 + Math.min(11, Math.max(0, Number(m[offset + 2]) - 1));
        if (m[offset + 4]) return Number(m[offset + 4]) * 12;
        return null;
    }

    function monthLabel(idx) {
        const names = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return names[idx % 12] + ' ' + Math.floor(idx / 12);
    }

    function analyseExperience(cvText, jdText, now) {
        const nowIdx = now.getFullYear() * 12 + now.getMonth();
        const text = String(cvText || '').replace(/[\u2013\u2014]/g, '-');
        const ranges = [];
        let m;
        RANGE_RE.lastIndex = 0;
        while ((m = RANGE_RE.exec(text)) !== null) {
            const start = toMonthIndex(m, 1);
            let end = m[11] ? nowIdx : toMonthIndex(m, 6);
            if (start === null || end === null) continue;
            // year-only end means "some time in that year": count to its end
            if (!m[11] && m[10]) end = Math.min(end + 11, nowIdx);
            if (end < start || start < (now.getFullYear() - 50) * 12 || end > nowIdx) continue;
            ranges.push([start, end]);
        }

        // Merge overlapping ranges
        ranges.sort((a, b) => a[0] - b[0]);
        const merged = [];
        for (const r of ranges) {
            const last = merged[merged.length - 1];
            if (last && r[0] <= last[1] + 1) last[1] = Math.max(last[1], r[1]);
            else merged.push([...r]);
        }
        const totalMonths = merged.reduce((sum, [s, e]) => sum + (e - s + 1), 0);

        // Gaps of 6+ months in the last 10 years
        const gaps = [];
        const tenYearsAgo = nowIdx - 120;
        for (let i = 1; i < merged.length; i++) {
            const from = merged[i - 1][1] + 1, to = merged[i][0] - 1;
            if (to - from + 1 >= 6 && to >= tenYearsAgo) gaps.push({ from: monthLabel(from), to: monthLabel(to), months: to - from + 1 });
        }
        const lastEnd = merged.length ? merged[merged.length - 1][1] : null;
        const sinceLastRole = lastEnd !== null ? nowIdx - lastEnd : null;

        // Years asked for in the job description
        let yearsRequired = null;
        const jdNorm = normalise(jdText);
        const yearsRe = /(?:at least|minimum of|min\.?|over)?\s*(\d{1,2})\s*\+?\s*(?:-\s*\d{1,2}\s*)?(?:years|yrs)/g;
        let y;
        while ((y = yearsRe.exec(jdNorm)) !== null) {
            const n = Number(y[1]);
            if (n > 0 && n <= 20) yearsRequired = Math.max(yearsRequired || 0, n);
        }

        return {
            rolesWithDates: ranges.length,
            yearsEstimated: Math.round((totalMonths / 12) * 10) / 10,
            yearsRequired,
            gaps,
            monthsSinceLastRole: sinceLastRole,
            currentlyEmployed: sinceLastRole !== null && sinceLastRole <= 1,
        };
    }

    // ─────────────────────────────────────────────────────────────────
    // Requirement matching
    // ─────────────────────────────────────────────────────────────────
    function assessRequirements(requirements, cv, experience) {
        const cvStems = new Set(contentTokens(cv.text).map(stem));
        const cvSentences = splitSentences(cv.text).filter(s => s.length >= 12 && s.length <= 400);
        const cvSentenceNorms = cvSentences.map(normalise);

        return requirements.map(req => {
            const norm = normalise(req.text);
            const skills = findLexicon(norm, SKILLS);
            const quals = findLexicon(norm, QUALIFICATIONS);
            const skillAliases = skills.flatMap(s => s.aliases).concat(quals.flatMap(q => q.aliases));
            const coveredByLexicon = new Set(skillAliases.flatMap(a => contentTokens(a.replace('*', ''))).map(stem));
            const display = new Map();
            contentTokens(req.text).forEach(t => { const k = stem(t); if (!display.has(k)) display.set(k, t); });
            const keywords = Array.from(display.keys())
                .filter(k => k.length >= 3 && !coveredByLexicon.has(k))
                .slice(0, 6);

            const matched = [], missing = [];
            let earned = 0, possible = 0;

            for (const item of skills.concat(quals)) {
                possible += 2;
                if (item.aliases.some(a => hasAlias(cv.norm, a))) { earned += 2; matched.push(item.name); }
                else missing.push(item.name);
            }
            let kwEarned = 0;
            for (const k of keywords) {
                possible += 1;
                if (cvStems.has(k)) { earned += 1; kwEarned += 1; matched.push(display.get(k)); }
                else missing.push(display.get(k));
            }
            const yearsMatch = norm.match(/(\d{1,2})\s*\+?\s*(?:years|yrs)/);
            if (yearsMatch) {
                const need = Number(yearsMatch[1]);
                possible += 2;
                if (experience.yearsEstimated >= need) { earned += 2; matched.push(need + '+ years'); }
                else if (experience.yearsEstimated >= need / 2) { earned += 1; missing.push(need + '+ years (est. ' + experience.yearsEstimated + ')'); }
                else missing.push(need + '+ years (est. ' + experience.yearsEstimated + ')');
            }

            if (possible === 0) {
                return { ...req, status: 'unclear', coverage: null, matched: [], missing: [], evidence: '' };
            }
            const coverage = earned / possible;
            const lexiconMissed = skills.length + quals.length > 0 && !skills.concat(quals).some(i => matched.includes(i.name));
            let status = coverage >= 0.67 ? 'met' : coverage >= 0.34 ? 'partial' : 'missing';
            if (lexiconMissed) {
                // The named skill/qualification itself is not in the CV:
                // only generic word overlap, so never "met".
                status = keywords.length && kwEarned / keywords.length >= 0.6 ? 'partial' : 'missing';
            }

            // Evidence: CV sentence sharing most terms with the requirement
            let best = '', bestScore = 0;
            const terms = skillAliases.map(a => a.replace('*', ''));
            cvSentenceNorms.forEach((sn, i) => {
                let score = 0;
                for (const a of terms) if (hasAlias(sn, a)) score += 2;
                const sStems = new Set(contentTokens(sn).map(stem));
                for (const k of keywords) if (sStems.has(k)) score += 1;
                if (score > bestScore) { bestScore = score; best = cvSentences[i]; }
            });

            return {
                ...req,
                status,
                coverage: Math.round(coverage * 100),
                matched: unique(matched).slice(0, 6),
                missing: unique(missing).slice(0, 6),
                evidence: bestScore > 0 && status !== 'missing' ? truncate(best, 180) : '',
            };
        });
    }

    // ─────────────────────────────────────────────────────────────────
    // CV quality checks (UK conventions)
    // ─────────────────────────────────────────────────────────────────
    const ACTION_VERBS = /^(achieved|administered|analysed|analyzed|arranged|assisted|built|coordinated|co-ordinated|created|delivered|designed|developed|drove|ensured|established|generated|handled|implemented|improved|increased|introduced|launched|led|maintained|managed|monitored|negotiated|organised|organized|oversaw|planned|prepared|processed|produced|provided|reduced|resolved|responded|saved|scheduled|streamlined|supported|trained|updated|won|wrote)\b/i;

    function qualityChecks(cv, jobTitle) {
        const t = cv.text;
        const n = cv.norm;
        const words = cv.words;
        const lines = t.split(/\r?\n/).map(l => l.trim()).filter(Boolean);
        const firstQuarter = normalise(t.slice(0, Math.max(400, Math.floor(t.length / 4))));
        const numbers = (t.match(/(£\s?\d[\d,.]*\s?[km]?|\d+(?:\.\d+)?\s?%|\b\d{2,}(?:,\d{3})*\b(?!\s*(?:-|–|to)\s*(?:19|20)\d{2})(?!\d))/gi) || [])
            .filter(x => !/^(19|20)\d{2}$/.test(x.trim()));
        const bulletLines = lines.filter(l => /^[•·▪◦‣*\-–—]/.test(l));
        const actionLines = lines.filter(l => ACTION_VERBS.test(l.replace(/^[•·▪◦‣*\-–—\s]+/, '')));
        const firstPerson = (t.match(/\bI\b/g) || []).length;
        const personalData = [];
        if (/\b(date of birth|d\.o\.b|dob)\b/i.test(t)) personalData.push('date of birth');
        if (/\b(marital status|married|single|divorced)\b/i.test(t) && /\b(marital status|status:)/i.test(t)) personalData.push('marital status');
        if (/\b(age:\s*\d{2}|\d{2}\s*years old)\b/i.test(t)) personalData.push('age');
        if (/\b(national insurance|ni number|ni no)\b/i.test(t)) personalData.push('National Insurance number');
        if (/\b(religion|religious)\b/i.test(t)) personalData.push('religion');

        const titleNorm = normalise(jobTitle || '');
        const titleInCv = titleNorm.length >= 3 && n.includes(titleNorm);

        const c = (id, label, pass, severity, detail, fix) => ({ id, label, pass, severity, detail, fix });
        return [
            c('email', 'Email address', /[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/i.test(t), 'high',
                'Employers need an email address to reply.', 'Add a professional email address at the top of the CV.'),
            c('phone', 'Phone number', /(\+44|\b0)\s?\d[\d\s().-]{8,}\d/.test(t), 'high',
                'A UK phone number lets employers call to arrange interviews.', 'Add a mobile number at the top of the CV.'),
            c('linkedin', 'LinkedIn profile', /linkedin\.com/i.test(t), 'low',
                'A LinkedIn link helps employers check experience and builds trust.', 'Add a LinkedIn profile link (optional but recommended).'),
            c('profile', 'Personal profile at the top', /\b(profile|personal statement|summary|about me|objective)\b/.test(firstQuarter), 'medium',
                'A 3-4 line profile tells the employer quickly why the candidate fits.', 'Add a short profile at the top that names the target role and 2-3 matching strengths.'),
            c('target_title', 'Target job title used', titleInCv, 'medium',
                titleInCv ? 'The job title from the vacancy appears in the CV.' : 'The vacancy job title does not appear in the CV.',
                'Use the target job title in the profile, e.g. "' + (jobTitle || 'Target role') + ' with experience in …".'),
            c('experience_section', 'Work experience section', /\b(experience|employment|work history|career history|professional history)\b/.test(n), 'high',
                'Employers look for a clear employment history.', 'Add a "Work Experience" section with job title, employer, dates and achievements.'),
            c('dates', 'Dates for each role', cv.experience.rolesWithDates >= 1, 'high',
                cv.experience.rolesWithDates + ' date range(s) found.', 'Add start and end dates (month and year) for every role.'),
            c('education_section', 'Education / training section', /\b(education|qualification|training|certificat|course|university|college|school)\b/.test(n), 'medium',
                'Shows qualifications and recent training (including the programme course).', 'Add an "Education & Training" section, including recent courses and certificates.'),
            c('skills_section', 'Skills section', /\b(skills|key skills|core skills|competencies|technical skills|it skills)\b/.test(n), 'medium',
                'A skills section helps ATS software and recruiters spot matching skills.', 'Add a "Key Skills" section listing the job\'s skills the candidate genuinely has.'),
            c('achievements', 'Measurable achievements', numbers.length >= 3, 'medium',
                numbers.length + ' figure(s) found (%, £, volumes).', 'Add numbers to achievements, e.g. "processed 40+ invoices a day" or "cut response time by 20%".'),
            c('action_verbs', 'Action verbs', actionLines.length >= 4, 'low',
                actionLines.length + ' line(s) start with an action verb.', 'Start bullet points with action verbs such as "Managed", "Organised", "Resolved".'),
            c('bullets', 'Bullet points', bulletLines.length >= 4, 'low',
                bulletLines.length + ' bullet point(s) found.', 'Use bullet points under each role so the CV is easy to scan.'),
            c('length', 'Length (about 2 pages)', words >= 300 && words <= 1100, words < 300 ? 'high' : 'medium',
                words + ' words (about ' + Math.max(1, Math.round(words / 450)) + ' page' + (words > 675 ? 's' : '') + ').',
                words < 300 ? 'Expand the CV: add achievements and responsibilities for each role (aim for 450-900 words).'
                    : 'Shorten the CV to 2 pages: keep the last 10 years in detail and summarise older roles.'),
            c('first_person', 'Professional tone', firstPerson <= 12, 'low',
                firstPerson + ' use(s) of "I".', 'Write in a concise, implied first person: "Managed …" instead of "I managed …".'),
            c('personal_data', 'No unnecessary personal data', personalData.length === 0, 'medium',
                personalData.length ? 'Found: ' + personalData.join(', ') + '.' : 'No unnecessary personal details found.',
                'Remove ' + (personalData.join(', ') || 'these details') + '. UK employers do not need them and they can lead to bias.'),
            c('references', 'No "references on request"', !/references (are )?available (up)?on request/i.test(t), 'low',
                'This line is assumed and uses space.', 'Remove "References available on request".'),
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    // ATS keywords (frequent terms in the advert)
    // ─────────────────────────────────────────────────────────────────
    // Terms an applicant tracking system is likely to search for: the
    // skills/qualifications named in the advert plus words repeated in its
    // requirements (company name and benefits excluded).
    function atsKeywords(requirements, jdNorm, cvNorm, employer) {
        const employerWords = new Set(contentTokens(employer).map(stem));
        const cvStems = new Set(contentTokens(cvNorm).map(stem));
        const hits = [], misses = [];
        findLexicon(jdNorm, SKILLS.concat(QUALIFICATIONS)).forEach(item => {
            (item.aliases.some(a => hasAlias(cvNorm, a)) ? hits : misses).push(item.name);
        });
        const freq = new Map(), display = new Map();
        requirements.forEach(r => contentTokens(r.text).forEach(t => {
            const k = stem(t);
            if (k.length < 4 || employerWords.has(k)) return;
            freq.set(k, (freq.get(k) || 0) + 1);
            if (!display.has(k)) display.set(k, t);
        }));
        const covered = new Set(hits.concat(misses).flatMap(n => contentTokens(n).map(stem)));
        Array.from(freq.entries())
            .filter(([k, v]) => v >= 2 && !covered.has(k))
            .sort((a, b) => b[1] - a[1])
            .slice(0, 12)
            .forEach(([k]) => (cvStems.has(k) ? hits : misses).push(display.get(k)));
        return { hits, misses };
    }

    // ─────────────────────────────────────────────────────────────────
    // Main analysis
    // ─────────────────────────────────────────────────────────────────
    function analyse(input) {
        const cvText = String(input.cvText || '');
        const jdText = String(input.jdText || '');
        const jobTitle = String(input.jobTitle || '').trim();
        const employer = String(input.employer || '').trim();
        const candidateName = String(input.candidateName || '').trim();
        const now = input.now instanceof Date ? input.now : new Date();
        const roleName = !jobTitle ? 'role' : /\b(role|position|job|vacancy)$/i.test(jobTitle) ? jobTitle : jobTitle + ' role';

        const cv = { text: cvText, norm: normalise(cvText), words: (cvText.trim().match(/\S+/g) || []).length };
        const jdNorm = normalise(jdText);
        cv.experience = analyseExperience(cvText, jdText, now);
        const experience = cv.experience;

        // Requirements
        const requirements = assessRequirements(extractRequirements(jdText), cv, experience)
            .filter(r => r.status !== 'unclear');
        const weight = { essential: 2, desirable: 1, duty: 1 };
        const statusValue = { met: 1, partial: 0.5, missing: 0 };
        let reqEarned = 0, reqPossible = 0;
        requirements.forEach(r => { reqPossible += weight[r.priority]; reqEarned += weight[r.priority] * statusValue[r.status]; });

        // Skills
        const jdSkills = findLexicon(jdNorm, SKILLS);
        const cvSkills = findLexicon(cv.norm, SKILLS);
        const cvSkillNames = new Set(cvSkills.map(s => s.name));
        const skills = {
            matched: jdSkills.filter(s => cvSkillNames.has(s.name)).map(s => ({ name: s.name, type: s.type })),
            missing: jdSkills.filter(s => !cvSkillNames.has(s.name)).map(s => ({ name: s.name, type: s.type })),
            extra: cvSkills.filter(s => !jdSkills.includes(s)).map(s => s.name).slice(0, 12),
        };

        // Qualifications
        const jdQuals = findLexicon(jdNorm, QUALIFICATIONS);
        const cvQuals = new Set(findLexicon(cv.norm, QUALIFICATIONS).map(q => q.name));
        const qualifications = {
            required: jdQuals.map(q => q.name),
            matched: jdQuals.filter(q => cvQuals.has(q.name)).map(q => q.name),
            missing: jdQuals.filter(q => !cvQuals.has(q.name)).map(q => q.name),
            other: Array.from(cvQuals).filter(n => !jdQuals.some(q => q.name === n)),
        };

        const checks = qualityChecks(cv, jobTitle);
        const sevWeight = { high: 3, medium: 2, low: 1 };
        const qPossible = checks.reduce((s, c) => s + sevWeight[c.severity], 0);
        const qEarned = checks.reduce((s, c) => s + (c.pass ? sevWeight[c.severity] : 0), 0);

        // Scores
        const pct = (a, b, fallback) => (b > 0 ? Math.round((a / b) * 100) : fallback);
        const skillsScore = pct(skills.matched.length, jdSkills.length, 70);
        const requirementsScore = pct(reqEarned, reqPossible, skillsScore);
        const experienceScore = experience.yearsRequired
            ? Math.min(100, Math.round((experience.yearsEstimated / experience.yearsRequired) * 100))
            : (experience.rolesWithDates > 0 ? 100 : 60);
        const qualificationsScore = pct(qualifications.matched.length, jdQuals.length, 100);
        const qualityScore = pct(qEarned, qPossible, 0);
        const overall = Math.round(
            requirementsScore * 0.45 + skillsScore * 0.20 + experienceScore * 0.15 +
            qualificationsScore * 0.10 + qualityScore * 0.10
        );

        // Verdict
        const essentials = requirements.filter(r => r.priority === 'essential');
        const essentialMissing = essentials.filter(r => r.status === 'missing');
        const essentialPartial = essentials.filter(r => r.status === 'partial');
        let key;
        if (overall >= 70 && essentialMissing.length <= (essentials.length >= 6 ? 1 : 0)) key = 'shortlist';
        else if (overall < 45 || essentialMissing.length >= Math.max(3, Math.ceil(essentials.length / 2))) key = 'not_ready';
        else key = 'coach';
        const verdictLabels = { shortlist: 'Shortlist', coach: 'Coach first', not_ready: 'Not ready for this role' };
        const verdictActions = {
            shortlist: 'Good match. Make the quick CV fixes below, then put the candidate forward.',
            coach: 'Promising, but the CV needs work before applying. Go through the coaching plan with the candidate.',
            not_ready: 'Big gaps against the essential criteria. Discuss more suitable roles or the training needed first.',
        };

        const reasons = [];
        if (essentials.length) reasons.push(`${essentials.length - essentialMissing.length - essentialPartial.length} of ${essentials.length} essential criteria clearly met` + (essentialPartial.length ? `, ${essentialPartial.length} partly met` : '') + '.');
        if (essentialMissing.length) reasons.push('Not shown in the CV: ' + essentialMissing.slice(0, 3).map(r => '"' + truncate(r.text, 60) + '"').join('; ') + '.');
        if (experience.yearsRequired) reasons.push(`Job asks for ${experience.yearsRequired}+ years; CV shows about ${experience.yearsEstimated} years of dated experience.`);
        if (jdSkills.length) reasons.push(`${skills.matched.length} of ${jdSkills.length} skills named in the job appear in the CV.`);
        if (qualifications.missing.length) reasons.push('Qualifications not found: ' + qualifications.missing.join(', ') + '.');
        const highFails = checks.filter(c => !c.pass && c.severity === 'high');
        if (highFails.length) reasons.push('CV issues to fix first: ' + highFails.map(c => c.label.toLowerCase()).join(', ') + '.');

        let confidence = 'High';
        const confidenceNotes = [];
        if (requirements.length < 4) { confidence = 'Low'; confidenceNotes.push('few clear requirements in the job description'); }
        if (cv.words < 120) { confidence = 'Low'; confidenceNotes.push('very little CV text was read (scanned PDF or image?)'); }
        if (confidence === 'High' && (requirements.length < 8 || jdText.length < 800)) { confidence = 'Medium'; confidenceNotes.push('short job description'); }

        // Strengths and concerns
        const strengths = [];
        requirements.filter(r => r.status === 'met' && r.priority !== 'duty').slice(0, 4)
            .forEach(r => strengths.push({ text: truncate(r.text, 120), evidence: r.evidence }));
        if (experience.yearsRequired && experience.yearsEstimated >= experience.yearsRequired)
            strengths.push({ text: `Meets the experience level (${experience.yearsEstimated} years vs ${experience.yearsRequired}+ asked).`, evidence: '' });
        if (qualifications.matched.length) strengths.push({ text: 'Holds requested qualification(s): ' + qualifications.matched.join(', ') + '.', evidence: '' });
        if (qualityScore >= 80) strengths.push({ text: 'Well-structured CV that ATS software can read.', evidence: '' });
        if (!strengths.length && skills.matched.length) strengths.push({ text: 'Relevant skills: ' + skills.matched.slice(0, 5).map(s => s.name).join(', ') + '.', evidence: '' });

        const concerns = [];
        essentialMissing.slice(0, 4).forEach(r => concerns.push({ severity: 'high', text: 'Essential criterion not shown: ' + truncate(r.text, 110) }));
        essentialPartial.slice(0, 3).forEach(r => concerns.push({ severity: 'medium', text: 'Only partly evidenced: ' + truncate(r.text, 110) }));
        if (experience.yearsRequired && experience.yearsEstimated < experience.yearsRequired)
            concerns.push({ severity: experience.yearsEstimated < experience.yearsRequired / 2 ? 'high' : 'medium', text: `Experience below the level asked (${experience.yearsEstimated} of ${experience.yearsRequired}+ years).` });
        qualifications.missing.forEach(q => concerns.push({ severity: 'medium', text: 'Qualification not found in CV: ' + q + '.' }));

        // Coaching plan
        const coaching = [];
        [...essentialMissing, ...essentialPartial].slice(0, 4).forEach(r => {
            const named = r.missing.filter(t => !/years/.test(t) && /[A-Z]/.test(t)).slice(0, 3);
            coaching.push({
                priority: r.status === 'missing' ? 'high' : 'medium',
                action: (r.status === 'missing' ? 'Show evidence for: ' : 'Strengthen evidence for: ') + truncate(r.text, 110),
                candidateText: 'Add a specific example that shows: ' + truncate(r.text.replace(/\.$/, ''), 110),
                example: 'If the candidate has done this, add a bullet under the most relevant role: what they did, how, and the result'
                    + (named.length ? `, naming ${named.join(', ')}` : '')
                    + '. Volunteering, placements and course projects count too.',
            });
        });
        checks.filter(c => !c.pass).sort((a, b) => sevWeight[b.severity] - sevWeight[a.severity]).slice(0, 4)
            .forEach(c => coaching.push({ priority: c.severity === 'low' ? 'low' : c.severity, action: c.fix, example: '' }));
        if (skills.missing.length)
            coaching.push({
                priority: 'medium',
                action: 'Add job skills the candidate genuinely has to the Key Skills section: ' + skills.missing.slice(0, 6).map(s => s.name).join(', ') + '.',
                example: 'Only include skills they can talk about at interview.',
            });
        if (experience.yearsRequired && experience.yearsEstimated < experience.yearsRequired)
            coaching.push({
                priority: 'medium',
                action: 'Highlight transferable experience (other jobs, volunteering, placements, course projects) that matches the duties of this role.',
                example: '',
            });
        const order = { high: 0, medium: 1, low: 2 };
        coaching.sort((a, b) => order[a.priority] - order[b.priority]);

        // Interview preparation
        const interview = [];
        essentialPartial.slice(0, 3).forEach(r => interview.push({
            question: `The role asks for "${truncate(r.text.replace(/\.$/, ''), 110)}". Can you give me a specific example of when you did this?`,
            purpose: 'Partly evidenced in the CV; check depth using the STAR method.',
        }));
        essentialMissing.slice(0, 3).forEach(r => interview.push({
            question: `The role asks for "${truncate(r.text.replace(/\.$/, ''), 110)}". What experience do you have of this, including outside paid work?`,
            purpose: 'Not shown in the CV; it may exist but be missing from the CV.',
        }));
        experience.gaps.slice(0, 2).forEach(g => interview.push({
            question: `Could you talk me through what you were doing between ${g.from} and ${g.to}?`,
            purpose: `Neutral check of a ${g.months}-month gap. Gaps often have good reasons (study, caring, health, travel).`,
        }));
        const strengthSkills = unique(requirements.filter(r => r.status === 'met' && r.priority === 'essential')
            .flatMap(r => r.matched.filter(t => /[A-Z]/.test(t) && !/years/.test(t)))).slice(0, 4);
        if (strengthSkills.length) interview.push({
            question: `Tell me about a time you used ${strengthSkills.slice(0, 2).join(' or ')} to solve a problem or improve something at work.`,
            purpose: 'Confirms a key strength and prepares a strong STAR answer.',
        });
        interview.push({
            question: `What interests you about this ${roleName}${employer ? ' at ' + employer : ''}?`,
            purpose: 'Motivation and research into the employer.',
        });

        // Points to check (advisor attention)
        const flags = [];
        experience.gaps.forEach(g => flags.push({ severity: 'medium', text: `Gap of ${g.months} months (${g.from} – ${g.to}). Ask neutrally; consider adding a short explanation to the CV.` }));
        if (experience.monthsSinceLastRole !== null && experience.monthsSinceLastRole > 6)
            flags.push({ severity: 'low', text: `Most recent dated role ended about ${Math.round(experience.monthsSinceLastRole)} months ago. Make sure recent training or activity is on the CV.` });
        if (experience.rolesWithDates === 0) flags.push({ severity: 'high', text: 'No dated work history found; the employment history cannot be verified from the CV.' });
        checks.filter(c => !c.pass && (c.id === 'email' || c.id === 'phone' || c.id === 'personal_data'))
            .forEach(c => flags.push({ severity: c.id === 'personal_data' ? 'medium' : 'high',
                text: c.id === 'personal_data' ? 'Unnecessary personal data on the CV. ' + c.detail : c.label + ' missing from the CV.' }));
        if (/\b(right to work in the uk|eligible to work|eligibility to work|visa|sponsorship)\b/.test(jdNorm)) flags.push({ severity: 'medium', text: 'Job mentions right to work / sponsorship. Confirm the candidate\'s status before applying.' });
        if (/\bdriving licen[cs]e\b|\bown (car|transport|vehicle)\b/.test(jdNorm) && !/\bdriving licen[cs]e\b|\bown (car|transport|vehicle)\b/.test(cv.norm))
            flags.push({ severity: 'medium', text: 'Job asks for a driving licence or own transport; not mentioned in the CV.' });
        if (/\bdbs\b|disclosure and barring/.test(jdNorm)) flags.push({ severity: 'low', text: 'Role needs a DBS check. Let the candidate know.' });
        if (/\b(shift|weekend|evening|night)s?\b/.test(jdNorm)) flags.push({ severity: 'low', text: 'Job involves shifts, evenings or weekends. Check availability.' });

        // Candidate feedback message (advisor can edit before sending)
        const firstName = candidateName.split(/\s+/)[0] || 'there';
        const goodPoints = strengths.slice(0, 2).map(s => s.text.replace(/\.$/, ''));
        const topActions = coaching.slice(0, 3).map((c, i) => `${i + 1}. ${c.candidateText || c.action}`);
        const candidateMessage = [
            `Hi ${firstName},`,
            '',
            `Thank you for sending your CV for the ${roleName}${employer ? ' at ' + employer : ''}. I've checked it against the job description.`,
            goodPoints.length ? `What's working well, your CV clearly shows: ${goodPoints.join('; ')}.` : 'There is a good base to build on.',
            '',
            topActions.length ? 'To give yourself the best chance, please update the following:' : '',
            ...topActions,
            '',
            'Only add things you have genuinely done, and be ready to talk about them at interview. Send me the updated CV and I\'ll check it again before you apply.',
            '',
            'Kind regards,',
        ].filter((l, i, a) => !(l === '' && a[i - 1] === '')).join('\n');

        return {
            engineVersion: ENGINE_VERSION,
            createdAt: now.toISOString(),
            job: { title: jobTitle, employer, description: jdText.slice(0, 8000) },
            candidate: { name: candidateName, wordCount: cv.words },
            score: {
                overall,
                requirements: requirementsScore,
                skills: skillsScore,
                experience: experienceScore,
                qualifications: qualificationsScore,
                quality: qualityScore,
                weights: { requirements: 45, skills: 20, experience: 15, qualifications: 10, quality: 10 },
            },
            verdict: { key, label: verdictLabels[key], action: verdictActions[key], reasons, confidence, confidenceNotes },
            requirements,
            skills,
            experience,
            qualifications,
            quality: { score: qualityScore, checks },
            keywords: atsKeywords(requirements, jdNorm, cv.norm, employer),
            strengths,
            concerns,
            coaching,
            interview: interview.slice(0, 8),
            flags,
            candidateMessage,
            ai: null,
        };
    }

    /** Compact findings sent to the server-side AI to build on. */
    function aiFindings(report) {
        return {
            overall: report.score.overall,
            verdict: report.verdict.key,
            years_required: report.experience.yearsRequired,
            years_estimated: report.experience.yearsEstimated,
            requirements: report.requirements.map(r => ({ requirement: r.text, priority: r.priority, status: r.status })),
        };
    }

    return { ENGINE_VERSION, analyse, aiFindings, _internal: { normalise, extractRequirements, analyseExperience, qualityChecks, findLexicon, SKILLS, QUALIFICATIONS } };
}));
