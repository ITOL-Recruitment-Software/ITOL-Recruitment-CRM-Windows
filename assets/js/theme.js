/**
 * Light / dark mode switch (see includes/ui.php).
 *
 * The theme is already set on <html data-theme> before the page draws; this
 * adds the sun/moon button to the top bar (or a floating one on pages without
 * it, like Login) and saves the choice on this device.
 *
 * Pages can react to a change (for example to redraw charts):
 *   document.addEventListener('crm-theme-change', e => e.detail.theme)
 */
(function () {
    'use strict';

    var KEY = 'crm-theme';
    var root = document.documentElement;

    function current() {
        return root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    }

    function paint(btn) {
        var dark = current() === 'dark';
        btn.innerHTML = '<i class="bi ' + (dark ? 'bi-sun' : 'bi-moon') + '" aria-hidden="true"></i>';
        btn.setAttribute('aria-label', dark ? 'Switch to light mode' : 'Switch to dark mode');
        btn.title = dark ? 'Light mode' : 'Dark mode';
        btn.setAttribute('aria-pressed', dark ? 'true' : 'false');
    }

    function set(theme) {
        root.setAttribute('data-theme', theme);
        try { localStorage.setItem(KEY, theme); } catch (e) { /* private mode */ }
        document.querySelectorAll('.theme-toggle').forEach(paint);
        document.dispatchEvent(new CustomEvent('crm-theme-change', { detail: { theme: theme } }));
    }

    window.CrmTheme = {
        get: current,
        set: set,
        toggle: function () { set(current() === 'dark' ? 'light' : 'dark'); }
    };

    function addButton() {
        if (document.querySelector('.theme-toggle')) return;
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'theme-toggle';
        btn.addEventListener('click', window.CrmTheme.toggle);
        paint(btn);

        var actions = document.querySelector('.top-nav .user-actions');
        if (actions) {
            var profile = actions.querySelector('.profile-menu-container');
            actions.insertBefore(btn, profile || null);
        } else {
            btn.classList.add('theme-toggle--floating');
            document.body.appendChild(btn);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', addButton);
    } else {
        addButton();
    }
})();
