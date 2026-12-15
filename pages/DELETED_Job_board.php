<?php
declare(strict_types=1);
session_start([
    'cookie_httponly' => true,
    'cookie_secure'   => isset($_SERVER['HTTPS']),
    'cookie_samesite' => 'Strict',
]);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store, no-cache, must-revalidate, private');

$timeout = 7200;
if (!isset($_SESSION['username'])) {
    header('Location: Login.php');
    exit;
}
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    session_unset();
    session_destroy();
    header('Location: Login.php');
    exit;
}
$_SESSION['LAST_ACTIVITY'] = time();
$username = $_SESSION['username'];

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';

if (!isset($conn) || !$conn) {
    die('Database connection unavailable.');
}

$lastPage = basename($_SERVER['PHP_SELF']);
$clientIP = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
$s = $conn->prepare('UPDATE users SET last_login_time=NOW(), last_ip_address=?, last_page_visited=? WHERE username=?');
if ($s) {
    $s->bind_param('sss', $clientIP, $lastPage, $username);
    $s->execute();
    $s->close();
}

$s = $conn->prepare('SELECT profile_pic, role FROM users WHERE username=?');
$profile_pic = '../assets/img/ProfileLogo.jpg';
if ($s) {
    $s->bind_param('s', $username);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    if (!empty($row['profile_pic'])) {
        $profile_pic = $row['profile_pic'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Job Boards &amp; Agencies | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?: time() ?>">
    <link rel="stylesheet" href="../assets/css/job_board.css?v=<?= @filemtime(__DIR__ . '/../assets/css/job_board.css') ?: time() ?>">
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
    </style>
</head>
<body>
<header class="top-nav">
    <div class="nav-content">
        <button type="button" class="menu-toggle" id="menuToggle" aria-label="Open menu" aria-expanded="false"><i class="bi bi-list"></i></button>
        <a href="Boss_dashboard.php" class="brand-logo"><img src="../assets/img/ITOL_logo.png" alt="ABS" onerror="this.style.display='none'"></a>
        <div class="user-actions">
            <span class="welcome-text">Welcome, <strong><?= htmlspecialchars($username) ?></strong></span>
            <img src="<?= htmlspecialchars($profile_pic) ?>" alt="" class="nav-profile-pic"
                 onerror="this.src='https://ui-avatars.com/api/?name=<?= urlencode($username) ?>&background=00B2A9&color=fff'">
        </div>
    </div>
</header>

<aside class="sidebar" aria-label="Main">
    <a href="Boss_dashboard.php" class="sidebar-item"><i class="bi bi-speedometer2"></i><span>Dashboard</span></a>
    <a href="Job_board.php" class="sidebar-item active" aria-current="page"><i class="bi bi-briefcase"></i><span>Job Board</span></a>
    <a href="ATS_dashboard.php" class="sidebar-item"><i class="bi bi-kanban"></i><span>ATS System</span></a>
    <a href="Interviews.php" class="sidebar-item"><i class="bi bi-chat-left-dots"></i><span>Interviews</span></a>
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

    <div class="jb-hero">
        <div>
            <h1><i class="bi bi-briefcase" style="color:var(--color-vibrant-teal)"></i> Job Boards &amp; Agencies</h1>
            <p>Curated UK job boards and recruitment agencies — search, filter, and open listings in one place.</p>
        </div>
        <div class="jb-stats">
            <div class="jb-stat"><div class="n" id="statTotal" style="color:#00B2A9">—</div><div class="l">Total</div></div>
            <div class="jb-stat"><div class="n" id="statBoards" style="color:#0d6efd">—</div><div class="l">Boards</div></div>
            <div class="jb-stat"><div class="n" id="statAgencies" style="color:#9B5DE5">—</div><div class="l">Agencies</div></div>
            <div class="jb-stat"><div class="n" id="statFeatured" style="color:#fd7e14">—</div><div class="l">Featured</div></div>
        </div>
    </div>

    <div class="filters-bar">
        <div class="search-wrap">
            <i class="bi bi-search" aria-hidden="true"></i>
            <input type="search" id="searchInput" placeholder="Search boards or agencies…" oninput="applyFilters()" aria-label="Search">
        </div>
        <select class="filter-select" id="typeFilter" aria-label="Type" onchange="applyFilters()">
            <option value="all">All types</option>
            <option value="job-board">Job Boards</option>
            <option value="agency">Agencies</option>
        </select>
        <select class="filter-select" id="focusFilter" aria-label="Focus" onchange="applyFilters()">
            <option value="all">All focus</option>
            <option value="general">General</option>
            <option value="tech">Tech / IT</option>
            <option value="finance">Finance</option>
            <option value="healthcare">Healthcare</option>
            <option value="remote">Remote</option>
        </select>
        <div class="chips-row" role="group" aria-label="Quick filter">
            <span class="chips-label">Quick:</span>
            <button type="button" class="filter-chip active" data-tag="all" onclick="setChip(this)">All</button>
            <button type="button" class="filter-chip" data-tag="job-board" onclick="setChip(this)">Job Boards</button>
            <button type="button" class="filter-chip" data-tag="agency" onclick="setChip(this)">Agencies</button>
            <button type="button" class="filter-chip" data-tag="featured" onclick="setChip(this)">Featured</button>
        </div>
    </div>

    <div class="section-header">
        <h2><i class="bi bi-globe2"></i> Major Job Boards</h2>
    </div>
    <div class="boards-grid" id="boardsGrid"></div>

    <div class="section-header">
        <h2><i class="bi bi-people"></i> Recruitment Agencies</h2>
    </div>
    <div class="agencies-app-grid" id="agenciesGrid"></div>

</div>
</main>

<script>
'use strict';
const LISTINGS = [
    // ── Job Boards ────────────────────────────────────────────────
    {
        id: 'adzuna',
        name: 'Adzuna',
        type: 'job-board',
        focus: ['general', 'tech'],
        description: 'Leading UK job aggregator that searches thousands of sites. Excellent salary data and company reviews.',
        url: 'https://www.adzuna.co.uk',
        color: '#0066CC',
        tags: ['Aggregator', 'Salary data'],
        featured: true
    },
    {
        id: 'indeed',
        name: 'Indeed',
        type: 'job-board',
        focus: ['general'],
        description: 'The world’s largest job site. Massive volume of UK roles across every industry and seniority level.',
        url: 'https://uk.indeed.com',
        color: '#003A9B',
        tags: ['High volume', 'All sectors'],
        featured: true
    },
    {
        id: 'linkedin',
        name: 'LinkedIn Jobs',
        type: 'job-board',
        focus: ['tech', 'general', 'finance'],
        description: 'Professional network with strong mid-senior and specialist roles. Great for networking + applying.',
        url: 'https://www.linkedin.com/jobs',
        color: '#0077B5',
        tags: ['Networking', 'Mid–Senior'],
        featured: true
    },
    {
        id: 'reed',
        name: 'Reed',
        type: 'job-board',
        focus: ['general', 'tech'],
        description: 'One of the UK’s best-known job boards with strong coverage across permanent and contract roles.',
        url: 'https://www.reed.co.uk',
        color: '#CF04A9',
        tags: ['UK focused', 'Contract'],
        featured: false
    },
    {
        id: 'totaljobs',
        name: 'Totaljobs',
        type: 'job-board',
        focus: ['general'],
        description: 'Major UK job board with broad sector coverage and good regional reach outside London.',
        url: 'https://www.totaljobs.com',
        color: '#162447',
        tags: ['Regional', 'All levels'],
        featured: false
    },
    {
        id: 'cv-library',
        name: 'CV-Library',
        type: 'job-board',
        focus: ['general'],
        description: 'Popular UK job board with a large CV database and strong presence in blue-collar and white-collar roles.',
        url: 'https://www.cv-library.co.uk',
        color: '#004FA3',
        tags: ['CV database', 'UK'],
        featured: false
    },
    {
        id: 'glassdoor',
        name: 'Glassdoor',
        type: 'job-board',
        focus: ['tech', 'general'],
        description: 'Jobs + company reviews, salaries and interview insights. Useful for researching employers.',
        url: 'https://www.glassdoor.co.uk',
        color: '#0CAA41',
        tags: ['Reviews', 'Salaries'],
        featured: false
    },
    {
        id: 'cwjobs',
        name: 'CWJobs',
        type: 'job-board',
        focus: ['tech'],
        description: 'Specialist technology job board (part of the Totaljobs Group) focused on IT and digital roles.',
        url: 'https://www.cwjobs.co.uk',
        color: '#00A9E0',
        tags: ['IT specialist', 'Tech'],
        featured: false
    },
    {
        id: 'jobsite',
        name: 'Jobsite',
        type: 'job-board',
        focus: ['general'],
        description: 'Long-established UK job board with a clean search experience and good mobile app.',
        url: 'https://www.jobsite.co.uk',
        color: '#E85D04',
        tags: ['Established', 'Mobile'],
        featured: false
    },
    {
        id: 'guardian',
        name: 'Guardian Jobs',
        type: 'job-board',
        focus: ['general'],
        description: 'Strong in public sector, media, education, charity and professional services roles.',
        url: 'https://jobs.theguardian.com',
        color: '#052962',
        tags: ['Public sector', 'Charity'],
        featured: false
    },
    // ── Recruitment Agencies ──────────────────────────────────────
    {
        id: 'hays',
        name: 'Hays',
        type: 'agency',
        focus: ['general', 'tech', 'finance'],
        description: 'Global recruitment giant with deep coverage across IT, finance, construction and public sector.',
        url: 'https://www.hays.co.uk',
        color: '#E60000',
        tags: ['Global', 'Multi-sector'],
        featured: true
    },
    {
        id: 'robert-walters',
        name: 'Robert Walters',
        type: 'agency',
        focus: ['finance', 'tech'],
        description: 'Specialist mid-to-senior professional recruitment, particularly strong in finance and technology.',
        url: 'https://www.robertwalters.co.uk',
        color: '#1A3A6E',
        tags: ['Mid–Senior', 'Finance'],
        featured: true
    },
    {
        id: 'michael-page',
        name: 'Michael Page',
        type: 'agency',
        focus: ['general', 'finance', 'tech'],
        description: 'International recruitment firm known for permanent and temporary roles across many industries.',
        url: 'https://www.michaelpage.co.uk',
        color: '#00A3E0',
        tags: ['International', 'Permanent'],
        featured: false
    },
    {
        id: 'reed-agency',
        name: 'Reed Specialist Recruitment',
        type: 'agency',
        focus: ['general', 'tech'],
        description: 'Specialist recruitment arm of Reed, covering IT, finance, education and healthcare.',
        url: 'https://www.reedglobal.com',
        color: '#CF04A9',
        tags: ['Specialist', 'UK wide'],
        featured: false
    },
    {
        id: 'a-dec',
        name: 'Adecco',
        type: 'agency',
        focus: ['general'],
        description: 'One of the world’s largest staffing companies with strong presence in industrial, office and professional roles.',
        url: 'https://www.adecco.co.uk',
        color: '#FF6600',
        tags: ['Staffing', 'Temporary'],
        featured: false
    },
    {
        id: 'manpower',
        name: 'Manpower',
        type: 'agency',
        focus: ['general'],
        description: 'Global workforce solutions company offering temporary, permanent and contract staffing.',
        url: 'https://www.manpower.co.uk',
        color: '#E30613',
        tags: ['Workforce', 'Contract'],
        featured: false
    },
    {
        id: 'computer-people',
        name: 'Computer People',
        type: 'agency',
        focus: ['tech'],
        description: 'Long-established specialist IT recruitment agency focused purely on technology roles.',
        url: 'https://www.computerpeople.co.uk',
        color: '#0057A8',
        tags: ['IT only', 'Specialist'],
        featured: true
    },
    {
        id: 'harvey-nash',
        name: 'Harvey Nash',
        type: 'agency',
        focus: ['tech'],
        description: 'Technology and digital recruitment specialists with strong presence in permanent and contract markets.',
        url: 'https://www.harveynash.co.uk',
        color: '#00A651',
        tags: ['Tech', 'Digital'],
        featured: false
    },
    {
        id: 'anderson-frank',
        name: 'Anderson Frank',
        type: 'agency',
        focus: ['tech'],
        description: 'Specialist Salesforce and CRM technology recruitment agency operating across the UK and Europe.',
        url: 'https://www.andersonfrank.com',
        color: '#00A1E0',
        tags: ['Salesforce', 'CRM'],
        featured: false
    },
    {
        id: 'frg',
        name: 'FRG Recruitment',
        type: 'agency',
        focus: ['tech', 'finance'],
        description: 'Boutique recruitment firm focused on technology and financial services professionals.',
        url: 'https://www.frg.co.uk',
        color: '#2C3E50',
        tags: ['Boutique', 'Tech & Finance'],
        featured: false
    }
];

let activeTag = 'all';

function esc(str) {
    const d = document.createElement('div');
    d.appendChild(document.createTextNode(String(str ?? '')));
    return d.innerHTML;
}

function renderCard(item) {
    const initials = item.name.substring(0, 2).toUpperCase();
    const tagsHtml = (item.tags || []).map(t => `<span class="tag">${esc(t)}</span>`).join('');
    const focusTags = (item.focus || []).map(f => {
        const map = { tech: 'teal', finance: 'blue', healthcare: 'green', remote: 'orange', general: 'navy' };
        return `<span class="tag ${map[f] || ''}">${esc(f)}</span>`;
    }).join('');

    return `
    <article class="board-card ${item.featured ? 'featured' : ''}"
             data-type="${esc(item.type)}"
             data-focus="${esc((item.focus || []).join(' '))}"
             data-featured="${item.featured ? '1' : '0'}"
             data-search="${esc((item.name + ' ' + item.description + ' ' + (item.tags||[]).join(' ')).toLowerCase())}">
        <div class="board-top">
            <div class="board-logo" style="background: linear-gradient(135deg, ${item.color}22, ${item.color}11); color:${item.color}">
                ${initials}
            </div>
            <div>
                <h3 class="board-name">${esc(item.name)}</h3>
                <div class="board-type">
                    <i class="bi bi-globe2"></i> Job Board
                </div>
            </div>
        </div>
        <p class="board-desc">${esc(item.description)}</p>
        <div class="board-tags">
            ${tagsHtml}
            ${focusTags}
            ${item.featured ? '<span class="board-badge">Featured</span>' : ''}
        </div>
        <div class="board-footer">
            <a href="${esc(item.url)}" target="_blank" rel="noopener noreferrer" class="visit-btn">
                Visit site <i class="bi bi-box-arrow-up-right"></i>
            </a>
        </div>
    </article>`;
}

function renderAgencyApp(item) {
    const initials = item.name.substring(0, 2).toUpperCase();
    const tagsHtml = (item.tags || []).slice(0, 2).map(t => 
        `<span class="tag">${esc(t)}</span>`
    ).join('');

    return `
    <a href="${esc(item.url)}" 
       target="_blank" 
       rel="noopener noreferrer" 
       class="agency-app ${item.featured ? 'featured' : ''}"
       data-type="${esc(item.type)}"
       data-focus="${esc((item.focus || []).join(' '))}"
       data-featured="${item.featured ? '1' : '0'}"
       data-search="${esc((item.name + ' ' + item.description + ' ' + (item.tags||[]).join(' ')).toLowerCase())}">
        
        <div class="agency-icon" style="background: linear-gradient(135deg, ${item.color}, ${item.color}cc);">
            ${initials}
        </div>
        
        <h3 class="agency-name">${esc(item.name)}</h3>
        <div class="agency-type">Recruitment Agency</div>
        
        <div class="agency-tags">
            ${tagsHtml}
        </div>
    </a>`;
}

function renderAll() {
    const boards = LISTINGS.filter(i => i.type === 'job-board');
    const agencies = LISTINGS.filter(i => i.type === 'agency');

    document.getElementById('boardsGrid').innerHTML = boards.map(renderCard).join('');
    document.getElementById('agenciesGrid').innerHTML = agencies.map(renderAgencyApp).join('');

    document.getElementById('statTotal').textContent = LISTINGS.length;
    document.getElementById('statBoards').textContent = boards.length;
    document.getElementById('statAgencies').textContent = agencies.length;
    document.getElementById('statFeatured').textContent = LISTINGS.filter(i => i.featured).length;
}

function applyFilters() {
    const q = (document.getElementById('searchInput').value || '').toLowerCase().trim();
    const type = document.getElementById('typeFilter').value;
    const focus = document.getElementById('focusFilter').value;

    // Filter both board cards and agency apps
    document.querySelectorAll('.board-card, .agency-app').forEach(card => {
        const matchSearch = !q || card.dataset.search.includes(q);
        const matchType   = !type || card.dataset.type === type;
        const matchFocus  = !focus || card.dataset.focus.includes(focus);
        const matchChip   = activeTag === 'all'
            || (activeTag === 'featured' && card.dataset.featured === '1')
            || card.dataset.type === activeTag;

        card.style.display = (matchSearch && matchType && matchFocus && matchChip) ? '' : 'none';
    });
}

function setChip(el) {
    document.querySelectorAll('.filter-chip[data-tag]').forEach(c => c.classList.remove('active'));
    el.classList.add('active');
    activeTag = el.dataset.tag || 'all';
    applyFilters();
}

// Init
renderAll();

</script>
<script>
(function(){
  const toggle=document.getElementById('menuToggle');
  const sidebar=document.querySelector('.sidebar');
  if(!toggle||!sidebar)return;
  let overlay=document.getElementById('sidebarOverlay');
  if(!overlay){overlay=document.createElement('div');overlay.id='sidebarOverlay';overlay.className='sidebar-overlay';document.body.appendChild(overlay);}
  function closeMenu(){sidebar.classList.remove('open');overlay.classList.remove('show');toggle.setAttribute('aria-expanded','false');document.body.classList.remove('menu-open');}
  function openMenu(){sidebar.classList.add('open');overlay.classList.add('show');toggle.setAttribute('aria-expanded','true');document.body.classList.add('menu-open');}
  toggle.addEventListener('click',()=>sidebar.classList.contains('open')?closeMenu():openMenu());
  overlay.addEventListener('click',closeMenu);
  sidebar.querySelectorAll('a').forEach(a=>a.addEventListener('click',closeMenu));
  window.addEventListener('resize',()=>{if(window.innerWidth>1200)closeMenu();});
})();
</script>
</body>
</html>
