<?php
/**
 * The left-hand brand panel of the sign-in pages (pages/Login.php,
 * pages/two_factor.php). Styles: .auth-brand in assets/css/login.css.
 * On narrow windows only the logo shows, as a strip above the form.
 */
declare(strict_types=1);

function auth_brand_panel(): string
{
    return '<aside class="auth-brand" aria-label="ITOL Recruitment CRM">'
        . '<div class="auth-brand__logo"><img src="../assets/img/ITOL_logo.png" alt="ITOL"></div>'
        . '<div class="auth-brand__body">'
        . '<span class="auth-brand__eyebrow">Recruitment CRM</span>'
        . '<h2>Every student, from first call to first job.</h2>'
        . '<p>The ITOL team\'s workspace for students, CVs, placements and follow-ups.</p>'
        . '<ul class="auth-brand__points">'
        . '<li>Students, CVs and placements in one place</li>'
        . '<li>Tasks, reminders and alerts for the whole team</li>'
        . '<li>Secure sign-in, with optional two-step codes</li>'
        . '</ul>'
        . '</div>'
        . '<p class="auth-brand__foot">&copy; ' . date('Y') . ' IT Online Learning</p>'
        . '</aside>';
}
