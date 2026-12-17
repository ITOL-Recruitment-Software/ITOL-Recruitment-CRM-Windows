<?php
/**
 * ATS: optional AI insights, run on the server.
 *
 * The browser never sees the API key. Before anything is sent to the AI
 * provider, contact details (emails, phone numbers, links, postcodes,
 * National Insurance numbers, dates of birth) and the candidate's name are
 * removed from the CV text.
 *
 * Settings (.env):
 *   OPENROUTER_API_KEY      required to enable AI (AI is off without it)
 *   ATS_AI_MODEL            model id, default "openrouter/free"
 *   ATS_AI_DATA_COLLECTION  OpenRouter provider data policy, default "deny"
 *                           (only use providers that do not store/train on
 *                           prompts). Set to "allow" only after review.
 *   OPENROUTER_BASE_URL     default https://openrouter.ai/api/v1
 *
 * POST cv_text, jd_text, job_title, employer, contact_id (optional),
 *      findings (JSON summary from the built-in analysis), csrf_token
 */
require_once __DIR__ . '/../includes/ats.php';

[$username, $role] = ats_require_login($conn);
ats_require_post_csrf();

// ── Rate limit: 10 AI checks per 10 minutes per session ─────────────────
$now = time();
$window = array_values(array_filter(
    (array) ($_SESSION['ats_ai_calls'] ?? []),
    static fn($t) => is_int($t) && $t > $now - 600
));
if (count($window) >= 10) {
    session_write_close();
    ats_json(['success' => false, 'error' => 'AI limit reached (10 checks per 10 minutes). Please try again shortly.'], 429);
}
$window[] = $now;
$_SESSION['ats_ai_calls'] = $window;
session_write_close();

// ── Configuration ───────────────────────────────────────────────────────
$env = static fn(string $k, string $default = ''): string =>
    (string) ($_ENV[$k] ?? getenv($k) ?: $default);

$apiKey = trim($env('OPENROUTER_API_KEY'));
if ($apiKey === '') {
    ats_json(['success' => false, 'error' => 'AI insights are not configured on the server.'], 503);
}
$model          = trim($env('ATS_AI_MODEL', 'openrouter/free'));
$dataCollection = strtolower(trim($env('ATS_AI_DATA_COLLECTION', 'deny'))) === 'allow' ? 'allow' : 'deny';
$baseUrl        = rtrim($env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'), '/');

// ── Input ───────────────────────────────────────────────────────────────
$str = static fn(string $k, int $max): string =>
    mb_substr(trim(is_string($_POST[$k] ?? null) ? $_POST[$k] : ''), 0, $max);

$cvText   = $str('cv_text', 12000);
$jdText   = $str('jd_text', 8000);
$jobTitle = $str('job_title', 200);
$employer = $str('employer', 200);
$findings = json_decode(is_string($_POST['findings'] ?? null) ? $_POST['findings'] : '', true);
$findings = is_array($findings) ? $findings : [];

if (mb_strlen($cvText) < 100 || mb_strlen($jdText) < 50) {
    ats_json(['success' => false, 'error' => 'CV or job description is too short for AI insights.'], 400);
}

// ── Remove personal details before sending ───────────────────────────────
$names = [];
if (!empty($_POST['contact_id'])) {
    $contact = ats_load_contact($conn, (int) $_POST['contact_id'], $username, $role);
    if ($contact) {
        foreach ([$contact['name'] ?? '', $contact['surname'] ?? ''] as $part) {
            foreach (preg_split('/\s+/', trim((string) $part)) ?: [] as $token) {
                if (mb_strlen($token) >= 2) {
                    $names[] = $token;
                }
            }
        }
    }
}

function ats_redact(string $text, array $names): string
{
    $rules = [
        '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i'                                  => '[email]',
        '/\b(?:https?:\/\/|www\.)\S+/i'                                             => '[link]',
        '/\b(?:linkedin|github)\.com\/\S*/i'                                        => '[link]',
        '/\b[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}\b/i'                                  => '[postcode]',
        '/\b[A-Z]{2}\s?\d{2}\s?\d{2}\s?\d{2}\s?[A-D]\b/i'                         => '[NI number]',
        '/\b(?:date of birth|d\.?o\.?b\.?|born)\b[:\s]*[^\n]{0,40}/i'               => '[date of birth removed]',
    ];
    foreach ($rules as $pattern => $replacement) {
        $text = preg_replace($pattern, $replacement, $text) ?? $text;
    }
    // Phone numbers: start with +, ( or 0 and contain 10-13 digits
    // (so year ranges such as "2019 - 2022" are left alone).
    $text = preg_replace_callback(
        '/(?<![\w\/])[+(0][\d\s().-]{8,}\d(?![\w])/',
        static function (array $m): string {
            $digits = strlen(preg_replace('/\D/', '', $m[0]) ?? '');
            return ($digits >= 10 && $digits <= 13) ? '[phone]' : $m[0];
        },
        $text
    ) ?? $text;
    foreach ($names as $name) {
        $text = preg_replace('/\b' . preg_quote($name, '/') . '\b/iu', '[candidate]', $text) ?? $text;
    }
    return $text;
}

$cvForAi = ats_redact($cvText, $names);
$jdForAi = ats_redact($jdText, []);

// Short summary of the built-in analysis so the AI builds on it.
$findingsForAi = json_encode([
    'overall_score'        => $findings['overall'] ?? null,
    'verdict'              => $findings['verdict'] ?? null,
    'requirements'         => array_slice((array) ($findings['requirements'] ?? []), 0, 15),
    'years_required'       => $findings['years_required'] ?? null,
    'years_estimated'      => $findings['years_estimated'] ?? null,
], JSON_UNESCAPED_UNICODE);

$prompt = <<<PROMPT
You are an experienced UK recruitment advisor. You help job seekers on an employability programme get interviews. You are reviewing a candidate's CV against a job so another advisor can decide next steps and coach the candidate.

JOB TITLE: {$jobTitle}
EMPLOYER: {$employer}

JOB DESCRIPTION:
{$jdForAi}

CANDIDATE CV (personal details removed):
{$cvForAi}

BUILT-IN ANALYSIS (keyword-based, may miss synonyms):
{$findingsForAi}

Rules:
- Use UK English. Refer to the person as "the candidate".
- Base every statement on the CV text. Never invent experience, employers, dates or qualifications.
- Where the built-in analysis marks a requirement missing but the CV shows equivalent experience in other words, say so.
- Do not comment on or infer age, gender, ethnicity, nationality, religion, disability, health, family or other protected characteristics.
- Employment gaps can have valid reasons: suggest neutral questions, never judgements.
- Be specific and practical. No generic advice.

Respond with ONLY a JSON object, no markdown, in exactly this shape:
{
  "fit_summary": "2-3 sentences for the advisor: overall fit and the deciding factors",
  "recommendation": "shortlist | coach | not_ready",
  "strengths": ["up to 5 strengths, each citing CV evidence"],
  "concerns": ["up to 5 concerns or gaps relevant to this job"],
  "requirement_notes": [{"requirement": "short requirement text", "status": "met | partial | missing", "note": "evidence or what is missing"}],
  "coaching_actions": [{"priority": "high | medium | low", "action": "specific change to the CV or preparation", "example": "example wording the candidate could adapt, only using facts from the CV"}],
  "rewritten_bullets": [{"original": "a weak line from the CV", "improved": "stronger version using only facts in the CV"}],
  "interview_questions": [{"question": "question to ask", "purpose": "what it checks"}],
  "candidate_feedback": "A friendly 120-180 word message the advisor can send to the candidate: what is good, the top 3 changes to make, encouragement. No score."
}
Limits: requirement_notes up to 10, coaching_actions up to 6, rewritten_bullets up to 4, interview_questions up to 6.
PROMPT;

// ── Call the AI provider ────────────────────────────────────────────────
$body = json_encode([
    'model'           => $model,
    'messages'        => [['role' => 'user', 'content' => $prompt]],
    'temperature'     => 0.2,
    'max_tokens'      => 2200,
    'response_format' => ['type' => 'json_object'],
    'provider'        => ['data_collection' => $dataCollection],
], JSON_UNESCAPED_UNICODE);

$ch = curl_init($baseUrl . '/chat/completions');
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $body,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 60,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_HTTPHEADER     => [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
        'X-Title: ITOL Recruitment CRM ATS',
    ],
]);
$raw = curl_exec($ch);
$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);
curl_close($ch);

if ($raw === false || $httpCode < 200 || $httpCode >= 300) {
    $providerMessage = '';
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $providerMessage = (string) ($decoded['error']['message'] ?? '');
    }
    error_log("ats_ai: provider error HTTP {$httpCode} {$curlError} {$providerMessage}");
    $hint = ($dataCollection === 'deny' && stripos($providerMessage, 'data') !== false)
        ? ' No provider for this model meets the no-data-retention setting; choose another ATS_AI_MODEL.'
        : '';
    ats_json(['success' => false, 'error' => 'The AI service did not respond. The built-in analysis is still complete.' . $hint], 502);
}

$response = json_decode($raw, true);
$content = (string) ($response['choices'][0]['message']['content'] ?? '');
if (!preg_match('/\{[\s\S]*\}/', $content, $m) || !is_array($ai = json_decode($m[0], true))) {
    error_log('ats_ai: model did not return JSON');
    ats_json(['success' => false, 'error' => 'The AI response could not be read. The built-in analysis is still complete.'], 502);
}

// ── Keep only the expected fields, as plain text ─────────────────────────
$text = static fn($v, int $max = 600): string =>
    is_scalar($v) ? mb_substr(trim(strip_tags((string) $v)), 0, $max) : '';
$pick = static fn($v, array $allowed, string $default): string =>
    in_array(strtolower($text($v, 20)), $allowed, true) ? strtolower($text($v, 20)) : $default;
$list = static fn($v, int $max): array => array_slice(is_array($v) ? array_values($v) : [], 0, $max);

$clean = [
    'fit_summary'    => $text($ai['fit_summary'] ?? '', 900),
    'recommendation' => $pick($ai['recommendation'] ?? '', ['shortlist', 'coach', 'not_ready'], 'coach'),
    'strengths'      => array_values(array_filter(array_map(fn($s) => $text($s, 300), $list($ai['strengths'] ?? [], 5)))),
    'concerns'       => array_values(array_filter(array_map(fn($s) => $text($s, 300), $list($ai['concerns'] ?? [], 5)))),
    'requirement_notes' => array_map(fn($r) => [
        'requirement' => $text($r['requirement'] ?? '', 200),
        'status'      => $pick($r['status'] ?? '', ['met', 'partial', 'missing'], 'partial'),
        'note'        => $text($r['note'] ?? '', 400),
    ], array_filter($list($ai['requirement_notes'] ?? [], 10), 'is_array')),
    'coaching_actions' => array_map(fn($a) => [
        'priority' => $pick($a['priority'] ?? '', ['high', 'medium', 'low'], 'medium'),
        'action'   => $text($a['action'] ?? '', 400),
        'example'  => $text($a['example'] ?? '', 500),
    ], array_filter($list($ai['coaching_actions'] ?? [], 6), 'is_array')),
    'rewritten_bullets' => array_map(fn($b) => [
        'original' => $text($b['original'] ?? '', 400),
        'improved' => $text($b['improved'] ?? '', 400),
    ], array_filter($list($ai['rewritten_bullets'] ?? [], 4), 'is_array')),
    'interview_questions' => array_map(fn($q) => [
        'question' => $text($q['question'] ?? '', 300),
        'purpose'  => $text($q['purpose'] ?? '', 200),
    ], array_filter($list($ai['interview_questions'] ?? [], 6), 'is_array')),
    'candidate_feedback' => $text($ai['candidate_feedback'] ?? '', 2000),
    'model' => $model,
];

ats_json(['success' => true, 'ai' => $clean]);
