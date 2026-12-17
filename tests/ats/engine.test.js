// Run: node --test tests/ats/
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const AtsEngine = require('../../assets/js/ats-engine.js');

const fixture = (f) => fs.readFileSync(path.join(__dirname, 'fixtures', f), 'utf8');
const NOW = new Date('2026-12-17T10:00:00Z');
const run = (overrides = {}) => AtsEngine.analyse({
    cvText: fixture('hr-admin-cv.txt'), jdText: fixture('hr-admin-jd.txt'),
    jobTitle: 'HR Administrator', employer: 'Brightway Logistics', candidateName: 'Sarah Example', now: NOW, ...overrides,
});

test('extracts essential, desirable and duty requirements and ignores benefits', () => {
    const reqs = AtsEngine._internal.extractRequirements(fixture('hr-admin-jd.txt'));
    const by = p => reqs.filter(r => r.priority === p).map(r => r.text);
    assert.ok(by('essential').some(t => /Microsoft Office/.test(t)));
    assert.ok(by('essential').some(t => /GDPR/.test(t)));
    assert.ok(by('desirable').some(t => /CIPD/.test(t)));
    assert.ok(by('duty').some(t => /payroll/.test(t)));
    assert.ok(!reqs.some(r => /holiday|Pension|Salary/i.test(r.text)), 'benefits must be ignored');
    assert.ok(!reqs.some(r => /400 employees/.test(r.text)), 'about-us must be ignored');
});

test('estimates experience and finds the gap between roles', () => {
    const r = run();
    // Jun 2019-Dec 2020 (19 months) + Mar 2022-Dec 2026 (58 months) = 77 months
    assert.equal(r.experience.rolesWithDates, 2);
    assert.equal(r.experience.yearsEstimated, 6.4);
    assert.equal(r.experience.yearsRequired, 2);
    assert.equal(r.experience.gaps.length, 1);
    assert.equal(r.experience.gaps[0].months, 14);
    assert.equal(r.experience.currentlyEmployed, true);
});

test('matches requirements with CV evidence', () => {
    const r = run();
    const office = r.requirements.find(x => /Microsoft Office/.test(x.text));
    assert.equal(office.status, 'met');
    assert.match(office.evidence, /Excel|Outlook/);
    const gdpr = r.requirements.find(x => /GDPR/.test(x.text));
    assert.equal(gdpr.status, 'met');
    const payroll = r.requirements.find(x => /payroll/.test(x.text));
    assert.notEqual(payroll.status, 'met', 'payroll is not in the CV');
});

test('gives a sensible verdict, advisor outputs and a candidate message', () => {
    const r = run();
    assert.ok(r.score.overall >= 55 && r.score.overall <= 95, 'overall ' + r.score.overall);
    assert.ok(['shortlist', 'coach'].includes(r.verdict.key));
    assert.ok(r.verdict.reasons.length >= 2);
    assert.ok(r.strengths.length >= 2);
    assert.ok(r.coaching.length >= 2);
    assert.ok(r.interview.some(q => /between .* and /.test(q.question)), 'gap question expected');
    assert.ok(r.flags.some(f => /Gap of 14 months/.test(f.text)));
    assert.match(r.candidateMessage, /^Hi Sarah,/);
    assert.ok(r.qualifications.matched.includes('CIPD'));
    assert.ok(r.skills.matched.some(s => s.name === 'Excel'));
});

test('a weak, unrelated CV is not shortlisted and gets high-priority fixes', () => {
    const r = run({ cvText: 'John\nI like football and gaming. I worked in a cafe making coffee. I am a hard worker.' });
    assert.equal(r.verdict.key, 'not_ready');
    assert.equal(r.verdict.confidence, 'Low');
    assert.ok(r.coaching[0].priority === 'high');
    assert.ok(r.flags.some(f => /No dated work history/.test(f.text)));
});

test('quality checks flag unnecessary personal data', () => {
    const r = run({ cvText: fixture('hr-admin-cv.txt') + '\nDate of Birth: 01/02/1990\nMarital status: married\nReferences available on request' });
    const pd = r.quality.checks.find(c => c.id === 'personal_data');
    assert.equal(pd.pass, false);
    assert.match(pd.detail, /date of birth/);
    assert.equal(r.quality.checks.find(c => c.id === 'references').pass, false);
});

test('handles empty and odd input without throwing', () => {
    assert.doesNotThrow(() => AtsEngine.analyse({ cvText: '', jdText: '' }));
    assert.doesNotThrow(() => AtsEngine.analyse({ cvText: '2019 - 2018 - 2017 – present', jdText: 'x'.repeat(5000) }));
    const r = AtsEngine.analyse({ cvText: 'a', jdText: 'b' });
    assert.ok(Number.isFinite(r.score.overall));
});

test('report is JSON-serialisable and aiFindings is compact', () => {
    const r = run();
    const json = JSON.parse(JSON.stringify(r));
    assert.equal(json.engineVersion, '2.0');
    const f = AtsEngine.aiFindings(r);
    assert.ok(Array.isArray(f.requirements) && f.requirements.length > 0);
});
