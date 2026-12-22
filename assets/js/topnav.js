/**
 * Shared top bar (includes/topnav.php): the account menu.
 *
 * The account button opens and closes the menu; a click elsewhere or Escape
 * closes it. Items inside the menu (like the festive switch) keep it open.
 * Pages may still define window.toggleProfileMenu for older code; it is not
 * needed for the shared bar.
 */
(function () {
    'use strict';

    function init() {
        var btn = document.querySelector('.crm-topnav .tn-avatar');
        var menu = document.getElementById('profileDropdown');
        if (!btn || !menu) return;

        function setOpen(open) {
            menu.classList.toggle('show', open);
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            setOpen(!menu.classList.contains('show'));
        });
        document.addEventListener('click', function (e) {
            if (!e.target.closest('.crm-topnav .profile-menu-container')) setOpen(false);
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && menu.classList.contains('show')) {
                setOpen(false);
                btn.focus();
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
