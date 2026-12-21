<?php
/**
 * My Profile popup, shared by every page with the profile menu.
 *
 * Call render_profile_modal($userData) once, OUTSIDE the <header>: the header
 * has a blur effect, and a blurred parent makes a fixed popup position against
 * the header instead of the window, so it showed up off-centre.
 *
 * Output: the shared modal stylesheet and script, then the popup itself
 * (hidden until "My Profile" is clicked). Saving posts to
 * actions/update_profile.php, which updates the email and picture.
 */

require_once __DIR__ . '/../middleware/CsrfToken.php';

if (!function_exists('crm_modal_assets')) {
    /** Stylesheet and script for .crm-modal popups, printed once per page. */
    function crm_modal_assets(): string
    {
        static $printed = false;
        if ($printed) {
            return '';
        }
        $printed = true;
        $root = dirname(__DIR__);
        $css  = @filemtime($root . '/assets/css/crm-modal.css') ?: 1;
        $js   = @filemtime($root . '/assets/js/crm-modal.js') ?: 1;
        return '<link rel="stylesheet" href="../assets/css/crm-modal.css?v=' . $css . '">' . "\n"
             . '<script src="../assets/js/crm-modal.js?v=' . $js . '" defer></script>' . "\n";
    }
}

if (!function_exists('render_profile_modal')) {
    function render_profile_modal(?array $userData): void
    {
        $userData = $userData ?? [];
        $e        = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $username = (string) ($userData['username'] ?? ($_SESSION['username'] ?? ''));
        $email    = (string) ($userData['email'] ?? '');
        $pic      = (string) ($userData['profile_pic'] ?? '');
        $role     = trim((string) ($userData['role'] ?? ''));
        $default  = '../assets/img/ProfileLogo.jpg';

        echo crm_modal_assets();
        ?>
<div id="profilePopup" class="crm-modal" hidden
     role="dialog" aria-modal="true" aria-labelledby="profilePopupTitle"
     data-csrf="<?= $e(CsrfToken::generate()) ?>"
     data-email="<?= $e($email) ?>"
     data-pic="<?= $e($pic) ?>"
     data-default-pic="<?= $e($default) ?>">
    <form class="crm-modal__dialog" id="profileForm" novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="profilePopupTitle">My Profile</h2>
                <p class="crm-modal__subtitle">Update how you appear across the CRM.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>

        <div class="crm-modal__body">
            <div class="crm-profile-card">
                <div class="crm-avatar">
                    <img id="profilePicPreview" src="<?= $e($pic !== '' ? $pic : $default) ?>" alt="Your profile picture">
                    <span class="crm-avatar__initial" id="profilePicInitial" hidden aria-hidden="true"><?= $e(strtoupper(mb_substr($username, 0, 1)) ?: '?') ?></span>
                </div>
                <div>
                    <p class="crm-profile-card__name"><?= $e($username) ?></p>
                    <p class="crm-profile-card__email" id="profileCardEmail"><?= $e($email !== '' ? $email : 'No email set') ?></p>
                    <?php if ($role !== ''): ?>
                        <span class="crm-role-chip"><?= $e($role) ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <p class="crm-modal__error" id="profileError" role="alert" hidden></p>

            <section class="crm-modal__section">
                <h3 class="crm-modal__section-title">Account details</h3>
                <div class="crm-field">
                    <label for="profileName">Username</label>
                    <input type="text" id="profileName" value="<?= $e($username) ?>" readonly>
                    <p class="crm-field__hint">This is your sign-in name and can't be changed here.</p>
                </div>
                <div class="crm-field">
                    <label for="profileEmail">Email</label>
                    <input type="email" id="profileEmail" name="email" value="<?= $e($email) ?>" required autocomplete="email">
                </div>
            </section>

            <section class="crm-modal__section">
                <h3 class="crm-modal__section-title">Profile picture</h3>
                <div class="crm-field">
                    <label for="profilePicUrl">Image link</label>
                    <input type="url" id="profilePicUrl" name="pic" value="<?= $e($pic) ?>" placeholder="https://…" inputmode="url">
                    <p class="crm-field__hint">Paste a link to an image. Leave it blank to use the default picture.</p>
                </div>
            </section>
        </div>

        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary" id="profileSaveBtn">Save changes</button>
        </div>
    </form>
</div>
        <?php
    }
}
