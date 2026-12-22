/**
 * GitHub activity for tech students — student cards on pages/contacts.php
 * (tab=github) and the GitHub card on pages/contact_preview.php.
 * Data comes from actions/github_profile.php (see includes/github.php).
 *
 *   <section data-gh-preview data-contact-id="…" data-csrf="…">  → full card
 *   <div data-gh-cards> with <article data-gh-card data-contact-id> → student cards
 */
(function () {
    'use strict';

    var ENDPOINT = '../actions/github_profile.php';
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function num(n) { return Number(n || 0).toLocaleString('en-GB'); }
    function plural(n, word) { return num(n) + ' ' + word + (Number(n) === 1 ? '' : 's'); }
    function parseDay(iso) {
        var p = String(iso).slice(0, 10).split('-');
        return new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2]));
    }
    /** "Tue 14 Oct 2026" */
    function longDate(iso) {
        var d = parseDay(iso);
        return DAYS[d.getDay()] + ' ' + d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear();
    }
    function monthYear(iso) {
        var d = new Date(iso);
        return isNaN(d) ? '' : MONTHS[d.getMonth()] + ' ' + d.getFullYear();
    }
    function daysAgo(iso) {
        if (!iso) return null;
        var then = parseDay(iso), today = new Date();
        today = new Date(today.getFullYear(), today.getMonth(), today.getDate());
        return Math.max(0, Math.round((today - then) / 86400000));
    }
    function daysAgoText(iso) {
        var n = daysAgo(iso);
        if (n === null) return '';
        if (n === 0) return 'today';
        if (n === 1) return 'yesterday';
        if (n < 60) return n + ' days ago';
        if (n < 730) return Math.round(n / 30) + ' months ago';
        return Math.round(n / 365) + ' years ago';
    }
    function minutesAgoText(ts, now) {
        if (!ts) return '';
        var s = Math.max(0, (now || Date.now() / 1000) - ts);
        if (s < 60) return 'just now';
        if (s < 3600) return Math.round(s / 60) + ' min ago';
        if (s < 86400) return Math.round(s / 3600) + ' h ago';
        return Math.round(s / 86400) + ' days ago';
    }
    function initials(name) {
        return String(name || '?').trim().split(/\s+/).slice(0, 2).map(function (w) { return w.charAt(0); }).join('').toUpperCase() || '?';
    }
    function sized(url, px) { return url + (url.indexOf('?') === -1 ? '?' : '&') + 's=' + px; }
    /** Show the initials instead when an avatar can't be loaded. */
    function avatarFallback(img) {
        if (!img) return;
        var swap = function () {
            var span = document.createElement('span');
            span.className = img.className;
            span.textContent = img.getAttribute('data-initials') || '?';
            img.replaceWith(span);
        };
        if (img.complete && img.naturalWidth === 0) swap();
        else img.addEventListener('error', swap);
    }
    function cellLabel(c) {
        return (c[1] === 0 ? 'No contributions' : plural(c[1], 'contribution')) + ' on ' + longDate(c[0]);
    }

    /* ─────────────── Shared tooltip ─────────────── */
    var tip;
    function showTip(el, text) {
        if (!tip) {
            tip = document.createElement('div');
            tip.className = 'gh-tip';
            tip.setAttribute('role', 'tooltip');
            tip.id = 'gh-tip';
            document.body.appendChild(tip);
        }
        tip.textContent = text;
        tip.hidden = false;
        var r = el.getBoundingClientRect();
        var w = tip.offsetWidth, h = tip.offsetHeight;
        var left = Math.min(window.innerWidth - w - 6, Math.max(6, r.left + r.width / 2 - w / 2));
        var top = r.top - h - 8;
        tip.classList.toggle('gh-tip--below', top < 4);
        if (top < 4) top = r.bottom + 8;
        tip.style.left = left + 'px';
        tip.style.top = top + 'px';
        tip.style.setProperty('--arrow-x', (r.left + r.width / 2 - left) + 'px');
    }
    function hideTip() { if (tip) tip.hidden = true; }
    window.addEventListener('scroll', hideTip, true);
    window.addEventListener('resize', hideTip);

    /* ─────────────── Full heatmap ─────────────── */
    function renderCalendar(host, cal) {
        var weeks = cal.weeks || [];
        var n = weeks.length;
        var summary = plural(cal.total, 'contribution') + (cal.partial ? ' in the last 90 days' : ' in the last year');
        if (cal.busiest) summary += '. Busiest day ' + longDate(cal.busiest.date) + ' with ' + plural(cal.busiest.count, 'contribution');
        summary += '. Current streak ' + plural(cal.current_streak, 'day') + ', longest ' + plural(cal.longest_streak, 'day') + '.';

        var months = (cal.months || []).map(function (m) {
            return '<span style="grid-column:' + (m.week + 1) + ' / span 4">' + esc(m.label) + '</span>';
        }).join('');
        var cells = [];
        var last = null;
        weeks.forEach(function (week, w) {
            week.forEach(function (c, d) {
                if (!c) {
                    cells.push('<span class="gh-cal__cell gh-cal__cell--empty" style="grid-column:' + (w + 1) + ';grid-row:' + (d + 1) + '" aria-hidden="true"></span>');
                    return;
                }
                last = cells.length;
                cells.push('<span class="gh-cal__cell" data-l="' + c[2] + '" data-w="' + w + '" data-d="' + d + '" role="img" tabindex="-1" aria-label="' + esc(cellLabel(c)) + '" style="grid-column:' + (w + 1) + ';grid-row:' + (d + 1) + '"></span>');
            });
        });
        if (last !== null) cells[last] = cells[last].replace('tabindex="-1"', 'tabindex="0"');

        host.innerHTML =
            '<div class="gh-cal" style="--gh-weeks:' + n + '">' +
                '<p class="gh-sr" id="' + host.id + '-help">' + esc(summary) + ' Use the arrow keys to move between days.</p>' +
                '<div class="gh-cal__scroll">' +
                    '<div class="gh-cal__inner">' +
                        '<div class="gh-cal__months" aria-hidden="true">' + months + '</div>' +
                        '<div class="gh-cal__days" aria-hidden="true"><span style="grid-row:2">Mon</span><span style="grid-row:4">Wed</span><span style="grid-row:6">Fri</span></div>' +
                        '<div class="gh-cal__grid" role="group" aria-label="' + esc(summary) + '" aria-describedby="' + host.id + '-help">' + cells.join('') + '</div>' +
                    '</div>' +
                '</div>' +
                '<div class="gh-cal__foot">' +
                    '<span class="gh-cal__note">' + (cal.partial ? 'Last 90 days only — the full calendar could not be read.' : '') + '</span>' +
                    '<span class="gh-legend" aria-hidden="true">Less <i data-l="0"></i><i data-l="1"></i><i data-l="2"></i><i data-l="3"></i><i data-l="4"></i> More</span>' +
                '</div>' +
            '</div>';

        var scroll = host.querySelector('.gh-cal__scroll');
        var grid = host.querySelector('.gh-cal__grid');
        scroll.scrollLeft = scroll.scrollWidth;
        // Keep the newest weeks in view if the card is resized (e.g. sidebar toggles).
        requestAnimationFrame(function () { scroll.scrollLeft = scroll.scrollWidth; });

        grid.addEventListener('mouseover', function (e) {
            var c = e.target.closest('.gh-cal__cell[aria-label]');
            if (c) showTip(c, c.getAttribute('aria-label'));
        });
        grid.addEventListener('mouseleave', hideTip);
        grid.addEventListener('focusin', function (e) {
            var c = e.target.closest('.gh-cal__cell[aria-label]');
            if (c) {
                c.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                showTip(c, c.getAttribute('aria-label'));
            }
        });
        grid.addEventListener('focusout', hideTip);
        grid.addEventListener('keydown', function (e) {
            var cur = e.target.closest('.gh-cal__cell[aria-label]');
            if (!cur) return;
            var w = +cur.dataset.w, d = +cur.dataset.d, target = null;
            var find = function (ww, dd) { return grid.querySelector('.gh-cal__cell[data-w="' + ww + '"][data-d="' + dd + '"]'); };
            switch (e.key) {
                case 'ArrowLeft': target = find(w - 1, d); break;
                case 'ArrowRight': target = find(w + 1, d); break;
                case 'ArrowUp': target = find(w, d - 1); break;
                case 'ArrowDown': target = find(w, d + 1); break;
                case 'Home': target = grid.querySelector('.gh-cal__cell[aria-label]'); break;
                case 'End': var all = grid.querySelectorAll('.gh-cal__cell[aria-label]'); target = all[all.length - 1]; break;
                default: return;
            }
            e.preventDefault();
            if (target) {
                cur.setAttribute('tabindex', '-1');
                target.setAttribute('tabindex', '0');
                target.focus({ preventScroll: true });
            }
        });
    }

    /* ─────────────── Mini heatmap (cards) ─────────────── */
    function miniHeatmap(weeks) {
        var cells = [];
        (weeks || []).forEach(function (week) {
            week.forEach(function (c) {
                cells.push(c ? '<i data-l="' + c[2] + '" title="' + esc(cellLabel(c)) + '"></i>' : '<i class="gh-mini__empty"></i>');
            });
        });
        return '<div class="gh-mini" style="--gh-weeks:' + (weeks || []).length + '" aria-hidden="true">' + cells.join('') + '</div>';
    }

    /* ─────────────── Languages ─────────────── */
    function pct(p) { return p >= 1 ? p + '%' : '<1%'; }
    function languagesHtml(langs, line, exact) {
        if (!langs || !langs.length) return '<p class="gh-muted">No languages found in public repositories yet.</p>';
        var bar = langs.map(function (l) {
            return '<span style="width:' + l.percent + '%;background:' + esc(l.color) + '" title="' + esc(l.name + ' ' + pct(l.percent)) + '"></span>';
        }).join('');
        var list = langs.map(function (l) {
            return '<li><i class="gh-dot" style="background:' + esc(l.color) + '"></i><span class="gh-lang__name">' + esc(l.name) + '</span><span class="gh-lang__pct">' + pct(l.percent) + '</span></li>';
        }).join('');
        return (line ? '<p class="gh-lang__line">' + esc(line) + '</p>' : '') +
            '<div class="gh-lang__bar" role="img" aria-label="' + esc(langs.map(function (l) { return l.name + ' ' + pct(l.percent); }).join(', ')) + '">' + bar + '</div>' +
            '<ul class="gh-lang__list">' + list + '</ul>' +
            '<p class="gh-fine">' + (exact ? 'Share of code across their most recently updated repositories.' : 'Based on the main language of each of their own repositories, weighted by size.') + '</p>';
    }

    function langChips(langs) {
        if (!langs || !langs.length) return '<span class="gh-muted">No languages yet</span>';
        return langs.map(function (l) {
            return '<span class="gh-chip"><i class="gh-dot" style="background:' + esc(l.color) + '"></i>' + esc(l.name) + '</span>';
        }).join('');
    }

    /* ─────────────── Preview card ─────────────── */
    function initPreview(root) {
        var id = root.dataset.contactId;
        var csrf = root.dataset.csrf || '';
        var body = root.querySelector('[data-gh-body]');
        var btn = root.querySelector('[data-gh-refresh]');
        var updated = root.querySelector('[data-gh-updated]');
        var calId = 'gh-cal-' + id;

        function state(kind, title, text) {
            body.innerHTML = '<div class="gh-state gh-state--' + kind + '"><strong>' + esc(title) + '</strong>' + (text ? '<p>' + esc(text) + '</p>' : '') + '</div>';
        }

        function render(d, now, note) {
            var p = d.profile || {};
            var cal = d.calendar;
            var name = p.name || d.username;
            var avatar = p.avatar_url
                ? '<img class="gh-avatar gh-avatar--lg" src="' + esc(sized(p.avatar_url, 128)) + '" alt="" data-initials="' + esc(initials(name)) + '">'
                : '<span class="gh-avatar gh-avatar--lg">' + esc(initials(name)) + '</span>';
            var notes = [];
            if (note) notes.push(note);
            if (d.rate_limited) notes.push('GitHub’s rate limit was reached, so this is the last saved copy.');
            else if (d.error) notes.push('GitHub couldn’t be reached, so this is the last saved copy.');

            var tiles = [
                [cal ? num(cal.total) : '—', cal && cal.partial ? 'Last 90 days' : 'Contributions'],
                [cal ? plural(cal.current_streak, 'day') : '—', 'Current streak'],
                [cal ? plural(cal.longest_streak, 'day') : '—', 'Longest streak'],
                [num(p.public_repos), 'Public repos'],
                [num(p.followers), 'Followers'],
            ].map(function (t) {
                return '<div class="gh-tile"><span class="gh-tile__value">' + esc(t[0]) + '</span><span class="gh-tile__label">' + esc(t[1]) + '</span></div>';
            }).join('');

            var repos = (d.recent_repos || []).map(function (r) {
                var title = r.html_url
                    ? '<a href="' + esc(r.html_url) + '" target="_blank" rel="noopener noreferrer">' + esc(r.name) + '</a>'
                    : esc(r.name);
                return '<li class="gh-repo">' +
                    '<div class="gh-repo__name">' + title + (r.fork ? ' <span class="gh-tag">Fork</span>' : '') + '</div>' +
                    (r.description ? '<p class="gh-repo__desc">' + esc(r.description) + '</p>' : '') +
                    '<div class="gh-repo__meta">' +
                        (r.language ? '<span><i class="gh-dot" style="background:' + esc(r.color) + '"></i>' + esc(r.language) + '</span>' : '') +
                        (r.stars ? '<span><i class="bi bi-star" aria-hidden="true"></i> ' + num(r.stars) + '<span class="gh-sr"> stars</span></span>' : '') +
                        (r.pushed_at ? '<span>Updated ' + esc(daysAgoText(r.pushed_at)) + '</span>' : '') +
                    '</div></li>';
            }).join('');

            body.innerHTML =
                '<div class="gh-profile">' + avatar +
                    '<div class="gh-profile__text">' +
                        '<div class="gh-profile__name">' + esc(name) + (p.name ? ' <span class="gh-profile__login">' + esc(d.username) + '</span>' : '') + '</div>' +
                        (p.bio ? '<p class="gh-profile__bio">' + esc(p.bio) + '</p>' : '') +
                        (p.created_at ? '<p class="gh-profile__joined">On GitHub since ' + esc(monthYear(p.created_at)) + '</p>' : '') +
                    '</div>' +
                    '<a class="gh-btn" href="' + esc(p.html_url || ('https://github.com/' + d.username)) + '" target="_blank" rel="noopener noreferrer">View profile <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></a>' +
                '</div>' +
                (notes.length ? '<p class="gh-note" role="status">' + esc(notes.join(' ')) + '</p>' : '') +
                '<div class="gh-tiles">' + tiles + '</div>' +
                '<div class="gh-block"><h4 class="gh-block__title">Contributions</h4><div id="' + calId + '"></div></div>' +
                '<div class="gh-split">' +
                    '<div class="gh-block"><h4 class="gh-block__title">Languages</h4>' + languagesHtml(d.languages, d.language_line, d.exact_languages) + '</div>' +
                    '<div class="gh-block"><h4 class="gh-block__title">Recent repositories</h4>' +
                        (repos ? '<ul class="gh-repos">' + repos + '</ul>' : '<p class="gh-muted">No public repositories yet.</p>') +
                    '</div>' +
                '</div>';

            avatarFallback(body.querySelector('img.gh-avatar'));
            var calHost = document.getElementById(calId);
            if (cal && cal.weeks && cal.weeks.length) renderCalendar(calHost, cal);
            else calHost.innerHTML = '<p class="gh-muted">The contribution calendar isn’t available right now.</p>';
            if (updated) updated.textContent = d.fetched_at ? 'Updated ' + minutesAgoText(d.fetched_at, now) : '';
        }

        function load(refresh) {
            if (btn) { btn.disabled = true; btn.classList.add('is-busy'); }
            if (!refresh) body.innerHTML = skeleton();
            var headers = { 'Accept': 'application/json' };
            if (refresh) headers['X-CSRF-Token'] = csrf;
            fetch(ENDPOINT + '?contact_id=' + encodeURIComponent(id) + (refresh ? '&refresh=1' : ''), { credentials: 'same-origin', headers: headers })
                .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { status: r.status, json: j }; }); })
                .then(function (res) {
                    var j = res.json || {};
                    if (res.status === 200 && j.state === 'ok') return render(j.data, j.now);
                    if (res.status === 200 && j.state === 'not_found') {
                        return state('missing', 'GitHub user not found', 'No GitHub account called “' + (j.username || '') + '” exists. Check the link in Social Profiles.');
                    }
                    if (res.status === 429 && j.data && j.state === 'ok') return render(j.data, j.now, j.message);
                    if (res.status === 429) return flash(j.message);
                    if (res.status === 403 && j.code === 'forbidden') {
                        state('locked', 'GitHub activity not available', j.message || 'GitHub activity is only shown to the student’s advisor.');
                        if (root.dataset.ghUser) {
                            var a = document.createElement('a');
                            a.className = 'gh-btn';
                            a.href = 'https://github.com/' + encodeURIComponent(root.dataset.ghUser);
                            a.target = '_blank';
                            a.rel = 'noopener noreferrer';
                            a.textContent = 'Open ' + root.dataset.ghUser + ' on GitHub';
                            body.querySelector('.gh-state').appendChild(a);
                        }
                        if (btn) btn.hidden = true;
                        return;
                    }
                    if (res.status === 401) return state('error', 'Signed out', 'Your session has ended. Refresh the page and sign in again.');
                    if (res.status === 403) return flash(j.message || 'Refresh the page and try again.');
                    if (res.status === 503) return state('error', j.rate_limited ? 'GitHub is busy' : 'GitHub is unavailable', j.message || 'Please try again in a few minutes.');
                    if (res.status === 422 && j.code === 'invalid_link') return state('invalid', 'Invalid GitHub link', j.message);
                    state('error', 'Couldn’t load GitHub activity', j.message || 'Please try again.');
                })
                .catch(function () { state('error', 'Couldn’t load GitHub activity', 'Check your connection and try again.'); })
                .then(function () { if (btn) { btn.disabled = false; btn.classList.remove('is-busy'); } });
        }

        function flash(msg) {
            if (!msg) return;
            var n = root.querySelector('.gh-note--flash');
            if (!n) {
                n = document.createElement('p');
                n.className = 'gh-note gh-note--flash';
                n.setAttribute('role', 'status');
                body.insertBefore(n, body.firstChild ? body.firstChild.nextSibling : null);
            }
            n.textContent = msg;
        }

        function skeleton() {
            return '<div class="gh-skel" aria-busy="true" aria-label="Loading GitHub activity">' +
                '<div class="gh-skel__row"><span class="gh-skel__circle"></span><span class="gh-skel__line" style="width:40%"></span></div>' +
                '<div class="gh-tiles">' + new Array(6).join('<span class="gh-skel__tile"></span>') + '</div>' +
                '<span class="gh-skel__block"></span></div>';
        }

        if (btn) btn.addEventListener('click', function () { load(true); });
        load(false);
    }

    /* ─────────────── Student cards ─────────────── */
    function initCards(root) {
        var cards = Array.prototype.slice.call(root.querySelectorAll('[data-gh-card][data-gh-user]'));
        if (!cards.length) return;
        var byId = {};
        cards.forEach(function (c) { byId[c.dataset.contactId] = c; });

        function fill(card, d) {
            var body = card.querySelector('[data-gh-body]');
            card.classList.remove('is-loading');
            if (d && d.status === 'error') {
                body.innerHTML = '<p class="gh-card__problem">' + (d.rate_limited ? 'GitHub is busy' : 'GitHub unavailable') + ' — try later</p>';
                return;
            }
            if (!d || d.status === 'not_found') {
                body.innerHTML = '<p class="gh-card__problem">GitHub user “' + esc(card.dataset.ghUser) + '” not found — <a href="contact_preview.php?id=' + esc(card.dataset.contactId) + '&add=github">check the link</a></p>';
                return;
            }
            if (d.avatar_url) {
                var av = card.querySelector('[data-gh-avatar]');
                if (av && av.tagName !== 'IMG') {
                    var img = document.createElement('img');
                    img.className = av.className;
                    img.alt = '';
                    img.loading = 'lazy';
                    img.src = sized(d.avatar_url, 96);
                    img.onerror = function () { img.replaceWith(av); };
                    av.replaceWith(img);
                }
            }
            var active = d.last_active ? 'Last active ' + daysAgoText(d.last_active) : 'No recent activity';
            body.innerHTML =
                (d.weeks && d.weeks.length ? miniHeatmap(d.weeks) : '<div class="gh-mini gh-mini--none">No calendar</div>') +
                '<div class="gh-card__stats"><strong>' + (d.total == null ? '—' : num(d.total)) + '</strong> ' +
                    (d.partial ? 'contributions in the last 90 days' : 'contributions in the last year') + '</div>' +
                '<div class="gh-card__langs">' + langChips(d.languages) + '</div>' +
                '<div class="gh-card__active">' + esc(active) + (d.rate_limited || d.error ? ' · saved copy' : '') + '</div>';
        }

        function failed(card, msg) {
            card.classList.remove('is-loading');
            card.querySelector('[data-gh-body]').innerHTML = '<p class="gh-card__problem">' + esc(msg) + '</p>';
        }

        // 1. Cached data for every card, 20 at a time (never waits on GitHub)
        var missing = [];
        var ids = Object.keys(byId);
        var batches = [];
        for (var i = 0; i < ids.length; i += 20) batches.push(ids.slice(i, i + 20));

        Promise.all(batches.map(function (b) {
            return fetch(ENDPOINT + '?contact_ids=' + b.join(','), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : { items: {} }; })
                .catch(function () { return { items: {} }; })
                .then(function (j) {
                    b.forEach(function (id) {
                        var it = (j.items || {})[id];
                        if (it && it.state === 'cached') {
                            fill(byId[id], it.data);
                            if (it.stale) missing.push(id);   // show the old copy, then update it
                        } else if (it && it.state === 'forbidden') {
                            failed(byId[id], 'Not your student');
                        } else {
                            missing.push(id);
                        }
                    });
                });
        })).then(function () {
            // 2. Fetch the rest from GitHub, 3 at a time, as the cards scroll into view
            var queue = [];
            var running = 0;
            function pump() {
                while (running < 3 && queue.length) {
                    var id = queue.shift();
                    running++;
                    fetch(ENDPOINT + '?compact=1&contact_id=' + encodeURIComponent(id), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                        .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { status: r.status, json: j }; }); })
                        .then((function (id) {
                            return function (res) {
                                var card = byId[id];
                                if (res.status === 200 && res.json.data) fill(card, res.json.data);
                                else if (card.classList.contains('is-loading')) failed(card, res.status === 503 ? 'GitHub unavailable — try later' : (res.json.message || 'Couldn’t load GitHub activity'));
                            };
                        })(id))
                        .catch((function (id) { return function () { if (byId[id].classList.contains('is-loading')) failed(byId[id], 'Couldn’t load GitHub activity'); }; })(id))
                        .then(function () { running--; pump(); });
                }
            }
            var want = {};
            missing.forEach(function (id) { want[id] = true; });
            function enqueue(id) {
                if (!want[id]) return;
                delete want[id];
                queue.push(id);
                pump();
            }
            if ('IntersectionObserver' in window) {
                var io = new IntersectionObserver(function (entries) {
                    entries.forEach(function (e) {
                        if (e.isIntersecting) { io.unobserve(e.target); enqueue(e.target.dataset.contactId); }
                    });
                }, { rootMargin: '200px' });
                missing.forEach(function (id) { io.observe(byId[id]); });
            } else {
                missing.forEach(enqueue);
            }
        });
    }

    function boot() {
        document.querySelectorAll('[data-gh-preview]').forEach(initPreview);
        document.querySelectorAll('[data-gh-cards]').forEach(initCards);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();

    window.CrmGitHub = { renderCalendar: renderCalendar, longDate: longDate, daysAgoText: daysAgoText };
})();
