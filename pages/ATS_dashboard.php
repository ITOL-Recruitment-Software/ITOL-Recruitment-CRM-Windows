<?php
declare(strict_types=1);
session_start();

$timeout = 7200;
if (!isset($_SESSION['username'])) {
    header("Location: Login.php");
    exit();
}
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    session_unset();
    session_destroy();
    header("Location: Login.php");
    exit();
}
$_SESSION['LAST_ACTIVITY'] = time();

/* 
 Rate Limiting to 10 per 60 seconds
*/

$limit = 100 ; // limiting to only 100 / 60 seconds
$timeWindow = 60;

// Check current signed in user
$userId = $username ?? session_id();

$key = 'rate_limit_' . $userId;
$currentTime = time();

// Starting the Request Counter for Rate Limit :)
if (!isset($_SESSION[$key])) {
    $_SESSION[$key] = [
        'count' => 0,
        'start_time' => $currentTime
    ];
}

$rateLimit = &$_SESSION[$key];

// RESETING the Counter after the time window expires
if (($currentTime - $rateLimit['start_time']) >= $timeWindow) {
    $rateLimit['count'] = 0;
    $rateLimit['start_time'] = $currentTime;
}

// Checking Whether the limit has been over 10 in the last 60 Seconds
if ($rateLimit['count'] >= $limit) {
    http_response_code(429);

    header('Content-type: application/json');
    header('Retry-After: ' . (
        $timeWindow - ($currentTime - $rateLimit['start_time'])
    ));
    header('Location: ../404.php');

    /*
    echo json_encode([
        'success' => false, 
        'message' => 'Too many requests have been sent Weirdo!!! What 2 minutes then try again!!! :)'
    ]);
    */  

    exit;
}

// Count this Request
$rateLimit['count']++;
/*
// Continue processing the request in json
header('Content-Type: application/json');

echo json_encode([
    'success' => true, 
    'message' => 'Request accepted Nerd!!', 
    'requests_remaining' => $limit - $rateLimit['count']
]);

/*
This is the end of the rate limiting Hopefully it works :) and does not crash the server.
 */


require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';

// ── Load .env ──────────────────────────────────────────────
$envFile = dirname(__DIR__) . '/config/.env';
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        if (strpos($line, '=') === false) continue;
        [$name, $value] = array_map('trim', explode('=', $line, 2));
        $value = trim($value, "\"'");
        if (!array_key_exists($name, $_ENV)) {
            $_ENV[$name] = $value;
            putenv("$name=$value");
        }
    }
}
$openRouterKey = $_ENV['OPENROUTER_API_KEY'] ?? getenv('OPENROUTER_API_KEY') ?: '';

$username = $_SESSION['username'];
$csrfToken = CsrfToken::generate();

$role_stmt = $conn->prepare("SELECT username, email, profile_pic, role FROM users WHERE username = ?");
$role_stmt->bind_param("s", $username);
$role_stmt->execute();
$userData = $role_stmt->get_result()->fetch_assoc();
$role_stmt->close();

$current_role = $userData['role'] ?? 'staff';
$profile_pic  = $userData['profile_pic'] ?? '../assets/img/ProfileLogo.jpg';

if (!in_array(strtolower($current_role), ['boss', 'staff'])) {
    header("Location: Login.php");
    exit();
}

function getClientIP(): string {
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) return $_SERVER['HTTP_CLIENT_IP'];
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
}

$s = $conn->prepare("UPDATE users SET last_login_time = NOW(), last_ip_address = ?, last_page_visited = ? WHERE username = ?");
$ip = getClientIP();
$pg = basename($_SERVER['PHP_SELF']);
$s->bind_param("sss", $ip, $pg, $username);
$s->execute();
$s->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ATS CV Checker | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?: time() ?>">
    <link rel="stylesheet" href="../assets/css/ats.css?v=<?= @filemtime(__DIR__ . '/../assets/css/ats.css') ?: time() ?>">
    <style>
        .menu-toggle{display:none;align-items:center;justify-content:center;width:42px;height:42px;border:none;border-radius:12px;background:rgba(0,178,169,.1);color:#00B2A9;font-size:1.4rem;cursor:pointer}
        .sidebar-overlay{display:none;position:fixed;inset:0;background:rgba(27,29,33,.45);z-index:1090;opacity:0;transition:opacity .25s}
        .sidebar-overlay.show{display:block;opacity:1}
        body.menu-open{overflow:hidden}
        @media(max-width:1200px){
            .menu-toggle{display:inline-flex}
            .sidebar{display:flex!important;flex-direction:column;position:fixed;top:var(--top-nav-height,72px);left:0;width:min(280px,85vw);height:calc(100vh - var(--top-nav-height,72px));z-index:1100;transform:translateX(-105%);transition:transform .28s cubic-bezier(.4,0,.2,1);box-shadow:var(--shadow-lg);background:rgba(255,255,255,.97);overflow-y:auto}
            .sidebar.open{transform:translateX(0)}
            .welcome-text{display:none}
        }
        .profile-dropdown{display:none;position:absolute;right:0;top:48px;background:#fff;border:1px solid var(--color-border);border-radius:12px;box-shadow:var(--shadow-md);min-width:180px;z-index:50;padding:8px}
        .profile-dropdown.show{display:block}
        .profile-dropdown a{display:block;padding:10px 12px;text-decoration:none;color:inherit;font-size:.88rem;border-radius:8px}
        .profile-dropdown a:hover{background:rgba(0,178,169,.08)}
        .profile-menu-container{position:relative}
    </style>
</head>
<body>
<header class="top-nav">
    <div class="nav-content">
        <button type="button" class="menu-toggle" id="menuToggle" aria-label="Open menu" aria-expanded="false"><i class="bi bi-list"></i></button>
        <a href="Boss_dashboard.php" class="brand-logo"><img src="../assets/img/ITOL_logo.png" alt="ABS" onerror="this.style.display='none'"></a>
        <div class="user-actions">
            <span class="welcome-text">Welcome back, <strong><?= htmlspecialchars($username ?? '') ?></strong></span>
            <div class="profile-menu-container">
                <img src="<?= htmlspecialchars($profile_pic ?? '../assets/img/ProfileLogo.jpg') ?>" alt="Profile" class="nav-profile-pic"
                     onclick="toggleProfileMenu()"
                     onerror="this.src='https://ui-avatars.com/api/?name=User&background=00B2A9&color=fff'">
                <div id="profileDropdown" class="profile-dropdown">
                    <a href="javascript:void(0)" onclick="openProfilePopup()"><i class="bi bi-person"></i> My Profile</a>
                    <a href="logout.php"><i class="bi bi-box-arrow-right"></i> Logout</a>
                </div>
            </div>
        </div>
    </div>
    <div id="profilePopup" style="display:none;">
        <h2>Edit Profile</h2>
        <img id="profilePicPreview" src="" alt="" style="width:80px;height:80px;border-radius:50%;object-fit:cover;">
        <input type="text" id="profilePicUrl" placeholder="Image URL">
        <div class="input-row">
            <input type="text" id="profileName" placeholder="Full Name">
            <input type="email" id="profileEmail" placeholder="Email">
        </div>
        <button type="button" onclick="saveProfile()">Save Changes</button>
    </div>
</header>

<aside class="sidebar">
    <a href="Boss_dashboard.php" class="sidebar-item"><i class="bi bi-speedometer2"></i><span>Dashboard</span></a>
    <a href="ATS_dashboard.php" class="sidebar-item active"><i class="bi bi-kanban"></i><span>ATS System</span></a>
    <a href="contacts.php" class="sidebar-item"><i class="bi bi-person-rolodex"></i><span>Contacts</span></a>
    <a href="reports.php" class="sidebar-item"><i class="bi bi-bar-chart-line"></i><span>Reports</span></a>
    <a href="settings.php" class="sidebar-item"><i class="bi bi-gear"></i><span>Settings</span></a>
    <div class="sidebar-support">
        <h6>Need Help?</h6>
        <p>Contact support team</p>
        <a href="support.php" class="support-btn">Contact Support</a>
    </div>
</aside>

<main class="dashboard-container">
<div class="main-content">

    <div class="ats-hero">
        <div>
            <h1><i class="bi bi-file-earmark-check" style="color:var(--color-vibrant-teal)"></i> ATS CV Checker</h1>
            <p>Match CV to job description · keyword &amp; skills analysis · optional AI rewrite · client-side by default</p>
        </div>
        <span class="ats-badge"><i class="bi bi-shield-check"></i> Privacy-first analysis</span>
    </div>

    <div class="ats-workspace">
        <!-- LEFT: inputs -->
        <div id="input-area">
            <div class="glass-panel">
                <h3><i class="bi bi-file-person"></i> CV / Resume</h3>
                <div class="drop-zone" id="drop-zone">
                    <input type="file" id="cv-file" accept=".pdf,.docx,.doc,.txt">
                    <i class="bi bi-cloud-arrow-up"></i>
                    <strong>Drop CV here or click to browse</strong>
                    <span>PDF, DOCX, DOC, TXT</span>
                </div>
                <div id="file-chip-wrap" style="text-align:center;"></div>
                <div class="divider-or">OR PASTE TEXT</div>
                <div class="fg">
                    <label for="cv-text">CV Text</label>
                    <textarea id="cv-text" rows="9" placeholder="Paste full CV text here…"></textarea>
                </div>
            </div>

            <div class="glass-panel">
                <h3><i class="bi bi-file-text"></i> Job Description</h3>
                <div class="fg">
                    <label for="job-title">Job Title</label>
                    <input type="text" id="job-title" placeholder="e.g. Project Manager">
                </div>
                <div class="fg">
                    <label for="jd-text">Full job description</label>
                    <textarea id="jd-text" rows="8" placeholder="Paste the full job description for better keyword matching…"></textarea>
                </div>
            </div>

            <div class="glass-panel">
                <h3><i class="bi bi-robot"></i> AI Enhancement (optional)</h3>
                <div class="fg">
                    <label for="ai-model">Model</label>
                    <select id="ai-model">
                        <option value="openrouter/free">Free Models Router</option>
                        <option value="none">Local analysis only (no AI)</option>
                    </select>
                </div>
                <button type="button" class="btn-primary" id="analyse-btn" onclick="runAnalysis()" style="width:100%;margin-top:4px;">
                    <i class="bi bi-lightning-charge"></i> Analyse CV
                </button>
            </div>
        </div>

        <!-- RIGHT: results -->
        <div class="results-sticky">
            <div class="glass-panel" id="report">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
                    <h3 style="margin:0;"><i class="bi bi-graph-up"></i> Results</h3>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;">
                        <button type="button" class="btn-sm" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
                        <button type="button" class="btn-sm" id="tailor-btn" style="display:none;"><i class="bi bi-magic"></i> Tailor CV</button>
                    </div>
                </div>

                <div style="text-align:center;margin-bottom:18px;">
                    <div class="score-ring" id="r-ring">
                        <span class="s-num" id="r-score">—</span>
                        <span class="s-lbl">Match</span>
                    </div>
                    <div id="r-name" style="font-weight:700;margin-bottom:4px;"></div>
                    <div id="r-verdict" style="color:var(--color-muted);font-size:0.9rem;"></div>
                </div>

                <div id="r-summary-box" class="tip-card"></div>
                <div id="r-breakdown"></div>

                <div class="check-section-title">Keywords</div>
                <div style="display:flex;gap:16px;flex-wrap:wrap;font-size:0.82rem;margin-bottom:8px;">
                    <span>Hits: <strong id="r-hit-count">0</strong></span>
                    <span>Misses: <strong id="r-miss-count">0</strong></span>
                </div>
                <div class="tag-wrap" id="r-hits"></div>
                <div class="tag-wrap" id="r-misses"></div>

                <div class="check-section-title">Hard skills</div>
                <div style="font-size:0.82rem;margin-bottom:6px;">Hit <strong id="r-hard-hit-count">0</strong> · Miss <strong id="r-hard-miss-count">0</strong></div>
                <div class="tag-wrap" id="r-hard-hits"></div>
                <div class="tag-wrap" id="r-hard-misses"></div>

                <div class="check-section-title">Soft skills</div>
                <div style="font-size:0.82rem;margin-bottom:6px;">Hit <strong id="r-soft-hit-count">0</strong> · Miss <strong id="r-soft-miss-count">0</strong></div>
                <div class="tag-wrap" id="r-soft-hits"></div>
                <div class="tag-wrap" id="r-soft-misses"></div>

                <div id="r-ai-panel" style="display:none;margin-top:16px;">
                    <div class="check-section-title">AI insights</div>
                    <div id="r-ai-content" class="tip-card"></div>
                </div>

                <div id="r-kw-table"></div>
            </div>

            <div class="glass-panel" id="tailored-panel" style="display:none;">
                <h3><i class="bi bi-magic"></i> Tailored CV</h3>
                <p style="font-size:0.85rem;color:var(--color-muted);margin:0 0 12px;">AI rewrites the CV to better match the job — without inventing experience.</p>
                <div id="tailored-preview-wrap">
                    <div class="tailored-preview" id="tailored-preview"></div>
                </div>
                <div class="tailored-actions">
                    <button type="button" class="btn-sm" onclick="downloadTailoredPdf && downloadTailoredPdf()"><i class="bi bi-file-earmark-pdf"></i> Download PDF</button>
                </div>
            </div>

            <div class="glass-panel" id="empty-hint">
                <h3><i class="bi bi-lightbulb"></i> How it works</h3>
                <div class="tip-card"><strong>1.</strong> Upload or paste the candidate CV.</div>
                <div class="tip-card"><strong>2.</strong> Paste the target job description.</div>
                <div class="tip-card"><strong>3.</strong> Click Analyse for match score, keyword gaps, and tips.</div>
                <div class="tip-card"><strong>Tip:</strong> Longer, complete JDs produce more accurate keyword matching.</div>
            </div>
        </div>
    </div>

</div>
</main>

<div id="toast" role="status"></div>
<div id="pdf-template"></div>
<div id="tailored-pdf-template"></div>

<script>

pdfjsLib.GlobalWorkerOptions.workerSrc =
    'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';

const userProfileData = <?= json_encode($userData) ?>;
const CSRF_TOKEN = <?= json_encode($csrfToken) ?>;
const OPENROUTER_API_KEY = <?= json_encode($openRouterKey) ?>;

function toggleProfileMenu() {
    document.getElementById('profileDropdown').classList.toggle('show');
}
function openProfilePopup() {
    document.getElementById('profileName').value = userProfileData.username || '';
    document.getElementById('profileEmail').value = userProfileData.email || '';
    document.getElementById('profilePicUrl').value = userProfileData.profile_pic || '';
    document.getElementById('profilePicPreview').src = userProfileData.profile_pic || '../assets/img/ProfileLogo.jpg';
    document.getElementById('profilePopup').style.display = 'block';
    document.getElementById('profileDropdown').classList.remove('show');
}
function saveProfile() {
    fetch('../actions/update_profile.php', {
        method: 'POST',
        credentials: 'include',
        headers: { 'X-CSRF-Token': CSRF_TOKEN },
        body: new URLSearchParams({
            name: document.getElementById('profileName').value,
            email: document.getElementById('profileEmail').value,
            pic: document.getElementById('profilePicUrl').value,
            csrf_token: CSRF_TOKEN,
        })
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            document.getElementById('profilePopup').style.display = 'none';
            location.reload();
        } else {
            alert('Error: ' + d.message);
        }
    });
}
window.onclick = e => {
    if (!e.target.matches('.nav-profile-pic')) {
        const dd = document.getElementById('profileDropdown');
        if (dd) dd.classList.remove('show');
    }
};

function toast(msg, ok = true) {
    const t = document.getElementById('toast');
    t.textContent = msg;
    t.style.background = ok ? '#065f46' : '#dc3545';
    t.classList.add('show');
    setTimeout(() => t.classList.remove('show'), 3200);
}

let cvRawText = '';
let lastResults = null;
let lastTailoredHTML = '';

const dz = document.getElementById('drop-zone');
const fi = document.getElementById('cv-file');
dz.addEventListener('dragover', e => { e.preventDefault(); dz.classList.add('over'); });
dz.addEventListener('dragleave', () => dz.classList.remove('over'));
dz.addEventListener('drop', e => {
    e.preventDefault();
    dz.classList.remove('over');
    fi.files = e.dataTransfer.files;
    fi.dispatchEvent(new Event('change'));
});
fi.addEventListener('change', async () => {
    const file = fi.files[0];
    if (!file) return;
    const wrap = document.getElementById('file-chip-wrap');
    wrap.innerHTML = `<div class="file-chip"><i class="bi bi-file-earmark-check"></i>${file.name}</div>`;
    try {
        cvRawText = await extractText(file);
        document.getElementById('cv-text').value = cvRawText;
        toast('File parsed successfully ✓');
    } catch (e) {
        toast('Could not parse file: ' + e.message, false);
    }
});

async function extractText(file) {
    const name = file.name.toLowerCase();
    if (name.endsWith('.txt')) {
        return new Promise((res, rej) => {
            const r = new FileReader();
            r.onload = e => res(e.target.result);
            r.onerror = () => rej(new Error('Could not read file'));
            r.readAsText(file);
        });
    }
    if (name.endsWith('.pdf')) return extractPDF(file);
    if (name.endsWith('.docx') || name.endsWith('.doc')) return extractDOCX(file);
    throw new Error('Unsupported file type. Please use PDF, DOCX, or TXT.');
}
async function extractPDF(file) {
    const ab = await file.arrayBuffer();
    const pdf = await pdfjsLib.getDocument({ data: ab }).promise;
    let text = '';
    for (let i = 1; i <= pdf.numPages; i++) {
        const page = await pdf.getPage(i);
        const content = await page.getTextContent();
        text += content.items.map(s => s.str).join(' ') + '\n';
    }
    if (!text.trim()) throw new Error('PDF appears to be scanned/image-only — please paste the text manually.');
    return text;
}
async function extractDOCX(file) {
    const ab = await file.arrayBuffer();
    const res = await mammoth.extractRawText({ arrayBuffer: ab });
    if (!res.value.trim()) throw new Error('Could not extract text from DOCX.');
    return res.value;
}

function normalise(txt) {
    return txt.toLowerCase()
        .replace(/[^a-z0-9\s+#./-]/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
}

const STOP = new Set([
    'a','about','above','after','again','against','all','am','an','and','any','are','aren','as','at',
    'be','because','been','before','being','below','between','both','but','by',
    'can','cannot','could','couldn','did','didn','do','does','doesn','doing','don','down','during',
    'each','few','for','from','further','had','hadn','has','hasn','have','haven','having','he','her','here','hers','herself','him','himself','his','how',
    'i','if','in','into','is','isn','it','its','itself','just','ll','m','me','might','mightn','more','most','must','mustn','my','myself',
    'no','nor','not','now','of','off','on','once','only','or','other','our','ours','ourselves','out','over','own',
    're','s','same','shan','she','should','shouldn','so','some','such','t','than','that','the','their','theirs','them','themselves','then','there','these','they','this','those','through','to','too',
    'under','until','up','ve','very','was','wasn','we','were','weren','what','when','where','which','while','who','whom','why','will','with','won','would','wouldn',
    'you','your','yours','yourself','yourselves',
    'ability','able','across','also','applicant','application','apply','based','candidate','candidates','company',
    'description','development','duties','ensure','etc','experience','following','good','high','ideal','including',
    'job','key','knowledge','level','looking','make','manage','must','new','opportunity','organisation','organization',
    'please','position','preferred','provide','qualifications','required','requirements','responsibilities',
    'responsible','role','skills','strong','successful','support','team','time','use','used','using','well','within',
    'work','working','year','years','need','needs','want','wants','seek','seeking','join','joining',
    'assist','alongside','prepare','document','maintain','develop','producing','ensuring','demonstrating'
]);

function singularise(word) {
    if (word.length < 4) return word;
    if (word.endsWith('ies') && word.length > 5) return word.slice(0, -3) + 'y';
    if (word.endsWith('sses') || word.endsWith('ches') || word.endsWith('shes')) return word.slice(0, -2);
    if (word.endsWith('s') && !word.endsWith('ss') && !word.endsWith('us') && !word.endsWith('is')) {
        return word.slice(0, -1);
    }
    return word;
}
function isGoodToken(token) {
    if (token.length < 3 || token.length > 25) return false;
    if (/^\d+$/.test(token)) return false;
    if ((token.match(/[aeiou]/gi) || []).length < 1 && token.length > 4) return false;
    if (STOP.has(token) || STOP.has(singularise(token))) return false;
    if (token.includes('.') || token.endsWith('.') || token.startsWith('.')) return false;
    return true;
}

const TECH_BOOST = new Set([
    'python','javascript','typescript','java','react','angular','vue','node','nodejs','aws','azure','gcp',
    'docker','kubernetes','sql','mysql','postgresql','mongodb','git','ci','cd','devops','agile','scrum',
    'machine','learning','data','analysis','excel','tableau','powerbi','api','rest','graphql','linux',
    'html','css','php','laravel','django','flask','spring','microservices','terraform','ansible',
    'crm','erp','sap','oracle','power','bi'
]);

function extractKeywords(text) {
    const norm = normalise(text);
    const words = norm.split(/\s+/).filter(w => w.length > 1);
    const freq = {};

    words.forEach(w => {
        const clean = singularise(w);
        if (isGoodToken(clean)) {
            let weight = 1;
            if (TECH_BOOST.has(clean)) weight = 2.0;
            freq[clean] = (freq[clean] || 0) + weight;
        }
    });

    for (let i = 0; i < words.length - 1; i++) {
        const a = singularise(words[i]);
        const b = singularise(words[i + 1]);
        if (!isGoodToken(a) || !isGoodToken(b)) continue;
        const bi = a + ' ' + b;
        if (bi.length > 30) continue;
        if (STOP.has(a) || STOP.has(b)) continue;
        let weight = 1.4;
        if (TECH_BOOST.has(a) || TECH_BOOST.has(b)) weight = 2.2;
        freq[bi] = (freq[bi] || 0) + weight;
    }

    for (let i = 0; i < words.length - 2; i++) {
        const a = singularise(words[i]);
        const b = singularise(words[i + 1]);
        const c = singularise(words[i + 2]);
        if (!isGoodToken(a) || !isGoodToken(b) || !isGoodToken(c)) continue;
        const tri = a + ' ' + b + ' ' + c;
        if (tri.length > 38) continue;
        if (TECH_BOOST.has(a) || TECH_BOOST.has(b) || TECH_BOOST.has(c)) {
            freq[tri] = (freq[tri] || 0) + 2.4;
        }
    }

    return Object.entries(freq)
        .filter(([token, count]) => {
            if (!token.includes(' ') && token.length > 18) return false;
            if (!token.includes(' ') && count < 2.0) return false;
            if (token.includes(' ') && count < 1.8) return false;
            return true;
        })
        .sort((a, b) => b[1] - a[1])
        .slice(0, 45)
        .map(([w]) => w);
}

const SOFT_SKILLS = new Set([
    'communication','teamwork','leadership','problem solving','problem-solving',
    'time management','adaptability','creativity','critical thinking','emotional intelligence',
    'collaboration','interpersonal','negotiation','conflict resolution','presentation',
    'public speaking','active listening','empathy','motivation','resilience',
    'decision making','decision-making','organisational','organizational','multitasking',
    'attention to detail','work ethic','initiative','flexibility','patience',
    'customer service','stakeholder management','mentoring','coaching','influencing'
]);

const HARD_SKILLS = new Set([
    'python','javascript','typescript','java','c++','c#','php','ruby','go','rust',
    'react','angular','vue','node','nodejs','express','django','flask','spring','laravel',
    'html','css','sass','tailwind','bootstrap',
    'sql','mysql','postgresql','mongodb','redis','oracle','sqlite',
    'aws','azure','gcp','docker','kubernetes','terraform','ansible','jenkins','ci/cd',
    'git','github','gitlab','linux','bash','powershell',
    'machine learning','deep learning','data analysis','data science','tableau','power bi','excel',
    'api','rest','graphql','microservices','agile','scrum','devops',
    'project management','risk management','budgeting','forecasting','seo','sem',
    'salesforce','hubspot','sap','crm','erp','quickbooks','accounting','financial modelling',
    'cad','solidworks','autocad','photoshop','illustrator','figma','ui/ux'
]);

function extractSkills(text) {
    const norm = normalise(text);
    const words = norm.split(/\s+/);
    const foundSoft = new Set();
    const foundHard = new Set();

    words.forEach(w => {
        const clean = singularise(w);
        if (SOFT_SKILLS.has(clean)) foundSoft.add(clean);
        if (HARD_SKILLS.has(clean)) foundHard.add(clean);
    });

    for (let i = 0; i < words.length - 1; i++) {
        const phrase = singularise(words[i]) + ' ' + singularise(words[i + 1]);
        if (SOFT_SKILLS.has(phrase)) foundSoft.add(phrase);
        if (HARD_SKILLS.has(phrase)) foundHard.add(phrase);
    }

    return { soft: Array.from(foundSoft), hard: Array.from(foundHard) };
}

function countInCV(kw, normCV) {
    const escaped = kw.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    let re = new RegExp('\\b' + escaped + '\\b', 'g');
    let count = (normCV.match(re) || []).length;
    if (count === 0 && !kw.includes(' ')) {
        const plural = kw.endsWith('y') ? kw.slice(0, -1) + 'ies' : kw + 's';
        re = new RegExp('\\b' + plural.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\b', 'g');
        count = (normCV.match(re) || []).length;
    }
    return count;
}

function scoreCV(cvText, jdText) {
    const normCV = normalise(cvText);
    const jdKws = extractKeywords(jdText);
    const hits = [], misses = [], kwFreqs = [];

    jdKws.forEach(kw => {
        const freq = countInCV(kw, normCV);
        kwFreqs.push({ kw, freq, inJD: true });
        if (freq > 0) hits.push(kw);
        else misses.push(kw);
    });

    const kwScore = jdKws.length > 0 ? Math.round((hits.length / jdKws.length) * 100) : 0;

    const jdSkills = extractSkills(jdText);
    const cvSkills = extractSkills(cvText);

    const softHits = jdSkills.soft.filter(s => cvSkills.soft.includes(s));
    const softMisses = jdSkills.soft.filter(s => !cvSkills.soft.includes(s));
    const softScore = jdSkills.soft.length > 0
        ? Math.round((softHits.length / jdSkills.soft.length) * 100)
        : 100;

    const hardHits = jdSkills.hard.filter(s => cvSkills.hard.includes(s));
    const hardMisses = jdSkills.hard.filter(s => !cvSkills.hard.includes(s));
    const hardScore = jdSkills.hard.length > 0
        ? Math.round((hardHits.length / jdSkills.hard.length) * 100)
        : 100;

    const hasEmail = /[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/i.test(cvText);
    const hasPhone = /(\+?\d[\d\s\-().]{8,}\d)/.test(cvText);
    const hasLinkedIn = /linkedin\.com/i.test(cvText);
    const hasGitHub = /github\.com/i.test(cvText);
    const wordCount = cvText.trim().split(/\s+/).length;
    const pageEst = Math.max(1, Math.round(wordCount / 400));
    const hasSummary = /(summary|profile|objective|about me)/i.test(cvText);
    const hasExp = /(experience|employment|work history|career)/i.test(cvText);
    const hasEdu = /(education|degree|university|college|qualification)/i.test(cvText);
    const hasSkills = /(skills|technologies|competencies|tools)/i.test(cvText);
    const hasAchieve = /(\d+%|\d+ percent|increased|decreased|reduced|improved|delivered|managed|led|saved|achieved)/i.test(cvText);
    const hasDates = /(20\d{2}|19\d{2})/g.test(cvText);
    const hasBullets = /[•·▸▪◦‣\-–—]\s/.test(cvText);
    const hasAllCaps = (cvText.match(/\b[A-Z]{5,}\b/g) || []).length > 12;
    const hasTable = /\|.*\|/.test(cvText);

    const formatChecks = [
        { label:'Contact Email', pass:hasEmail, detail: hasEmail ? 'Email address detected' : 'No email found — add one' },
        { label:'Phone Number', pass:hasPhone, detail: hasPhone ? 'Phone number detected' : 'No phone number found' },
        { label:'LinkedIn Profile', pass:hasLinkedIn, detail: hasLinkedIn ? 'LinkedIn URL present' : 'Consider adding your LinkedIn URL' },
        { label:'Summary / Profile', pass:hasSummary, detail: hasSummary ? 'Professional summary section found' : 'Add a summary/profile section at the top' },
        { label:'Experience Section', pass:hasExp, detail: hasExp ? 'Experience section detected' : 'Add a clear Work Experience section' },
        { label:'Education Section', pass:hasEdu, detail: hasEdu ? 'Education section detected' : 'Add an Education section' },
        { label:'Skills Section', pass:hasSkills, detail: hasSkills ? 'Skills section detected' : 'Add a dedicated Skills / Technologies section' },
        { label:'Quantified Achievements', pass:hasAchieve, detail: hasAchieve ? 'Numbers / metrics found' : 'Add measurable outcomes (%, numbers, results)' },
        { label:'Employment Dates', pass:hasDates, detail: hasDates ? 'Year references found' : 'Add dates to your work history' },
        { label:'Bullet Points', pass:hasBullets, detail: hasBullets ? 'Bullet points used' : 'Use bullet points for easier ATS parsing' },
        { label:'CV Length', pass: pageEst>=1 && pageEst<=3, detail:`Estimated ${pageEst} page${pageEst!==1?'s':''} (${wordCount} words) — ideal is 1-3 pages` },
        { label:'No ALL-CAPS Abuse', pass:!hasAllCaps, detail: hasAllCaps ? 'Excessive ALL-CAPS detected — ATS may misparse' : 'Capitalisation looks normal' },
        { label:'No Complex Tables', pass:!hasTable, detail: hasTable ? 'Table-like structure detected — some ATS cannot parse tables' : 'No problematic table structures' },
    ];

    const jobTitle = document.getElementById('job-title').value.trim();
    const titleMatch = jobTitle ? normCV.includes(normalise(jobTitle)) : false;

    const searchChecks = [
        { label:'Keyword Density', pass: kwScore >= 50, detail:`${kwScore}% of JD keywords found in your CV` },
        { label:'Job Title Match', pass: titleMatch, detail: titleMatch ? 'Job title from JD found in CV' : 'Job title not found in CV — consider adding it' },
        { label:'GitHub / Portfolio', pass: hasGitHub || hasLinkedIn, detail: hasGitHub ? 'GitHub link detected' : hasLinkedIn ? 'LinkedIn detected' : 'No portfolio links found' },
        { label:'Word Count Adequate', pass: wordCount >= 300, detail:`${wordCount} words — ${wordCount < 300 ? 'too short, aim for 300+' : 'good length'}` },
    ];

    const formatScore = Math.round((formatChecks.filter(c => c.pass).length / formatChecks.length) * 100);
    const searchScore = Math.round((searchChecks.filter(c => c.pass).length / searchChecks.length) * 100);

    const overall = Math.round(
        kwScore   * 0.05 +
        softScore * 0.20 +
        hardScore * 0.25 +
        formatScore * 0.30 +
        searchScore * 0.20
    );

    return {
        overall, kwScore, softScore, hardScore, formatScore, searchScore,
        hits, misses, softHits, softMisses, hardHits, hardMisses,
        kwFreqs, formatChecks, searchChecks, wordCount, pageEst, cvText
    };
}

async function runAnalysis() {
    const cvText = document.getElementById('cv-text').value.trim();
    const jdText = document.getElementById('jd-text').value.trim();
    const title = document.getElementById('job-title').value.trim() || 'Role';
    const aiKey = (typeof OPENROUTER_API_KEY === 'string') ? OPENROUTER_API_KEY.trim() : '';

    if (!cvText) { toast('Please upload or paste your CV first.', false); return; }
    if (!jdText) { toast('Please paste a job description for keyword matching.', false); return; }

    const btn = document.getElementById('analyse-btn');
    btn.disabled = true;
    btn.innerHTML = '<div class="spinner"></div> Analysing…';

    try {
        const res = scoreCV(cvText, jdText);
        lastResults = { ...res, jdText, title };
        renderReport(res, title);

        if (aiKey) {
            btn.innerHTML = '<div class="spinner"></div> AI analysing missing keywords…';
            await runAI(cvText, jdText, title, aiKey, res);
        } else {
            toast('AI analysis skipped — OPENROUTER_API_KEY not set in .env');
        }

        document.getElementById('input-area').style.display = 'none';
        document.getElementById('report').style.display = 'block';
        document.getElementById('report').scrollIntoView({ behavior:'smooth', block:'start' });
        toast('Analysis complete!');
    } catch (e) {
        console.error(e);
        toast('Error: ' + e.message, false);
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-lightning-charge-fill"></i> Analyse CV';
    }
}

function renderReport(res, title) {
    document.getElementById('r-name').textContent = title;
    const ring = document.getElementById('r-ring');
    const score = res.overall;
    ring.className = 'score-ring ' + (score >= 75 ? 'ring-great' : score >= 50 ? 'ring-good' : 'ring-weak');
    document.getElementById('r-score').textContent = score;
    document.getElementById('r-verdict').textContent = score >= 75 ? '✅ Strong Match' : score >= 50 ? '⚠️ Good Potential' : '❌ Needs Work';
    document.getElementById('r-verdict').style.color = score >= 75 ? '#065f46' : score >= 50 ? '#92400e' : '#991b1b';

    document.getElementById('r-summary-box').textContent =
        score >= 75
            ? `Your CV scores ${res.overall}/100. Soft skills ${res.softScore}%, Hard skills ${res.hardScore}%, Format ${res.formatScore}%. Keyword match is only 5% of the score.`
            : score >= 50
            ? `Overall ${res.overall}/100. Focus on soft skills (${res.softScore}%) and hard skills (${res.hardScore}%) to improve further.`
            : `Overall ${res.overall}/100. Priority: strengthen soft skills (${res.softScore}%) and hard skills (${res.hardScore}%), then improve format.`;

    const bd = document.getElementById('r-breakdown');
    bd.innerHTML = '';
    [
        ['Keyword Match (5%)',  res.kwScore,   '#00B2A9'],
        ['Soft Skills (20%)',   res.softScore, '#9B5DE5'],
        ['Hard Skills (25%)',   res.hardScore, '#fd7e14'],
        ['Format & ATS (30%)',  res.formatScore,'#0d6efd'],
        ['Searchability (20%)', res.searchScore,'#20c997'],
        ['Overall Score',       res.overall,   res.overall>=75?'#065f46':res.overall>=50?'#f59e0b':'#ef4444']
    ].forEach(([lbl,val,col]) => {
        const div = document.createElement('div');
        div.className = 'prog-row';
        div.innerHTML = `<span style="font-size:0.8rem;color:var(--color-muted);">${lbl}</span>
            <div class="prog-bg"><div class="prog-fill" style="width:${val}%;background:${col};"></div></div>
            <span class="prog-val" style="color:${col};">${val}%</span>`;
        bd.appendChild(div);
    });

    const hitsEl = document.getElementById('r-hits');
    const missEl = document.getElementById('r-misses');
    hitsEl.innerHTML = ''; missEl.innerHTML = '';
    document.getElementById('r-hit-count').textContent = res.hits.length;
    document.getElementById('r-miss-count').textContent = res.misses.length;
    res.hits.slice(0,45).forEach(k => { const s=document.createElement('span'); s.className='tag tag-hit'; s.textContent=k; hitsEl.appendChild(s); });
    res.misses.slice(0,45).forEach(k => { const s=document.createElement('span'); s.className='tag tag-miss'; s.textContent=k; missEl.appendChild(s); });

    const softHitsEl = document.getElementById('r-soft-hits');
    const softMissEl = document.getElementById('r-soft-misses');
    softHitsEl.innerHTML = ''; softMissEl.innerHTML = '';
    document.getElementById('r-soft-hit-count').textContent = res.softHits.length;
    document.getElementById('r-soft-miss-count').textContent = res.softMisses.length;
    res.softHits.forEach(k => { const s=document.createElement('span'); s.className='tag tag-hit'; s.textContent=k; softHitsEl.appendChild(s); });
    res.softMisses.forEach(k => { const s=document.createElement('span'); s.className='tag tag-miss'; s.textContent=k; softMissEl.appendChild(s); });

    const hardHitsEl = document.getElementById('r-hard-hits');
    const hardMissEl = document.getElementById('r-hard-misses');
    hardHitsEl.innerHTML = ''; hardMissEl.innerHTML = '';
    document.getElementById('r-hard-hit-count').textContent = res.hardHits.length;
    document.getElementById('r-hard-miss-count').textContent = res.hardMisses.length;
    res.hardHits.forEach(k => { const s=document.createElement('span'); s.className='tag tag-hit'; s.textContent=k; hardHitsEl.appendChild(s); });
    res.hardMisses.forEach(k => { const s=document.createElement('span'); s.className='tag tag-miss'; s.textContent=k; hardMissEl.appendChild(s); });

    const normCV = normalise(res.cvText);
    const tbody = document.querySelector('#r-kw-table tbody');
    tbody.innerHTML = '';
    const allKws = [...res.hits.map(k=>({k,hit:true})), ...res.misses.map(k=>({k,hit:false}))];
    const maxF = Math.max(...allKws.map(({k})=>countInCV(k,normCV)),1);

    allKws.slice(0,28).forEach(({k,hit}) => {
        const f = countInCV(k,normCV);
        const pct = Math.round((f/maxF)*100);
        const tr = document.createElement('tr');
        tr.innerHTML = `<td><span class="tag ${hit?'tag-hit':'tag-miss'}" style="font-size:0.7rem;">${k}</span></td>
            <td style="font-weight:700;color:${hit?'#065f46':'#ef4444'};">${f}</td>
            <td>${hit?'<i class="bi bi-check-lg" style="color:#065f46;"></i>':'<i class="bi bi-x-lg" style="color:#ef4444;"></i>'}</td>
            <td><div class="freq-bar-bg"><div class="freq-bar-fill" style="width:${pct}%;background:${hit?'#00B2A9':'#ef4444'};"></div></div></td>`;
        tbody.appendChild(tr);
    });

    renderChecks('r-format', res.formatChecks);
    renderChecks('r-searchability', res.searchChecks);

    document.getElementById('tailored-panel').style.display = 'block';
    document.getElementById('tailored-preview-wrap').style.display = 'none';
    lastTailoredHTML = '';
}

function renderChecks(id, checks) {
    const el = document.getElementById(id);
    el.innerHTML = '';
    checks.forEach(c => {
        const row = document.createElement('div');
        row.className = 'check-row';
        row.innerHTML = `<span class="${c.pass?'check-pass':'check-fail'}">${c.pass?'<i class="bi bi-check-circle-fill"></i>':'<i class="bi bi-x-circle-fill"></i>'}</span>
            <div><strong style="font-size:0.82rem;color:var(--color-deep-obsidian);">${c.label}</strong><div class="c-detail">${c.detail}</div></div>`;
        el.appendChild(row);
    });
}

async function runAI(cvText, jdText, title, apiKey, scoreData) {
    const model = document.getElementById('ai-model').value;
    const missingList = scoreData.misses.slice(0, 25).join(', ');

    const prompt = `You are a senior technical recruiter and expert CV coach.
Your main job is to carefully analyse the MISSING KEYWORDS and tell the candidate exactly how to fix them.

JOB TITLE: ${title}

JOB DESCRIPTION (excerpt):
${jdText.substring(0, 1800)}

CV (excerpt):
${cvText.substring(0, 2800)}

CURRENT SCORE: ${scoreData.overall}/100
Keyword Match: ${scoreData.kwScore}%
Soft Skills: ${scoreData.softScore}%
Hard Skills: ${scoreData.hardScore}%

THESE ARE THE MISSING KEYWORDS THAT NEED TO BE ADDRESSED:
${missingList}

Respond with ONLY valid JSON. No markdown.
{
  "one_line_verdict": "Honest overall verdict under 18 words",
  "ats_risk_level": "Low | Medium | High",
  "ats_risk_reason": "Short explanation focusing on missing keywords",
  "missing_keyword_analysis": [
    {
      "keyword": "one of the missing keywords",
      "importance": "High | Medium | Low",
      "why_missing": "Why this keyword is important for the role",
      "how_to_add": "Exact advice on where and how to naturally add this keyword into the CV"
    }
  ],
  "top_strengths": ["strength 1", "strength 2", "strength 3"],
  "critical_gaps": ["gap 1", "gap 2", "gap 3"],
  "suggested_bullets": [
    "Fully rewritten example bullet that incorporates several missing keywords",
    "Another strong example bullet"
  ],
  "keyword_insertion_plan": [
    "Specific place in the CV to insert the most important missing keywords",
    "Another concrete placement tip"
  ],
  "section_feedback": {
    "summary": "Feedback on professional summary",
    "experience": "Feedback on experience bullets",
    "skills": "Feedback on skills section"
  },
  "final_recommendation": "Would you shortlist this candidate after fixing the missing keywords? (2 sentences max)"
}

Important rules:
- In "missing_keyword_analysis" analyse the 6–8 most important missing keywords only.
- Be very specific in "how_to_add".
- Suggested bullets must naturally include some of the missing keywords.`;

    try {
        const res = await fetch('https://openrouter.ai/api/v1/chat/completions', {
            method: 'POST',
            headers: {
                'Authorization': 'Bearer ' + apiKey,
                'Content-Type': 'application/json',
                'HTTP-Referer': window.location.origin,
                'X-Title': 'ABS ATS Checker',
            },
            body: JSON.stringify({
                model,
                messages: [{ role: 'user', content: prompt }],
                max_tokens: 1800,
                temperature: 0.15
            })
        });

        if (!res.ok) {
            const err = await res.json().catch(() => ({}));
            throw new Error(err?.error?.message || `HTTP ${res.status}`);
        }

        const data = await res.json();
        const raw = data.choices?.[0]?.message?.content || '';
        const match = raw.match(/\{[\s\S]*\}/);
        if (!match) throw new Error('AI did not return valid JSON');
        const ai = JSON.parse(match[0]);
        renderAI(ai);
    } catch (e) {
        console.warn('AI error:', e);
        toast('AI step skipped: ' + e.message + ' (free models have rate limits)', false);
    }
}

function renderAI(ai) {
    const panel = document.getElementById('r-ai-panel');
    const cont = document.getElementById('r-ai-content');
    cont.innerHTML = '';

    if (ai.one_line_verdict) {
        const box = document.createElement('div');
        box.className = 'summary-box';
        box.style.marginBottom = '14px';
        box.innerHTML = `<strong>💡 Verdict:</strong> ${ai.one_line_verdict}`;
        cont.appendChild(box);
    }

    if (ai.ats_risk_level) {
        const cls = ai.ats_risk_level === 'Low' ? 'risk-low' : ai.ats_risk_level === 'Medium' ? 'risk-med' : 'risk-high';
        const riskBox = document.createElement('div');
        riskBox.style.cssText = 'margin-bottom:16px;';
        riskBox.innerHTML = `
            <span class="risk-badge ${cls}">ATS Risk: ${ai.ats_risk_level}</span>
            <div style="margin-top:8px;font-size:0.84rem;color:var(--color-muted);">${ai.ats_risk_reason || ''}</div>`;
        cont.appendChild(riskBox);
    }

    if (ai.missing_keyword_analysis && ai.missing_keyword_analysis.length) {
        const h = document.createElement('div');
        h.className = 'check-section-title';
        h.style.marginTop = '6px';
        h.textContent = '🔍 Detailed Missing Keyword Analysis';
        cont.appendChild(h);

        ai.missing_keyword_analysis.forEach(item => {
            const card = document.createElement('div');
            card.className = 'tip-card';
            const importanceColor = item.importance === 'High' ? '#ef4444' : item.importance === 'Medium' ? '#f59e0b' : '#065f46';
            card.innerHTML = `
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
                    <strong style="font-size:0.9rem;">${item.keyword}</strong>
                    <span style="font-size:0.7rem;font-weight:700;color:${importanceColor};">${item.importance} Priority</span>
                </div>
                <div style="font-size:0.82rem;color:var(--color-muted);margin-bottom:4px;"><strong>Why it matters:</strong> ${item.why_missing || ''}</div>
                <div style="font-size:0.82rem;color:var(--color-deep-obsidian);"><strong>How to add it:</strong> ${item.how_to_add || ''}</div>`;
            cont.appendChild(card);
        });
    }

    function addSection(title, items, icon = 'bi-arrow-right-short') {
        if (!items || !items.length) return;
        const h = document.createElement('div');
        h.className = 'check-section-title';
        h.style.marginTop = '16px';
        h.textContent = title;
        cont.appendChild(h);
        items.forEach(item => {
            const row = document.createElement('div');
            row.className = 'check-row';
            row.innerHTML = `<span class="check-pass"><i class="bi ${icon}"></i></span>
                <div style="font-size:0.84rem;color:var(--color-deep-obsidian);">${item}</div>`;
            cont.appendChild(row);
        });
    }

    addSection('✅ Top Strengths', ai.top_strengths, 'bi-check-circle');
    addSection('🚨 Critical Gaps', ai.critical_gaps, 'bi-exclamation-triangle');
    addSection('📍 Keyword Insertion Plan', ai.keyword_insertion_plan, 'bi-geo-alt');

    if (ai.suggested_bullets?.length) {
        const h = document.createElement('div');
        h.className = 'check-section-title';
        h.style.marginTop = '16px';
        h.textContent = '📝 Suggested Rewritten Bullets (with missing keywords)';
        cont.appendChild(h);
        ai.suggested_bullets.forEach(b => {
            const card = document.createElement('div');
            card.className = 'tip-card';
            card.innerHTML = `<strong>Example:</strong> ${b}`;
            cont.appendChild(card);
        });
    }

    if (ai.section_feedback) {
        const h = document.createElement('div');
        h.className = 'check-section-title';
        h.style.marginTop = '16px';
        h.textContent = '📋 Section Feedback';
        cont.appendChild(h);
        [
            ['Summary', ai.section_feedback.summary],
            ['Experience', ai.section_feedback.experience],
            ['Skills', ai.section_feedback.skills]
        ].forEach(([name, text]) => {
            if (!text) return;
            const row = document.createElement('div');
            row.className = 'check-row';
            row.innerHTML = `<span class="check-pass"><i class="bi bi-file-text"></i></span>
                <div><strong style="font-size:0.82rem;">${name}</strong><div class="c-detail">${text}</div></div>`;
            cont.appendChild(row);
        });
    }

    if (ai.final_recommendation) {
        const box = document.createElement('div');
        box.className = 'summary-box';
        box.style.marginTop = '18px';
        box.innerHTML = `<strong>🎯 Final Recommendation:</strong><br>${ai.final_recommendation}`;
        cont.appendChild(box);
    }

    panel.style.display = 'block';
}

/* ───────────── Tailor CV with AI ───────────── */
async function runTailorCV() {
    if (!lastResults) {
        toast('Run analysis first', false);
        return;
    }

    const aiKey = (typeof OPENROUTER_API_KEY === 'string') ? OPENROUTER_API_KEY.trim() : '';
    if (!aiKey) {
        toast('OPENROUTER_API_KEY not set in .env', false);
        return;
    }

    const btn = document.getElementById('tailor-btn');
    btn.disabled = true;
    btn.innerHTML = '<div class="spinner"></div> Tailoring CV…';

    const model = document.getElementById('ai-model').value;
    const cvText = lastResults.cvText;
    const jdText = lastResults.jdText || document.getElementById('jd-text').value;
    const title  = lastResults.title || document.getElementById('job-title').value || 'Role';
    const missing = lastResults.misses.slice(0, 20).join(', ');

    const prompt = `You are an expert CV writer and ATS specialist.
Rewrite the candidate's CV so it is tailored to the target job.

RULES (very important):
- Do NOT invent experience, jobs, dates, or qualifications.
- Only rephrase and reorganise what already exists.
- Naturally incorporate these missing keywords where they fit: ${missing}
- Keep a clean, modern, ATS-friendly single-column structure.
- Use strong action verbs and quantified achievements where they already exist.
- Output ONLY valid HTML (no markdown, no code fences).
- Use exactly this structure:

<div class="cv-header">
  <h1>FULL NAME</h1>
  <div class="contact">phone | email | location | LinkedIn | Portfolio</div>
  <div class="target-role">Target Role: ${title}</div>
</div>

<h2>Professional Summary</h2>
<p>...</p>

<h2>Key Skills</h2>
<p><strong>Technical:</strong> ...</p>
<p><strong>Soft Skills:</strong> ...</p>

<h2>Professional Experience</h2>
<div class="job">
  <div class="job-title">Job Title | Company</div>
  <div class="job-meta">Dates | Location</div>
  <ul>
    <li>achievement</li>
  </ul>
</div>

<h2>Projects</h2>
(if any)

<h2>Education & Certifications</h2>
...

ORIGINAL CV:
${cvText.substring(0, 3500)}

JOB DESCRIPTION:
${jdText.substring(0, 1800)}

Return only the HTML body content.`;

    try {
        const res = await fetch('https://openrouter.ai/api/v1/chat/completions', {
            method: 'POST',
            headers: {
                'Authorization': 'Bearer ' + aiKey,
                'Content-Type': 'application/json',
                'HTTP-Referer': window.location.origin,
                'X-Title': 'ABS ATS Checker',
            },
            body: JSON.stringify({
                model,
                messages: [{ role: 'user', content: prompt }],
                max_tokens: 2500,
                temperature: 0.25
            })
        });

        if (!res.ok) {
            const err = await res.json().catch(() => ({}));
            throw new Error(err?.error?.message || `HTTP ${res.status}`);
        }

        const data = await res.json();
        let html = data.choices?.[0]?.message?.content || '';
        html = html.replace(/^```html?\s*/i, '').replace(/```$/i, '').trim();

        lastTailoredHTML = html;
        document.getElementById('tailored-preview').innerHTML = html;
        document.getElementById('tailored-preview-wrap').style.display = 'block';
        document.getElementById('tailored-panel').style.display = 'block';
        toast('Tailored CV generated!');
    } catch (e) {
        console.warn(e);
        toast('Tailoring failed: ' + e.message, false);
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-stars"></i> Generate Tailored CV';
    }
}

function downloadTailoredPDF() {
    if (!lastTailoredHTML) {
        toast('Generate a tailored CV first', false);
        return;
    }

    const container = document.getElementById('tailored-pdf-template');
    container.innerHTML = `
        <div style="font-family:Inter,Arial,sans-serif;color:#222;line-height:1.5;font-size:11.5px;padding:8px;">
            ${lastTailoredHTML}
        </div>`;
    container.style.display = 'block';

    const title = (lastResults?.title || 'Role').replace(/[^a-z0-9]/gi, '_');
    const opt = {
        margin:       [15, 12, 15, 12],
        filename:     `Tailored_CV_${title}_${new Date().toISOString().slice(0,10)}.pdf`,
        image:        { type: 'jpeg', quality: 0.98 },
        html2canvas:  { scale: 2, useCORS: true, logging: false, scrollY: 0 },
        jsPDF:        { unit: 'mm', format: 'a4', orientation: 'portrait' },
        pagebreak:    { mode: ['css', 'legacy'] }
    };

    html2pdf().set(opt).from(container).save().then(() => {
        container.style.display = 'none';
        container.innerHTML = '';
        toast('PDF downloaded!');
    }).catch(err => {
        container.style.display = 'none';
        toast('PDF failed: ' + err.message, false);
    });
}

function downloadTailoredDOC() {
    if (!lastTailoredHTML) {
        toast('Generate a tailored CV first', false);
        return;
    }

    const fullHtml = `
<!DOCTYPE html>
<html xmlns:o="urn:schemas-microsoft-com:office:office"
      xmlns:w="urn:schemas-microsoft-com:office:word"
      xmlns="http://www.w3.org/TR/REC-html40">
<head>
<meta charset="utf-8">
<title>Tailored CV</title>
<style>
  body { font-family: Calibri, Arial, sans-serif; font-size: 11pt; color: #222; line-height: 1.45; }
  h1 { font-size: 18pt; margin: 0 0 4pt; color: #111; }
  .contact { font-size: 9.5pt; color: #555; margin-bottom: 8pt; }
  .target-role { font-size: 10pt; font-weight: bold; color: #00b2a9; margin-bottom: 14pt; }
  h2 { font-size: 11pt; color: #00b2a9; border-bottom: 1.5pt solid #00b2a9;
       padding-bottom: 3pt; margin: 14pt 0 8pt; text-transform: uppercase; letter-spacing: 0.5pt; }
  .job-title { font-weight: bold; font-size: 10.5pt; }
  .job-meta { font-size: 9pt; color: #666; margin-bottom: 4pt; }
  ul { margin: 4pt 0 10pt 16pt; padding: 0; }
  li { margin-bottom: 3pt; }
  p { margin: 0 0 8pt; }
</style>
</head>
<body>
${lastTailoredHTML}

<script>
(function(){
  const toggle = document.getElementById('menuToggle');
  const sidebar = document.querySelector('.sidebar');
  if (!toggle || !sidebar) return;
  let overlay = document.getElementById('sidebarOverlay');
  if (!overlay) {
    overlay = document.createElement('div');
    overlay.id = 'sidebarOverlay';
    overlay.className = 'sidebar-overlay';
    document.body.appendChild(overlay);
  }
  function closeMenu() {
    sidebar.classList.remove('open');
    overlay.classList.remove('show');
    toggle.setAttribute('aria-expanded', 'false');
    document.body.classList.remove('menu-open');
  }
  function openMenu() {
    sidebar.classList.add('open');
    overlay.classList.add('show');
    toggle.setAttribute('aria-expanded', 'true');
    document.body.classList.add('menu-open');
  }
  toggle.addEventListener('click', function() {
    sidebar.classList.contains('open') ? closeMenu() : openMenu();
  });
  overlay.addEventListener('click', closeMenu);
  sidebar.querySelectorAll('a').forEach(function(a) {
    a.addEventListener('click', closeMenu);
  });
  window.addEventListener('resize', function() {
    if (window.innerWidth > 1200) closeMenu();
  });
})();

</script>
<script>
(function(){
  // Hide empty hint when report shows
  const obs = new MutationObserver(function(){
    const report = document.getElementById('report');
    const hint = document.getElementById('empty-hint');
    if(!report||!hint) return;
    const visible = report.style.display !== 'none' && report.offsetParent !== null;
    if(report.classList.contains('show') || (report.style.display && report.style.display !== 'none')) {
      // check computed
    }
  });
  const report = document.getElementById('report');
  if(report){
    const orig = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'style');
    // simpler: poll after analyse
    document.getElementById('analyse-btn')?.addEventListener('click', function(){
      setTimeout(function(){
        const r = document.getElementById('report');
        const h = document.getElementById('empty-hint');
        if(r && h && (r.style.display === 'block' || r.classList.contains('show') || window.getComputedStyle(r).display !== 'none')) {
          // if score filled
          const sc = document.getElementById('r-score');
          if(sc && sc.textContent && sc.textContent !== '—') h.style.display = 'none';
        }
      }, 800);
    });
  }

  const toggle=document.getElementById('menuToggle');
  const sidebar=document.querySelector('.sidebar');
  if(toggle&&sidebar){
    let overlay=document.getElementById('sidebarOverlay');
    if(!overlay){overlay=document.createElement('div');overlay.id='sidebarOverlay';overlay.className='sidebar-overlay';document.body.appendChild(overlay);}
    function closeMenu(){sidebar.classList.remove('open');overlay.classList.remove('show');toggle.setAttribute('aria-expanded','false');document.body.classList.remove('menu-open');}
    function openMenu(){sidebar.classList.add('open');overlay.classList.add('show');toggle.setAttribute('aria-expanded','true');document.body.classList.add('menu-open');}
    toggle.addEventListener('click',()=>sidebar.classList.contains('open')?closeMenu():openMenu());
    overlay.addEventListener('click',closeMenu);
    sidebar.querySelectorAll('a').forEach(a=>a.addEventListener('click',closeMenu));
  }
  window.toggleProfileMenu=function(){document.getElementById('profileDropdown')?.classList.toggle('show');};
  window.openProfilePopup=function(){};
  window.saveProfile=function(){};
})();
</script>
</body>
</html>
