<?php
/**
 * The left-hand brand panel of the sign-in pages (pages/Login.php,
 * pages/two_factor.php): the logo and the copyright line over the photo.
 * Styles: .auth-brand in assets/css/login.css.
 * On narrow windows only the logo shows, as a strip above the form.
 */
declare(strict_types=1);

function auth_brand_panel(): string
{
    return '<aside class="auth-brand" aria-label="ITOL Recruitment CRM">'
        . '<div class="auth-brand__logo"><img src="../assets/img/ITOL_logo.png" alt="ITOL"></div>'
        . '<p class="auth-brand__foot">&copy; ' . date('Y') . ' IT Online Learning</p>'
        . '</aside>';
}
