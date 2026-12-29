# Sign-in, sign-out and My Profile

For the security design as a whole (roles, CSRF, uploads, headers), see [security.md](../security.md).

## Signing in (`pages/Login.php`)

- Username and password, then a code for anyone using [two-step sign-in](#two-step-sign-in). There is no sign-up and no "forgot password": a boss resets passwords in Settings → Users.
- Layout (since January 2027): split screen. The left panel (`includes/auth_brand.php`) shows the ITOL logo in white over the city photo with a teal tint, a short welcome line and three points; the right side holds the form, with the help line underneath. Below 900px wide the panel becomes a strip with only the logo, above the form. The two-step code page uses the same layout. Light and dark mode.
- Messages at the top: errors in red; "Your session has ended" and "You've signed out" in teal.
- Wrong username, wrong password and deactivated account all show the same message: "Invalid username or password!".
- **Lockout:** 5 failed attempts for a username within 15 minutes blocks that username for 15 minutes ("Too many failed attempts…"). Also, 30 failed attempts from one computer (IP address) within 15 minutes blocks that computer ("Too many failed attempts from this computer…"), once `login_logs` has the `ip_address` column (migration `2027_01_07_login_security.sql`). Counted from `login_logs`.
- The form has a CSRF token; if it's missing or old the page says "The sign-in form expired. Please try again."
- Every attempt is written to `login_logs` with status `success`, `failed`, `failed_2fa` (wrong two-step code), `inactive`, `locked_out` or `ip_locked`, and the IP address when the column exists. Bosses see the last 15 in Settings → Security.
- On success the session gets `user_id`, `username`, `role` and `developer_mode` (true for the developer role), the session id and CSRF token are renewed, and every role goes to the dashboard.
- Passwords are checked with `password_verify()` against `users.password` (`password_hash()` hashes). An unknown username still runs a dummy check so the response time doesn't reveal whether the user exists.
- The page creates the `users` and `login_logs` tables if they don't exist (a fallback for a brand-new database).
- In December 2026 the HubSpot and Microsoft buttons, the "Keep me signed in" box (it did nothing) and dead footer links were removed (a working "Keep me signed in" came back in 2027, off by default); wrong-password messages now show; the field is labelled Username; the show-password button works.

`pages/Login.php` defines `DEV_MODE` as `false`. Nothing reads it at the moment.

## Two-step sign-in

Off for everyone until someone turns it on. Code: `includes/two_factor.php`; pages `pages/two_factor.php` (the code step) and `pages/account_security.php` (profile menu → **Sign-in & security**).

**Setting it up** (each person, on Sign-in & security):

1. **Set up two-step sign-in** → a QR code (drawn in the browser by `assets/vendor/qrcode-generator`, MIT; nothing is sent elsewhere) and the same key as text. Any authenticator app works: Microsoft Authenticator, Google Authenticator, Authy, 1Password…
2. Type the 6-digit code the app shows → it's on, and ten **backup codes** are shown once, with Copy, Download and Print.
3. Later on the same page: **New backup codes** or **Turn off**, both needing a current code (or a backup code). Turn off isn't offered when the team requires it.

**Signing in with it:** after a correct password, `Login.php` doesn't sign the person in; it keeps a pending sign-in and goes to `two_factor.php`, which asks for the code (sent as soon as 6 digits are typed). **Lost your phone? Use a backup code** switches to a backup code; using one lands on Sign-in & security with how many are left. The pending sign-in lasts 5 minutes and allows 5 wrong codes, then it's back to the password. Wrong codes are logged as `failed_2fa` and count towards the 5-failure lockout.

**Rules for the team** (Settings → Security → Two-step sign-in): **Not required** (default), **Required for bosses** (and developers) or **Required for everyone**. Someone who must use it and hasn't set it up is taken to Sign-in & security straight after signing in, with a notice, and every other page sends them back there (actions answer 403) until it's on. Nobody is signed out when the rule changes. The same card lists everyone's status, with **Reset** for someone who has lost their phone and backup codes: it removes their two-step set-up, so they sign in with just their password (and set it up again if required). Rule changes and resets go in the audit log.

Codes: SHA-1, 30 seconds, 6 digits; the codes just before and after the current one are accepted for clock drift, and the same code is never accepted twice. If codes are always refused, the phone's clock is probably wrong.

## Sessions and devices

Code: `includes/user_sessions.php`. Every sign-in gets a row in `user_sessions` (device name from the browser, IP address, how they signed in), and the session keeps the row's id with a random key.

- **Sign-in & security** (profile menu) shows **Where you're signed in**: browsers and apps used in the last 2 hours, or kept signed in. Each has **Sign out**, and **Sign out everywhere else** ends all but this one. The signed-out device is sent to the sign-in page ("Your session has ended") on its next click, because `crm_session_guard()` calls `us_touch()` on every request. The same page lists **Recent sign-ins** (last 10) and failed attempts in the last 7 days.
- **New-device alert:** the first sign-in from a browser or app this person hasn't used in 90 days sends them a **New sign-in** notification (bell, Notifications page, Windows app pop-ups), with a link to Sign-in & security. It is not sent on their first recorded sign-in, so turning this on doesn't alert everyone. People can switch it off in Notifications → Preferences.
- Device names: "Chrome on Windows", "Safari on iPhone", "ITOL Windows app"… A browser update stays the same device.
- Rows older than 180 days are tidied away now and then.

**Keep me signed in** (off until a boss turns it on in Settings → Security):

- The sign-in page then shows **Keep me signed in for 30 days**. Ticking it sets an HTTP-only cookie (`itol_remember`, a selector and a validator; only a hash of the validator is stored in `user_remember_tokens`).
- When that browser has no session (closed, or idle for 2 hours), opening the CRM goes to the sign-in page, which signs the person straight back in and swaps the cookie for a new one. Deactivated users are not signed back in.
- With two-step sign-in, the code is asked once; that device then stays trusted until the 30 days end.
- Ends when the person signs out on that device, signs it out from Sign-in & security, or a boss turns the option off (that stops every remembered sign-in at once). If an old copy of a cookie is used with the right selector but wrong validator, every remembered sign-in for that person ends.

## Staying signed in

- Pages sign the user out after **2 hours without activity** (`$timeout = 7200` near the top of each page, using `$_SESSION['LAST_ACTIVITY']`).
- **Every request checks the account** (`crm_session_guard()` in `includes/auth_security.php`, run by `config/config.php`): if the user was deactivated or deleted, the session ends straight away (pages go to the sign-in page with "Your session has ended. Please sign in again."; actions answer 401). If their role changed, the session takes the new role.
- Most pages also limit each user to 100 page loads a minute (search for `rate_limit_`).
- Cookie settings depend on the page that starts the session. Sign-in and the newer pages (Tasks, Calendar, News, Notifications, Support, Settings) use HTTP-only, secure on HTTPS, SameSite=Strict. The dashboard sets secure, HTTP-only, SameSite=Lax. The older pages (Contacts, student page, Edit Contact, Reports, ATS) call `session_start()` with PHP's defaults.

## Signing out (`pages/logout.php`)

Clears and destroys the session, removes the session cookie (and the Keep me signed in cookie), and goes to the sign-in page, which says "You've signed out." After the session is gone it loads `config/config.php` to mark the sign-in as ended in `user_sessions` and delete its Keep me signed in token; only when the session was recorded or that cookie exists.

## My Profile

Every page's profile menu has **My Profile**, a popup (`includes/profile_modal.php`, script in `assets/js/crm-modal.js`) where users change:

- their email (required, must be valid);
- their profile picture, as a **URL** (blank uses `assets/img/ProfileLogo.jpg`);
- their password (optional, 8+ characters).

It posts to `actions/update_profile.php` with a CSRF token. Username, role and department can only be changed by a boss in Settings.

## Files

| File | Role |
|---|---|
| `pages/Login.php` | Sign-in page and handler |
| `assets/css/login.css` | Styles (sign-in and two-step code pages) |
| `includes/auth_brand.php` | The brand panel on the left of both pages |
| `pages/logout.php` | Sign-out |
| `includes/auth_security.php` | Session check on every request, lockout counts, attempt logging |
| `includes/two_factor.php`, `pages/two_factor.php`, `pages/account_security.php`, `assets/js/account-security.js`, `assets/css/account-security.css`, `assets/vendor/qrcode-generator/` | Two-step sign-in |
| `includes/user_sessions.php` | Sessions and devices, Keep me signed in |
| `tests/auth/auth_test.php`, `tests/two-factor/two_factor_test.php`, `tests/user-sessions/user_sessions_test.php` | Tests |
| `includes/profile_modal.php`, `assets/js/crm-modal.js`, `actions/update_profile.php` | My Profile |

## Common edits

| To change… | Edit |
|---|---|
| Lockout: attempts and minutes | `AUTH_USER_MAX_FAILED`, `AUTH_IP_MAX_FAILED` and `AUTH_LOCK_MINUTES` in `includes/auth_security.php` |
| Inactivity timeout | `$timeout = 7200` in every page (search for it; it is repeated in each page) |
| Where users land after sign-in | `header("Location: Boss_dashboard.php")` in `pages/Login.php` |
| Default profile picture | `assets/img/ProfileLogo.jpg` |

## Known limits and notes

- Sign-out is a plain link without CSRF protection (low risk). Sign-in has it.
- The timeout is copied into every page rather than shared, so changing it means editing each page.
