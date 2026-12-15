<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Interviews | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        :root {
            --color-deep-obsidian: #1B1D21;
            --color-vibrant-teal: #00B2A9;
            --color-soft-teal: rgba(0, 178, 169, 0.18);
            --color-electric-purple: #9B5DE5;
            --color-muted: #5C616C;
            --color-border: rgba(27, 29, 33, 0.08);
            --top-nav-height: 72px;
            --sidebar-width: 260px;
            --radius-lg: 20px;
            --radius-md: 14px;
            --shadow-sm: 0 4px 16px rgba(27, 29, 33, 0.05);
            --shadow-md: 0 10px 30px rgba(27, 29, 33, 0.08);
            --transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
        }
        *, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            background:
                radial-gradient(ellipse at 15% 15%, rgba(155, 93, 229, 0.14) 0%, transparent 55%),
                radial-gradient(ellipse at 85% 85%, rgba(0, 178, 169, 0.12) 0%, transparent 55%),
                #f4f6f9;
            color: var(--color-deep-obsidian);
            display: grid;
            grid-template-columns: var(--sidebar-width) 1fr;
            min-height: 100vh;
            padding-top: var(--top-nav-height);
            -webkit-font-smoothing: antialiased;
            letter-spacing: -0.01em;
        }
        ::selection { background: rgba(0,178,169,0.2); color: var(--color-deep-obsidian); }

        /* ── Demo / Development banner ── */
        .demo-banner {
            position: fixed;
            top: 12px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 2000;
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 10px 20px 10px 16px;
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(16px);
            border: 1px solid rgba(155, 93, 229, 0.25);
            border-radius: 40px;
            box-shadow: 0 6px 24px rgba(155, 93, 229, 0.15), 0 2px 8px rgba(27, 29, 33, 0.06);
            font-size: 0.82rem;
            font-weight: 600;
            color: var(--color-deep-obsidian);
            white-space: nowrap;
            max-width: calc(100vw - 40px);
        }
        .demo-banner .demo-icon {
            width: 28px;
            height: 28px;
            border-radius: 50%;
            background: linear-gradient(135deg, #9B5DE5, #00B2A9);
            color: #fff;
            display: grid;
            place-items: center;
            font-size: 0.85rem;
            flex-shrink: 0;
        }
        .demo-banner .demo-text {
            display: flex;
            flex-direction: column;
            gap: 1px;
            line-height: 1.25;
        }
        .demo-banner .demo-label {
            font-size: 0.68rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: var(--color-electric-purple);
        }
        .demo-banner .demo-msg {
            font-size: 0.82rem;
            font-weight: 600;
            color: var(--color-deep-obsidian);
        }
        .demo-banner .demo-close {
            margin-left: 6px;
            width: 24px;
            height: 24px;
            border: none;
            background: rgba(0,0,0,0.05);
            border-radius: 50%;
            cursor: pointer;
            display: grid;
            place-items: center;
            color: var(--color-muted);
            font-size: 0.75rem;
            transition: var(--transition);
            flex-shrink: 0;
        }
        .demo-banner .demo-close:hover {
            background: rgba(239, 68, 68, 0.12);
            color: #991b1b;
        }
        @media (max-width: 600px) {
            .demo-banner {
                padding: 8px 14px 8px 12px;
                gap: 8px;
            }
            .demo-banner .demo-msg { font-size: 0.75rem; }
            .demo-banner .demo-label { font-size: 0.62rem; }
        }

        .top-nav {
            position: fixed; top: 0; left: 0; width: 100%; height: var(--top-nav-height);
            padding: 0 32px; background: rgba(255,255,255,0.78); backdrop-filter: blur(20px);
            border-bottom: 1px solid rgba(27,29,33,0.07); z-index: 1000;
            display: flex; align-items: center; box-shadow: 0 1px 12px rgba(27,29,33,0.04);
        }
        .nav-content {
            width: 100%; max-width: 1920px; margin: 0 auto;
            display: flex; align-items: center; justify-content: space-between;
        }
        .brand-logo img { height: 34px; width: auto; }
        .user-actions { display: flex; align-items: center; gap: 16px; }
        .welcome-text { font-size: 0.9rem; color: var(--color-muted); }
        .nav-profile-pic {
            width: 40px; height: 40px; border-radius: 50%; object-fit: cover;
            border: 2px solid #fff; box-shadow: 0 4px 12px rgba(0,0,0,0.1);
        }
        .sidebar {
            position: fixed; top: var(--top-nav-height); left: 0; width: var(--sidebar-width);
            height: calc(100vh - var(--top-nav-height)); padding: 24px 16px;
            display: flex; flex-direction: column; gap: 8px;
            background: rgba(255,255,255,0.72); backdrop-filter: blur(20px);
            border-right: 1px solid rgba(27,29,33,0.07); overflow-y: auto; z-index: 900;
        }
        .sidebar-item {
            padding: 13px 16px; border-radius: var(--radius-md); text-decoration: none;
            color: var(--color-deep-obsidian); font-weight: 600; font-size: 0.92rem;
            display: flex; align-items: center; gap: 12px; transition: var(--transition);
            border: 1px solid transparent;
        }
        .sidebar-item:hover {
            background: rgba(0,178,169,0.08); border-color: rgba(0,178,169,0.12); color: #007a73;
        }
        .sidebar-item.active {
            background: rgba(0,178,169,0.12); border-color: rgba(0,178,169,0.2); color: #007a73;
        }
        .sidebar-support {
            margin-top: auto; margin-bottom: 8px; padding: 18px 16px;
            background: linear-gradient(145deg, #f3e8ff, #ede4ff);
            border-radius: var(--radius-md); text-align: center;
            border: 1px solid rgba(155,93,229,0.15);
        }
        .sidebar-support h6 { margin: 0; font-size: 0.9rem; font-weight: 700; }
        .sidebar-support p { margin: 6px 0 14px; font-size: 0.78rem; color: #5c5668; }
        .support-btn {
            display: block; padding: 9px 14px; border: 1.5px solid #6cc4e8; border-radius: 10px;
            color: #1a7a9c; background: rgba(255,255,255,0.7); font-size: 0.82rem;
            font-weight: 600; text-decoration: none;
        }
        .support-btn:hover { background: #6cc4e8; color: white; }
        .dashboard-container {
            grid-column: 2; width: 100%; max-width: 1920px;
            padding: 28px 32px; min-height: calc(100vh - var(--top-nav-height));
        }
        .page-header {
            display: flex; justify-content: space-between; align-items: flex-start;
            margin-bottom: 24px; flex-wrap: wrap; gap: 16px;
        }
        .page-header h1 {
            font-size: 1.5rem; font-weight: 800; margin: 0 0 4px;
            display: flex; align-items: center; gap: 10px;
        }
        .page-header h1 i { color: var(--color-vibrant-teal); }
        .page-header p { color: var(--color-muted); font-size: 0.9rem; margin: 0; }
        .cta-btn {
            display: inline-flex; align-items: center; gap: 8px;
            padding: 12px 20px; border-radius: 12px; border: none;
            background: linear-gradient(135deg, var(--color-vibrant-teal), #009a92);
            color: #fff; font-weight: 700; font-size: 0.9rem; cursor: pointer;
            box-shadow: 0 4px 14px rgba(0,178,169,0.28); transition: var(--transition);
        }
        .cta-btn:hover { transform: translateY(-2px); box-shadow: 0 8px 22px rgba(0,178,169,0.38); }
        .stats-strip {
            display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; margin-bottom: 24px;
        }
        .stat-pill {
            background: #fff; border: 1px solid var(--color-border); border-radius: var(--radius-md);
            padding: 18px 16px; text-align: center; box-shadow: var(--shadow-sm); transition: var(--transition);
        }
        .stat-pill:hover { transform: translateY(-3px); box-shadow: var(--shadow-md); }
        .stat-pill .num { font-size: 1.6rem; font-weight: 800; line-height: 1; margin-bottom: 4px; }
        .stat-pill .lbl {
            font-size: 0.72rem; font-weight: 600; color: var(--color-muted);
            text-transform: uppercase; letter-spacing: 0.04em;
        }
        .filters-bar {
            background: #fff; border-radius: var(--radius-lg); border: 1px solid var(--color-border);
            box-shadow: var(--shadow-sm); padding: 18px 20px; margin-bottom: 24px;
            display: flex; flex-wrap: wrap; gap: 12px; align-items: center;
        }
        .search-wrap { flex: 1; min-width: 200px; position: relative; }
        .search-wrap i {
            position: absolute; left: 14px; top: 50%; transform: translateY(-50%);
            color: var(--color-muted);
        }
        .search-wrap input {
            width: 100%; padding: 12px 14px 12px 42px; border: 1.5px solid var(--color-border);
            border-radius: 12px; font-family: inherit; font-size: 0.9rem; background: #f9fafb; outline: none;
        }
        .search-wrap input:focus {
            border-color: var(--color-vibrant-teal); background: #fff;
            box-shadow: 0 0 0 3px var(--color-soft-teal);
        }
        .filter-select {
            padding: 12px 14px; border: 1.5px solid var(--color-border); border-radius: 12px;
            font-family: inherit; font-size: 0.88rem; background: #f9fafb; min-width: 150px; cursor: pointer;
        }
        .filter-select:focus {
            border-color: var(--color-vibrant-teal); box-shadow: 0 0 0 3px var(--color-soft-teal); outline: none;
        }
        .filter-chip {
            padding: 8px 14px; border-radius: 20px; font-size: 0.8rem; font-weight: 600;
            border: 1.5px solid var(--color-border); background: #fff; cursor: pointer;
            color: var(--color-deep-obsidian); transition: var(--transition);
        }
        .filter-chip:hover, .filter-chip.active {
            background: rgba(0,178,169,0.1); border-color: rgba(0,178,169,0.35); color: #007a73;
        }
        .board-layout {
            display: grid; grid-template-columns: 1fr 340px; gap: 24px; align-items: start;
        }
        .interview-list { display: flex; flex-direction: column; gap: 14px; }
        .interview-card {
            background: #fff; border: 1px solid var(--color-border); border-radius: var(--radius-lg);
            padding: 20px 22px; box-shadow: var(--shadow-sm); transition: var(--transition);
        }
        .interview-card:hover {
            transform: translateY(-2px); box-shadow: var(--shadow-md);
            border-color: rgba(0,178,169,0.25);
        }
        .iv-top {
            display: flex; justify-content: space-between; align-items: flex-start;
            gap: 12px; margin-bottom: 14px; flex-wrap: wrap;
        }
        .iv-student {
            display: flex; align-items: center; gap: 12px;
        }
        .avatar {
            width: 44px; height: 44px; border-radius: 50%;
            background: linear-gradient(135deg, #00B2A9, #6f42c1);
            color: #fff; font-weight: 700; font-size: 0.85rem;
            display: grid; place-items: center; flex-shrink: 0;
        }
        .iv-name { font-size: 1.02rem; font-weight: 700; margin: 0 0 2px; }
        .iv-course { font-size: 0.8rem; color: var(--color-muted); }
        .status-badge {
            padding: 5px 12px; border-radius: 20px; font-size: 0.72rem; font-weight: 700;
            text-transform: uppercase; letter-spacing: 0.03em;
        }
        .status-scheduled { background: rgba(13,110,253,0.12); color: #0d6efd; }
        .status-completed { background: rgba(16,185,129,0.15); color: #065f46; }
        .status-cancelled { background: rgba(239,68,68,0.12); color: #991b1b; }
        .status-pending { background: rgba(253,126,20,0.15); color: #9a3412; }
        .iv-grid {
            display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px;
            margin-bottom: 12px;
        }
        .iv-field {
            background: #f8fafc; border-radius: 12px; padding: 12px 14px;
            border: 1px solid rgba(0,0,0,0.04);
        }
        .iv-field .label {
            font-size: 0.68rem; font-weight: 700; color: var(--color-muted);
            text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 4px;
        }
        .iv-field .value {
            font-size: 0.88rem; font-weight: 600; color: var(--color-deep-obsidian);
            display: flex; align-items: center; gap: 6px;
        }
        .iv-field .value i { color: var(--color-vibrant-teal); font-size: 0.9rem; }
        .iv-footer {
            display: flex; justify-content: space-between; align-items: center;
            flex-wrap: wrap; gap: 10px; padding-top: 10px;
            border-top: 1px solid rgba(0,0,0,0.05);
        }
        .iv-date {
            font-size: 0.82rem; color: var(--color-muted);
            display: flex; align-items: center; gap: 6px;
        }
        .iv-actions { display: flex; gap: 8px; }
        .btn-sm {
            padding: 8px 14px; border-radius: 10px; font-size: 0.8rem; font-weight: 600;
            cursor: pointer; border: 1.5px solid var(--color-border); background: #fff;
            transition: var(--transition); color: var(--color-deep-obsidian);
        }
        .btn-sm:hover { border-color: rgba(0,178,169,0.35); color: #007a73; }
        .btn-sm.primary {
            background: linear-gradient(135deg, var(--color-vibrant-teal), #009a92);
            color: #fff; border: none; box-shadow: 0 3px 10px rgba(0,178,169,0.25);
        }
        /* Right panels */
        .side-panel {
            background: #fff; border-radius: var(--radius-lg); border: 1px solid var(--color-border);
            box-shadow: var(--shadow-sm); padding: 20px; margin-bottom: 16px;
        }
        .side-panel h3 {
            font-size: 0.9rem; font-weight: 700; margin: 0 0 14px;
            display: flex; align-items: center; gap: 8px;
        }
        .side-panel h3 i { color: var(--color-vibrant-teal); }
        .company-row {
            display: flex; align-items: center; gap: 12px;
            padding: 10px 0; border-bottom: 1px solid rgba(0,0,0,0.05);
        }
        .company-row:last-child { border-bottom: none; }
        .company-logo {
            width: 36px; height: 36px; border-radius: 10px;
            background: linear-gradient(135deg, #e0f7f5, #f3e8ff);
            display: grid; place-items: center; font-weight: 800; font-size: 0.75rem;
            color: #007a73; flex-shrink: 0;
        }
        .company-info { flex: 1; min-width: 0; }
        .company-name {
            font-size: 0.88rem; font-weight: 700; white-space: nowrap;
            overflow: hidden; text-overflow: ellipsis;
        }
        .company-sub { font-size: 0.72rem; color: var(--color-muted); }
        .company-count {
            font-size: 0.85rem; font-weight: 800; color: var(--color-vibrant-teal);
            background: rgba(0,178,169,0.12); padding: 4px 10px; border-radius: 20px;
            min-width: 36px; text-align: center;
        }
        .bar-bg {
            height: 6px; background: rgba(0,0,0,0.06); border-radius: 10px;
            margin-top: 6px; overflow: hidden;
        }
        .bar-fill {
            height: 100%; border-radius: 10px;
            background: linear-gradient(90deg, #00B2A9, #6f42c1);
        }
        .advisor-row {
            display: flex; align-items: center; gap: 10px;
            padding: 8px 0; border-bottom: 1px solid rgba(0,0,0,0.05);
            font-size: 0.85rem;
        }
        .advisor-row:last-child { border-bottom: none; }
        .advisor-avatar {
            width: 32px; height: 32px; border-radius: 50%;
            background: linear-gradient(135deg, #0d6efd, #6f42c1);
            color: #fff; font-weight: 700; font-size: 0.7rem;
            display: grid; place-items: center;
        }
        .empty-state {
            text-align: center; padding: 48px 24px; color: var(--color-muted);
        }
        .empty-state i { font-size: 2.5rem; color: #d1d5db; display: block; margin-bottom: 12px; }
        @media (max-width: 1100px) {
            .board-layout { grid-template-columns: 1fr; }
            .stats-strip { grid-template-columns: repeat(2, 1fr); }
            .iv-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 900px) {
            body { grid-template-columns: 1fr; }
            .sidebar { display: none; }
            .dashboard-container { grid-column: 1; padding: 20px 16px; }
        }
    
        /* Mobile menu */
        .menu-toggle {
            display: none; align-items: center; justify-content: center;
            width: 42px; height: 42px; border: none; border-radius: 12px;
            background: rgba(0,178,169,0.1); color: #00B2A9; font-size: 1.4rem;
            cursor: pointer; flex-shrink: 0;
        }
        .sidebar-overlay {
            display: none; position: fixed; inset: 0; background: rgba(27,29,33,0.45);
            z-index: 1090; opacity: 0; transition: opacity 0.25s ease;
        }
        .sidebar-overlay.show { display: block; opacity: 1; }
        body.menu-open { overflow: hidden; }
        @media (max-width: 1200px) {
            .menu-toggle { display: inline-flex; }
            .sidebar {
                display: flex !important; flex-direction: column;
                position: fixed; top: var(--top-nav-height, 72px); left: 0;
                width: min(280px, 85vw); height: calc(100vh - var(--top-nav-height, 72px));
                z-index: 1100; transform: translateX(-105%);
                transition: transform 0.28s cubic-bezier(0.4,0,0.2,1);
                box-shadow: 0 20px 50px rgba(27,29,33,0.12);
                background: rgba(255,255,255,0.97); overflow-y: auto;
            }
            .sidebar.open { transform: translateX(0); }
            .welcome-text { display: none; }
        }
        @media (max-width: 600px) {
            .stat-grid, .dashboard-row, .dash-grid { grid-template-columns: 1fr !important; }
        }

</style>
</head>
<body>

<!-- Demo / In Development banner (top center) -->
<div class="demo-banner" id="demoBanner" role="status" aria-live="polite">
    <div class="demo-icon"><i class="bi bi-tools"></i></div>
    <div class="demo-text">
        <span class="demo-label">Demo</span>
        <span class="demo-msg">This product is currently in development</span>
    </div>
    <button type="button" class="demo-close" onclick="document.getElementById('demoBanner').style.display='none'" aria-label="Dismiss">
        <i class="bi bi-x-lg"></i>
    </button>
</div>

<header class="top-nav">
    <div class="nav-content">
                <button type="button" class="menu-toggle" id="menuToggle" aria-label="Open navigation menu" aria-expanded="false">
            <i class="bi bi-list"></i>
        </button>
<a href="Boss_dashboard.php" class="brand-logo">
            <img src="../assets/img/ITOL_logo.png" alt="ABS Logo" onerror="this.style.display='none'">
        </a>
        <div class="user-actions">
            <span class="welcome-text">Welcome back, <strong>Admin</strong></span>
            <img src="../assets/img/ProfileLogo.jpg" alt="Profile" class="nav-profile-pic"
                 onerror="this.src='https://ui-avatars.com/api/?name=Admin&background=00B2A9&color=fff'">
        </div>
    </div>
</header>
<aside class="sidebar">
    <a href="Boss_dashboard.php" class="sidebar-item"><i class="bi bi-speedometer2"></i><span>Dashboard</span></a>
    <a href="Job_board.php" class="sidebar-item"><i class="bi bi-briefcase"></i><span>Job Board</span></a>
    <a href="ATS_dashboard.php" class="sidebar-item"><i class="bi bi-kanban"></i><span>ATS System</span></a>
    <a href="Interviews.php" class="sidebar-item active"><i class="bi bi-chat-left-dots"></i><span>Interviews</span></a>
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
        <div class="page-header">
            <div>
                <h1><i class="bi bi-chat-left-dots"></i> Interviews</h1>
                <p>Track student interviews, advisors, and company activity</p>
            </div>
            <button class="cta-btn" type="button" onclick="alert('Frontend only — connect backend later')">
                <i class="bi bi-plus-lg"></i> Log Interview
            </button>
        </div>
        <div class="stats-strip">
            <div class="stat-pill">
                <div class="num" style="color:#00B2A9" id="statTotal">8</div>
                <div class="lbl">Total Interviews</div>
            </div>
            <div class="stat-pill">
                <div class="num" style="color:#0d6efd" id="statScheduled">4</div>
                <div class="lbl">Scheduled</div>
            </div>
            <div class="stat-pill">
                <div class="num" style="color:#065f46" id="statCompleted">3</div>
                <div class="lbl">Completed</div>
            </div>
            <div class="stat-pill">
                <div class="num" style="color:#6f42c1" id="statCompanies">5</div>
                <div class="lbl">Companies</div>
            </div>
        </div>
        <div class="filters-bar">
            <div class="search-wrap">
                <i class="bi bi-search"></i>
                <input type="text" id="ivSearch" placeholder="Search student, company, advisor..." oninput="filterInterviews()">
            </div>
            <select class="filter-select" id="statusFilter" onchange="filterInterviews()">
                <option value="">All statuses</option>
                <option value="scheduled">Scheduled</option>
                <option value="completed">Completed</option>
                <option value="pending">Pending</option>
                <option value="cancelled">Cancelled</option>
            </select>
            <select class="filter-select" id="advisorFilter" onchange="filterInterviews()">
                <option value="">All advisors</option>
                <option value="sarah mitchell">Sarah Mitchell</option>
                <option value="james o'connor">James O'Connor</option>
                <option value="priya shah">Priya Shah</option>
            </select>
            <button type="button" class="filter-chip active" data-status="all" onclick="setChip(this)">All</button>
            <button type="button" class="filter-chip" data-status="scheduled" onclick="setChip(this)">Upcoming</button>
            <button type="button" class="filter-chip" data-status="completed" onclick="setChip(this)">Done</button>
        </div>
        <div class="board-layout">
            <!-- Interview cards -->
            <div class="interview-list" id="interviewList">
                <article class="interview-card"
                    data-status="scheduled"
                    data-advisor="sarah mitchell"
                    data-company="northwind finance"
                    data-search="emma thompson digital marketing sarah mitchell northwind finance">
                    <div class="iv-top">
                        <div class="iv-student">
                            <div class="avatar">ET</div>
                            <div>
                                <h2 class="iv-name">Emma Thompson</h2>
                                <div class="iv-course">Digital Marketing · Cohort 24</div>
                            </div>
                        </div>
                        <span class="status-badge status-scheduled">Scheduled</span>
                    </div>
                    <div class="iv-grid">
                        <div class="iv-field">
                            <div class="label">Company</div>
                            <div class="value"><i class="bi bi-building"></i> Northwind Finance</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Recruitment Advisor</div>
                            <div class="value"><i class="bi bi-person-badge"></i> Sarah Mitchell</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Role</div>
                            <div class="value"><i class="bi bi-briefcase"></i> Marketing Assistant</div>
                        </div>
                    </div>
                    <div class="iv-footer">
                        <div class="iv-date"><i class="bi bi-calendar3"></i> Thu 7 Aug 2026 · 10:30 · Video call</div>
                        <div class="iv-actions">
                            <button class="btn-sm" type="button">Notes</button>
                            <button class="btn-sm primary" type="button">View</button>
                        </div>
                    </div>
                </article>
                <article class="interview-card"
                    data-status="scheduled"
                    data-advisor="james o'connor"
                    data-company="cloudlayer"
                    data-search="liam chen software engineering james o'connor cloudlayer">
                    <div class="iv-top">
                        <div class="iv-student">
                            <div class="avatar" style="background:linear-gradient(135deg,#0d6efd,#6f42c1)">LC</div>
                            <div>
                                <h2 class="iv-name">Liam Chen</h2>
                                <div class="iv-course">Software Engineering · Cohort 23</div>
                            </div>
                        </div>
                        <span class="status-badge status-scheduled">Scheduled</span>
                    </div>
                    <div class="iv-grid">
                        <div class="iv-field">
                            <div class="label">Company</div>
                            <div class="value"><i class="bi bi-building"></i> CloudLayer</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Recruitment Advisor</div>
                            <div class="value"><i class="bi bi-person-badge"></i> James O'Connor</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Role</div>
                            <div class="value"><i class="bi bi-briefcase"></i> Junior Developer</div>
                        </div>
                    </div>
                    <div class="iv-footer">
                        <div class="iv-date"><i class="bi bi-calendar3"></i> Fri 8 Aug 2026 · 14:00 · On-site (Manchester)</div>
                        <div class="iv-actions">
                            <button class="btn-sm" type="button">Notes</button>
                            <button class="btn-sm primary" type="button">View</button>
                        </div>
                    </div>
                </article>
                <article class="interview-card"
                    data-status="completed"
                    data-advisor="priya shah"
                    data-company="capital bridge"
                    data-search="sofia garcia business admin priya shah capital bridge">
                    <div class="iv-top">
                        <div class="iv-student">
                            <div class="avatar" style="background:linear-gradient(135deg,#e65100,#fd7e14)">SG</div>
                            <div>
                                <h2 class="iv-name">Sofia Garcia</h2>
                                <div class="iv-course">Business Admin · Cohort 22</div>
                            </div>
                        </div>
                        <span class="status-badge status-completed">Completed</span>
                    </div>
                    <div class="iv-grid">
                        <div class="iv-field">
                            <div class="label">Company</div>
                            <div class="value"><i class="bi bi-building"></i> Capital Bridge</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Recruitment Advisor</div>
                            <div class="value"><i class="bi bi-person-badge"></i> Priya Shah</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Role</div>
                            <div class="value"><i class="bi bi-briefcase"></i> Operations Coordinator</div>
                        </div>
                    </div>
                    <div class="iv-footer">
                        <div class="iv-date"><i class="bi bi-calendar3"></i> Mon 4 Aug 2026 · 11:00 · Outcome: Offer pending</div>
                        <div class="iv-actions">
                            <button class="btn-sm" type="button">Notes</button>
                            <button class="btn-sm primary" type="button">View</button>
                        </div>
                    </div>
                </article>
                <article class="interview-card"
                    data-status="scheduled"
                    data-advisor="sarah mitchell"
                    data-company="northwind finance"
                    data-search="noah williams accounting sarah mitchell northwind finance">
                    <div class="iv-top">
                        <div class="iv-student">
                            <div class="avatar">NW</div>
                            <div>
                                <h2 class="iv-name">Noah Williams</h2>
                                <div class="iv-course">Accounting · Cohort 24</div>
                            </div>
                        </div>
                        <span class="status-badge status-scheduled">Scheduled</span>
                    </div>
                    <div class="iv-grid">
                        <div class="iv-field">
                            <div class="label">Company</div>
                            <div class="value"><i class="bi bi-building"></i> Northwind Finance</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Recruitment Advisor</div>
                            <div class="value"><i class="bi bi-person-badge"></i> Sarah Mitchell</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Role</div>
                            <div class="value"><i class="bi bi-briefcase"></i> Finance Graduate</div>
                        </div>
                    </div>
                    <div class="iv-footer">
                        <div class="iv-date"><i class="bi bi-calendar3"></i> Mon 11 Aug 2026 · 09:30 · Video call</div>
                        <div class="iv-actions">
                            <button class="btn-sm" type="button">Notes</button>
                            <button class="btn-sm primary" type="button">View</button>
                        </div>
                    </div>
                </article>
                <article class="interview-card"
                    data-status="pending"
                    data-advisor="james o'connor"
                    data-company="designstudio"
                    data-search="ava brown graphic design james o'connor designstudio">
                    <div class="iv-top">
                        <div class="iv-student">
                            <div class="avatar" style="background:linear-gradient(135deg,#6f42c1,#9B5DE5)">AB</div>
                            <div>
                                <h2 class="iv-name">Ava Brown</h2>
                                <div class="iv-course">Graphic Design · Cohort 23</div>
                            </div>
                        </div>
                        <span class="status-badge status-pending">Pending</span>
                    </div>
                    <div class="iv-grid">
                        <div class="iv-field">
                            <div class="label">Company</div>
                            <div class="value"><i class="bi bi-building"></i> DesignStudio</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Recruitment Advisor</div>
                            <div class="value"><i class="bi bi-person-badge"></i> James O'Connor</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Role</div>
                            <div class="value"><i class="bi bi-briefcase"></i> Junior Designer</div>
                        </div>
                    </div>
                    <div class="iv-footer">
                        <div class="iv-date"><i class="bi bi-calendar3"></i> Awaiting company confirmation</div>
                        <div class="iv-actions">
                            <button class="btn-sm" type="button">Notes</button>
                            <button class="btn-sm primary" type="button">View</button>
                        </div>
                    </div>
                </article>
                <article class="interview-card"
                    data-status="completed"
                    data-advisor="priya shah"
                    data-company="cloudlayer"
                    data-search="oliver jones cyber security priya shah cloudlayer">
                    <div class="iv-top">
                        <div class="iv-student">
                            <div class="avatar" style="background:linear-gradient(135deg,#065f46,#00B2A9)">OJ</div>
                            <div>
                                <h2 class="iv-name">Oliver Jones</h2>
                                <div class="iv-course">Cyber Security · Cohort 22</div>
                            </div>
                        </div>
                        <span class="status-badge status-completed">Completed</span>
                    </div>
                    <div class="iv-grid">
                        <div class="iv-field">
                            <div class="label">Company</div>
                            <div class="value"><i class="bi bi-building"></i> CloudLayer</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Recruitment Advisor</div>
                            <div class="value"><i class="bi bi-person-badge"></i> Priya Shah</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Role</div>
                            <div class="value"><i class="bi bi-briefcase"></i> SOC Analyst (Junior)</div>
                        </div>
                    </div>
                    <div class="iv-footer">
                        <div class="iv-date"><i class="bi bi-calendar3"></i> Wed 30 Jul 2026 · Outcome: 2nd stage</div>
                        <div class="iv-actions">
                            <button class="btn-sm" type="button">Notes</button>
                            <button class="btn-sm primary" type="button">View</button>
                        </div>
                    </div>
                </article>
                <article class="interview-card"
                    data-status="completed"
                    data-advisor="sarah mitchell"
                    data-company="salespro uk"
                    data-search="mia patel business sales sarah mitchell salespro">
                    <div class="iv-top">
                        <div class="iv-student">
                            <div class="avatar" style="background:linear-gradient(135deg,#9a3412,#fd7e14)">MP</div>
                            <div>
                                <h2 class="iv-name">Mia Patel</h2>
                                <div class="iv-course">Business · Cohort 24</div>
                            </div>
                        </div>
                        <span class="status-badge status-completed">Completed</span>
                    </div>
                    <div class="iv-grid">
                        <div class="iv-field">
                            <div class="label">Company</div>
                            <div class="value"><i class="bi bi-building"></i> SalesPro UK</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Recruitment Advisor</div>
                            <div class="value"><i class="bi bi-person-badge"></i> Sarah Mitchell</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Role</div>
                            <div class="value"><i class="bi bi-briefcase"></i> Sales Support</div>
                        </div>
                    </div>
                    <div class="iv-footer">
                        <div class="iv-date"><i class="bi bi-calendar3"></i> Tue 29 Jul 2026 · Outcome: Placed</div>
                        <div class="iv-actions">
                            <button class="btn-sm" type="button">Notes</button>
                            <button class="btn-sm primary" type="button">View</button>
                        </div>
                    </div>
                </article>
                <article class="interview-card"
                    data-status="scheduled"
                    data-advisor="james o'connor"
                    data-company="capital bridge"
                    data-search="ethan wright data analytics james o'connor capital bridge">
                    <div class="iv-top">
                        <div class="iv-student">
                            <div class="avatar">EW</div>
                            <div>
                                <h2 class="iv-name">Ethan Wright</h2>
                                <div class="iv-course">Data Analytics · Cohort 23</div>
                            </div>
                        </div>
                        <span class="status-badge status-scheduled">Scheduled</span>
                    </div>
                    <div class="iv-grid">
                        <div class="iv-field">
                            <div class="label">Company</div>
                            <div class="value"><i class="bi bi-building"></i> Capital Bridge</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Recruitment Advisor</div>
                            <div class="value"><i class="bi bi-person-badge"></i> James O'Connor</div>
                        </div>
                        <div class="iv-field">
                            <div class="label">Role</div>
                            <div class="value"><i class="bi bi-briefcase"></i> Data Analyst Intern</div>
                        </div>
                    </div>
                    <div class="iv-footer">
                        <div class="iv-date"><i class="bi bi-calendar3"></i> Wed 13 Aug 2026 · 15:30 · Hybrid</div>
                        <div class="iv-actions">
                            <button class="btn-sm" type="button">Notes</button>
                            <button class="btn-sm primary" type="button">View</button>
                        </div>
                    </div>
                </article>
            </div>
            <!-- Right: company monitor + advisors -->
            <div>
                <div class="side-panel">
                    <h3><i class="bi bi-buildings"></i> Candidates by Company</h3>
                    <p style="font-size:0.78rem;color:var(--color-muted);margin:0 0 12px;">
                        How many of your students interviewed at each company
                    </p>
                    <div id="companyMonitor">
                        <!-- filled by JS from cards -->
                    </div>
                </div>
                <div class="side-panel">
                    <h3><i class="bi bi-person-badge"></i> Advisors on interviews</h3>
                    <div class="advisor-row">
                        <div class="advisor-avatar">SM</div>
                        <div style="flex:1"><strong>Sarah Mitchell</strong><div style="font-size:0.72rem;color:#888">3 interviews</div></div>
                    </div>
                    <div class="advisor-row">
                        <div class="advisor-avatar">JO</div>
                        <div style="flex:1"><strong>James O'Connor</strong><div style="font-size:0.72rem;color:#888">3 interviews</div></div>
                    </div>
                    <div class="advisor-row">
                        <div class="advisor-avatar">PS</div>
                        <div style="flex:1"><strong>Priya Shah</strong><div style="font-size:0.72rem;color:#888">2 interviews</div></div>
                    </div>
                </div>
                <div class="side-panel">
                    <h3><i class="bi bi-info-circle"></i> Tip</h3>
                    <p style="font-size:0.85rem;color:var(--color-muted);line-height:1.5;margin:0;">
                        Use the company panel to see which employers interview your students most often — useful for targeting outreach and prep sessions.
                    </p>
                </div>
            </div>
        </div>
    </div>
</main>
<script>
let activeChip = 'all';
function setChip(el) {
    document.querySelectorAll('.filter-chip').forEach(c => c.classList.remove('active'));
    el.classList.add('active');
    activeChip = el.dataset.status || 'all';
    filterInterviews();
}
function filterInterviews() {
    const q = (document.getElementById('ivSearch').value || '').toLowerCase().trim();
    const status = (document.getElementById('statusFilter').value || '').toLowerCase();
    const advisor = (document.getElementById('advisorFilter').value || '').toLowerCase();
    let visible = 0;
    document.querySelectorAll('.interview-card').forEach(card => {
        const search = (card.dataset.search || '').toLowerCase();
        const st = (card.dataset.status || '').toLowerCase();
        const adv = (card.dataset.advisor || '').toLowerCase();
        const matchQ = !q || search.includes(q);
        const matchSt = !status || st === status;
        const matchAdv = !advisor || adv === advisor;
        const matchChip = activeChip === 'all' || st === activeChip;
        const show = matchQ && matchSt && matchAdv && matchChip;
        card.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    let empty = document.getElementById('emptyIv');
    if (visible === 0) {
        if (!empty) {
            empty = document.createElement('div');
            empty.id = 'emptyIv';
            empty.className = 'empty-state';
            empty.innerHTML = '<i class="bi bi-calendar-x"></i><p>No interviews match your filters.</p>';
            document.getElementById('interviewList').appendChild(empty);
        }
    } else if (empty) empty.remove();
    rebuildCompanyMonitor();
}
function rebuildCompanyMonitor() {
    const counts = {};
    document.querySelectorAll('.interview-card').forEach(card => {
        if (card.style.display === 'none') return;
        const company = card.dataset.company || 'Unknown';
        counts[company] = (counts[company] || 0) + 1;
    });
    const entries = Object.entries(counts).sort((a, b) => b[1] - a[1]);
    const max = entries.length ? entries[0][1] : 1;
    const box = document.getElementById('companyMonitor');
    if (!entries.length) {
        box.innerHTML = '<p style="font-size:0.84rem;color:#888;margin:0;">No companies in view.</p>';
        return;
    }
    box.innerHTML = entries.map(([name, n]) => {
        const initials = name.split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase();
        const pct = Math.round((n / max) * 100);
        return `
        <div class="company-row">
            <div class="company-logo">${initials}</div>
            <div class="company-info">
                <div class="company-name">${escapeHtml(titleCase(name))}</div>
                <div class="company-sub">${n} candidate${n !== 1 ? 's' : ''} interviewed</div>
                <div class="bar-bg"><div class="bar-fill" style="width:${pct}%"></div></div>
            </div>
            <div class="company-count">${n}</div>
        </div>`;
    }).join('');
}
function titleCase(s) {
    return s.replace(/\b\w/g, c => c.toUpperCase());
}
function escapeHtml(s) {
    return s.replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
document.querySelectorAll('.btn-sm').forEach(btn => {
    btn.addEventListener('click', () => alert('Frontend only — wire to backend when ready.'));
});
rebuildCompanyMonitor();
</script>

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
</body>
</html>