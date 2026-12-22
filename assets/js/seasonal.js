/**
 * Festive themes: Christmas and New Year (see includes/seasonal.php).
 *
 * <html data-season-available="christmas|newyear"> says a season is on today;
 * <html data-season="…"> says it is showing (not turned off on this device).
 * Adds:
 *  - a snowflake / sparkle button in the top bar to turn it off or on
 *    (saved on this device: localStorage crm-festive = off);
 *  - Christmas: fairy lights under the top bar and gentle snowfall;
 *  - New Year: a gold shimmer under the top bar, drifting sparkles and, on
 *    31 Dec and 1 Jan, a short confetti burst once a day.
 * No movement for people who ask their system for reduced motion.
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var season = root.getAttribute('data-season-available');
    if (season !== 'christmas' && season !== 'newyear') return;

    var KEY = 'crm-festive';
    var reduced = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
    var canvas = null, ctx = null, particles = [], confetti = [], raf = 0, lastFrame = 0;
    var resizeTimer = 0;

    function isOn() { return root.getAttribute('data-season') === season; }

    /* ── Top bar decoration ─────────────────────────────────────────── */
    function topNav() { return document.querySelector('.top-nav'); }

    function drawLights() {
        var nav = topNav();
        if (!nav) return;
        var old = nav.querySelector('.season-lights, .season-shimmer');
        if (old) old.remove();
        if (!isOn()) return;
        if (season === 'newyear') {
            var line = document.createElement('div');
            line.className = 'season-shimmer';
            line.setAttribute('aria-hidden', 'true');
            nav.appendChild(line);
            return;
        }
        var wrap = document.createElement('div');
        wrap.className = 'season-lights';
        wrap.setAttribute('aria-hidden', 'true');
        var colours = ['red', 'gold', 'green', 'blue'];
        var count = Math.max(8, Math.min(60, Math.floor(nav.clientWidth / 40)));
        for (var i = 0; i < count; i++) {
            var b = document.createElement('span');
            b.className = 'season-bulb season-bulb--' + colours[i % colours.length];
            b.style.setProperty('--d', ((i * 0.37) % 2.4).toFixed(2) + 's');
            wrap.appendChild(b);
        }
        nav.appendChild(wrap);
    }

    /* ── Snow / sparkles ───────────────────────────────────────────── */
    function rand(a, b) { return a + Math.random() * (b - a); }

    function makeParticle(anywhere) {
        var w = canvas.width, h = canvas.height, dpr = window.devicePixelRatio || 1;
        if (season === 'christmas') {
            return {
                x: rand(0, w), y: anywhere ? rand(0, h) : rand(-20, -5) * dpr,
                r: rand(1, 3.2) * dpr, vy: rand(0.35, 1.1) * dpr, sway: rand(0.4, 1.2) * dpr,
                phase: rand(0, Math.PI * 2), a: rand(0.55, 0.95)
            };
        }
        return {
            x: rand(0, w), y: anywhere ? rand(0, h) : rand(-20, -5) * dpr,
            r: rand(1.6, 3.6) * dpr, vy: rand(0.15, 0.5) * dpr, sway: rand(0.2, 0.6) * dpr,
            phase: rand(0, Math.PI * 2), tw: rand(0.02, 0.06), a: 1,
            gold: Math.random() < 0.7
        };
    }

    function sizeCanvas() {
        if (!canvas) return;
        var dpr = window.devicePixelRatio || 1;
        canvas.width = Math.floor(window.innerWidth * dpr);
        canvas.height = Math.floor(window.innerHeight * dpr);
        var target = season === 'christmas'
            ? Math.min(80, Math.round(window.innerWidth / 20))
            : Math.min(45, Math.round(window.innerWidth / 34));
        particles = [];
        for (var i = 0; i < target; i++) particles.push(makeParticle(true));
    }

    function drawStar(x, y, r) {
        ctx.beginPath();
        ctx.moveTo(x, y - r * 2);
        ctx.quadraticCurveTo(x, y, x + r * 2, y);
        ctx.quadraticCurveTo(x, y, x, y + r * 2);
        ctx.quadraticCurveTo(x, y, x - r * 2, y);
        ctx.quadraticCurveTo(x, y, x, y - r * 2);
        ctx.fill();
    }

    function frame(t) {
        raf = requestAnimationFrame(frame);
        if (t - lastFrame < 32) return;           // about 30 frames a second is plenty
        lastFrame = t;
        var w = canvas.width, h = canvas.height;
        ctx.clearRect(0, 0, w, h);
        var dark = root.getAttribute('data-theme') === 'dark';

        for (var i = 0; i < particles.length; i++) {
            var p = particles[i];
            p.phase += 0.02;
            p.y += p.vy;
            p.x += Math.sin(p.phase) * p.sway * 0.5;
            if (p.y > h + 10 || p.x < -20 || p.x > w + 20) { particles[i] = makeParticle(false); continue; }
            if (season === 'christmas') {
                ctx.globalAlpha = p.a;
                ctx.fillStyle = '#ffffff';
                ctx.shadowColor = dark ? 'rgba(255,255,255,.6)' : 'rgba(100,116,139,.55)';
                ctx.shadowBlur = 3;
                ctx.beginPath();
                ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
                ctx.fill();
            } else {
                ctx.globalAlpha = 0.35 + 0.65 * Math.abs(Math.sin(p.phase * p.tw * 40));
                ctx.fillStyle = p.gold ? '#fbbf24' : (dark ? '#e5e7eb' : '#94a3b8');
                ctx.shadowColor = p.gold ? 'rgba(251,191,36,.8)' : 'rgba(148,163,184,.7)';
                ctx.shadowBlur = 6;
                drawStar(p.x, p.y, p.r);
            }
        }

        // New Year confetti burst
        if (confetti.length) {
            ctx.shadowBlur = 0;
            for (var j = confetti.length - 1; j >= 0; j--) {
                var c = confetti[j];
                c.vy += 0.06 * c.dpr; c.vx *= 0.99; c.x += c.vx; c.y += c.vy; c.rot += c.vr; c.life--;
                if (c.life <= 0 || c.y > h + 20) { confetti.splice(j, 1); continue; }
                ctx.globalAlpha = Math.min(1, c.life / 40);
                ctx.save();
                ctx.translate(c.x, c.y);
                ctx.rotate(c.rot);
                ctx.fillStyle = c.colour;
                ctx.fillRect(-c.s / 2, -c.s / 4, c.s, c.s / 2);
                ctx.restore();
            }
        }
        ctx.globalAlpha = 1;
        ctx.shadowBlur = 0;
    }

    function burstConfetti() {
        var md = new Date();
        var m = md.getMonth() + 1, d = md.getDate();
        if (!((m === 12 && d === 31) || (m === 1 && d === 1)) && !/[?&]season=newyear/.test(location.search)) return;
        var today = md.getFullYear() + '-' + m + '-' + d;
        try {
            if (localStorage.getItem('crm-festive-confetti') === today && !/[?&]season=/.test(location.search)) return;
            localStorage.setItem('crm-festive-confetti', today);
        } catch (e) { /* private mode: show it anyway */ }
        var dpr = window.devicePixelRatio || 1;
        var colours = ['#fbbf24', '#f59e0b', '#e5e7eb', '#00b2a9', '#f472b6', '#60a5fa'];
        for (var i = 0; i < 140; i++) {
            confetti.push({
                x: canvas.width * rand(0.2, 0.8), y: canvas.height * rand(0.05, 0.2),
                vx: rand(-7, 7) * dpr, vy: rand(-9, -2) * dpr, rot: rand(0, 6), vr: rand(-0.2, 0.2),
                s: rand(6, 11) * dpr, life: Math.round(rand(110, 180)), dpr: dpr,
                colour: colours[i % colours.length]
            });
        }
    }

    function startCanvas() {
        if (reduced || canvas) return;
        canvas = document.createElement('canvas');
        canvas.className = 'season-canvas';
        canvas.setAttribute('aria-hidden', 'true');
        document.body.appendChild(canvas);
        ctx = canvas.getContext('2d');
        sizeCanvas();
        if (season === 'newyear') burstConfetti();
        raf = requestAnimationFrame(frame);
    }

    function stopCanvas() {
        if (raf) cancelAnimationFrame(raf);
        raf = 0;
        if (canvas) canvas.remove();
        canvas = null; ctx = null; particles = []; confetti = [];
    }

    /* ── On/off button ──────────────────────────────────────────────── */
    function paint(btn) {
        var on = isOn();
        var name = season === 'christmas' ? 'Christmas theme' : 'New Year theme';
        if (btn.classList.contains('festive-toggle--menu')) {
            // Account menu item: "Christmas theme: On"
            btn.textContent = name + ': ' + (on ? 'On' : 'Off');
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
            btn.removeAttribute('aria-label');
            btn.removeAttribute('title');
            return;
        }
        btn.innerHTML = '<i class="bi ' + (season === 'christmas' ? 'bi-snowflake' : 'bi-stars') + '" aria-hidden="true"></i>';
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        btn.setAttribute('aria-label', (on ? 'Turn off the ' : 'Turn on the ') + name);
        btn.title = (on ? 'Turn off the ' : 'Turn on the ') + name;
    }

    function apply() {
        if (isOn()) {
            drawLights();
            startCanvas();
        } else {
            drawLights();
            stopCanvas();
        }
        document.querySelectorAll('.festive-toggle').forEach(paint);
    }

    function toggle() {
        if (isOn()) {
            root.removeAttribute('data-season');
            try { localStorage.setItem(KEY, 'off'); } catch (e) { /* ignore */ }
        } else {
            root.setAttribute('data-season', season);
            try { localStorage.removeItem(KEY); } catch (e) { /* ignore */ }
        }
        apply();
    }

    function addButton() {
        if (document.querySelector('.festive-toggle')) return;
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'festive-toggle';
        btn.addEventListener('click', toggle);
        // Shared top bar: an item in the account menu, above "Log out".
        var menu = document.querySelector('.crm-topnav .profile-dropdown');
        if (menu) {
            btn.classList.add('festive-toggle--menu');
            paint(btn);
            menu.insertBefore(btn, menu.querySelector('.tn-menu-logout'));
            return;
        }
        paint(btn);
        var actions = document.querySelector('.top-nav .user-actions');
        if (actions) {
            var before = actions.querySelector('.theme-toggle') || actions.querySelector('.profile-menu-container');
            actions.insertBefore(btn, before || null);
        } else {
            btn.classList.add('festive-toggle--floating');
            document.body.appendChild(btn);
        }
    }

    function init() {
        // theme.js adds its button on DOMContentLoaded too; wait a tick so ours sits next to it.
        setTimeout(function () {
            addButton();
            apply();
        }, 0);
        window.addEventListener('resize', function () {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(function () {
                if (!isOn()) return;
                drawLights();
                sizeCanvas();
            }, 200);
        });
        document.addEventListener('visibilitychange', function () {
            if (!canvas) return;
            if (document.hidden) { cancelAnimationFrame(raf); raf = 0; }
            else if (!raf) { raf = requestAnimationFrame(frame); }
        });
    }

    window.CrmFestive = { season: season, isOn: isOn, toggle: toggle };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
