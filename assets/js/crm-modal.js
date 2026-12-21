/**
 * Shared popup behaviour for .crm-modal elements (see assets/css/crm-modal.css).
 *
 *   CrmModal.open('noteModal')   CrmModal.close('noteModal')
 *
 * - The popup is moved to <body> when opened, so a blurred or transformed
 *   parent (like the top navigation bar) can't push it off-centre.
 * - Closes with Esc, a click on the dimmed backdrop, or any [data-modal-close].
 * - Page scrolling is locked while a popup is open; focus goes to the first
 *   field and returns to where it was on close.
 *
 * Also wires up the My Profile popup (includes/profile_modal.php):
 * openProfilePopup() and saveProfile() are kept as globals because every
 * page's profile menu calls openProfilePopup() from an onclick.
 */
(function () {
    'use strict';

    var lastFocus = [];

    function el(target) {
        return typeof target === 'string' ? document.getElementById(target) : target;
    }

    function openModals() {
        return document.querySelectorAll('.crm-modal:not([hidden])');
    }

    function open(target) {
        var modal = el(target);
        if (!modal) return;
        if (modal.parentElement !== document.body) document.body.appendChild(modal);
        lastFocus.push(document.activeElement);
        modal.hidden = false;
        document.body.classList.add('crm-modal-open');
        var first = modal.querySelector(
            'input:not([type=hidden]):not([readonly]):not([disabled]), textarea, select, button.crm-btn--primary'
        );
        if (first) setTimeout(function () { first.focus(); }, 30);
        modal.dispatchEvent(new CustomEvent('crm-modal:open'));
    }

    function close(target) {
        var modal = el(target);
        if (!modal || modal.hidden) return;
        modal.hidden = true;
        if (!openModals().length) document.body.classList.remove('crm-modal-open');
        var back = lastFocus.pop();
        if (back && typeof back.focus === 'function') back.focus();
        modal.dispatchEvent(new CustomEvent('crm-modal:close'));
    }

    // Close buttons and backdrop clicks. The press must start on the backdrop
    // too, so selecting text in a field and releasing outside doesn't close it.
    var pressedOn = null;
    document.addEventListener('mousedown', function (e) { pressedOn = e.target; });
    document.addEventListener('click', function (e) {
        var closer = e.target.closest('[data-modal-close]');
        if (closer) {
            close(closer.closest('.crm-modal'));
            return;
        }
        if (e.target.classList && e.target.classList.contains('crm-modal') && pressedOn === e.target) {
            close(e.target);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        var shown = openModals();
        if (shown.length) close(shown[shown.length - 1]);
    });

    window.CrmModal = { open: open, close: close };

    /* ── My Profile ─────────────────────────────────────── */

    function profileEls() {
        return {
            modal: document.getElementById('profilePopup'),
            form: document.getElementById('profileForm'),
            email: document.getElementById('profileEmail'),
            pic: document.getElementById('profilePicUrl'),
            preview: document.getElementById('profilePicPreview'),
            error: document.getElementById('profileError'),
            save: document.getElementById('profileSaveBtn')
        };
    }

    function showProfileError(message) {
        var p = profileEls();
        p.error.textContent = message;
        p.error.hidden = !message;
    }

    // Show the picture, or the user's initial when no picture loads.
    function showInitial(on) {
        var p = profileEls();
        var initial = document.getElementById('profilePicInitial');
        p.preview.hidden = on;
        if (initial) initial.hidden = !on;
    }

    function updatePreview() {
        var p = profileEls();
        var url = p.pic.value.trim();
        var src = url || p.modal.dataset.defaultPic;
        if (p.preview.getAttribute('src') === src && p.preview.complete) {
            // Same picture as before: the browser won't load it again, so use what it already knows.
            showInitial(!p.preview.naturalWidth);
            return;
        }
        showInitial(false);
        p.preview.src = src;
    }

    window.openProfilePopup = function () {
        var p = profileEls();
        if (!p.modal) return;
        // Start from the saved values each time, so a cancelled edit doesn't linger.
        p.email.value = p.modal.dataset.email || '';
        p.pic.value = p.modal.dataset.pic || '';
        updatePreview();
        showProfileError('');
        p.save.disabled = false;
        p.save.textContent = 'Save changes';
        var dropdown = document.getElementById('profileDropdown');
        if (dropdown) dropdown.classList.remove('show');
        open(p.modal);
    };

    window.saveProfile = function () {
        var p = profileEls();
        if (!p.modal) return;
        var email = p.email.value.trim();
        var pic = p.pic.value.trim();

        if (!email || !p.email.checkValidity()) {
            showProfileError('Please enter a valid email address.');
            p.email.focus();
            return;
        }
        if (pic && !p.pic.checkValidity()) {
            showProfileError('The image link must be a full web address, starting with https://');
            p.pic.focus();
            return;
        }

        showProfileError('');
        p.save.disabled = true;
        p.save.textContent = 'Saving…';
        var token = p.modal.dataset.csrf || '';

        fetch('../actions/update_profile.php', {
            method: 'POST',
            credentials: 'include',
            headers: { 'X-CSRF-Token': token },
            body: new URLSearchParams({ email: email, pic: pic, csrf_token: token })
        })
            .then(function (r) {
                return r.text().then(function (text) {
                    try { return JSON.parse(text); } catch (err) { return { success: false }; }
                });
            })
            .then(function (data) {
                if (data.success) {
                    location.reload();
                    return;
                }
                showProfileError(data.message || 'Your changes could not be saved. Please try again.');
                p.save.disabled = false;
                p.save.textContent = 'Save changes';
            })
            .catch(function () {
                showProfileError('Could not reach the server. Check your connection and try again.');
                p.save.disabled = false;
                p.save.textContent = 'Save changes';
            });
    };

    function wireProfile() {
        var p = profileEls();
        if (!p.modal || !p.form) return;
        p.form.addEventListener('submit', function (e) {
            e.preventDefault();
            window.saveProfile();
        });
        p.pic.addEventListener('input', updatePreview);
        p.preview.addEventListener('error', function () {
            var fallback = p.modal.dataset.defaultPic;
            if (fallback && p.preview.getAttribute('src') !== fallback) p.preview.src = fallback;
            else showInitial(true);
        });
        if (p.preview.complete && !p.preview.naturalWidth) showInitial(true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', wireProfile);
    } else {
        wireProfile();
    }
})();
